<?php

declare(strict_types=1);

/**
 * Portal request gate (spec §9.2, D-T09, MH-T08).
 * Applies to OCA\Ticketcheck controllers on /portal/** paths only.
 *
 * - staff NC session → pass through (staff preview stays possible)
 * - identity session (tkc_portal) → guest actor `portal:<id>`
 * - NC guest session → allowed while the S3 door is open, or on nc_fallback;
 *   otherwise an explanation page (never a bare 403, never a redirect loop)
 * - anonymous → /portal/login (GET) or 401 JSON (mutations)
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Middleware;

use OCA\Ticketcheck\Exception\PortalAuthRequiredException;
use OCA\Ticketcheck\Exception\NcGuestLoginRetiredException;
use OCA\Ticketcheck\Exception\PortalDoorClosedException;
use OCA\Ticketcheck\Service\InstanceBrandService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\PortalActorResolver;
use OCA\Ticketcheck\Support\LocalRedirect;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class PortalAuthMiddleware extends Middleware
{
    /** Exact portal paths reachable without any session. */
    private const OPEN_EXACT = [
        '/portal/login',
    ];

    /** Prefix paths reachable without a session. */
    private const OPEN_PREFIX = [
        '/portal/auth/',
    ];

    public function __construct(
        private readonly IRequest $request,
        private readonly PortalActorResolver $actors,
        private readonly IURLGenerator $urlGenerator,
        private readonly IFactory $l10nFactory,
        private readonly ?PermissionService $permissions = null,
        private readonly ?InstanceBrandService $brand = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function beforeController(Controller $controller, string $methodName): void
    {
        if (!str_starts_with(get_class($controller), 'OCA\\Ticketcheck\\')) {
            return;
        }
        $rest = $this->restPath();
        if ($rest === null || !($rest === '/portal' || str_starts_with($rest, '/portal/'))) {
            return;
        }
        if (in_array($rest, self::OPEN_EXACT, true)) {
            return;
        }
        foreach (self::OPEN_PREFIX as $prefix) {
            if (str_starts_with($rest, $prefix)) {
                return;
            }
        }

        // FM-24 (AS-07): revoke-session routes stay usable while the door is
        // off — revocation reduces risk. Only revoke actions exist under here.
        if (str_starts_with($rest, '/portal/sessions/')) {
            return;
        }

        $kind = $this->actors->kind();
        // FM-24 (#24): full identity door. Live sessions are not revoked;
        // they stop working while off and resume on re-enable.
        if ($kind === 'identity' && $this->permissions !== null && !$this->permissions->externalCustomerAccessEnabled()) {
            throw new PortalDoorClosedException();
        }
        if ($kind === 'identity' || $kind === 'nc_guest' || $kind === 'staff') {
            return;
        }
        if ($kind === 'nc_guest_refused') {
            throw new NcGuestLoginRetiredException();
        }
        if ($kind === 'identity_disabled') {
            throw new PortalAuthRequiredException('disabled');
        }
        throw new PortalAuthRequiredException();
    }

    public function afterException($controller, $methodName, \Exception $exception)
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($exception instanceof NcGuestLoginRetiredException) {
            if ($this->request->getMethod() !== 'GET' || str_contains($this->restPath() ?? '', '/api/')) {
                return new JSONResponse(['ok' => false, 'error' => ['code' => 'NC_LOGIN_RETIRED']], Http::STATUS_FORBIDDEN);
            }
            $masked = '';
            $identity = $this->actors->resolve()['identity'] ?? null;
            if ($identity !== null) {
                $masked = \OCA\Ticketcheck\Controller\PortalAuthController::maskEmail((string)$identity->getEmail());
            }
            $response = new TemplateResponse('ticketcheck', 'portal/nc-login-retired', [
                'pageId' => 'portal-login',
                'pageTitle' => $l->t('portal_new_signin_title'),
                'pageHelp' => $l->t('portal_new_signin_lead'),
                'maskedEmail' => $masked,
                'loginUrl' => $this->urlGenerator->linkToRoute('ticketcheck.portalAuth.login'),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
            ], 'guest');
            $response->setStatus(Http::STATUS_FORBIDDEN);
            return $response;
        }
        if ($exception instanceof PortalDoorClosedException) {
            $rest = $this->restPath() ?? '';
            if ($this->request->getMethod() !== 'GET' || str_contains($rest, '/api/')) {
                return new JSONResponse(['ok' => false, 'error' => ['code' => 'PORTAL_ACCESS_OFF']], Http::STATUS_FORBIDDEN);
            }
            $response = new TemplateResponse('ticketcheck', 'portal/login-unavailable', [
                'pageId' => 'portal-login',
                'pageTitle' => $l->t('portal_sign_in'),
                'pageHelp' => '',
                'reason' => $l->t('portal_external_access_off'),
                // #37 AC-37-6: identity/guest sessions hitting a closed door
                // still get the branded NC sign-in action (login route is
                // outside /portal/**, so the gate cannot re-intercept).
                'ncLoginUrl' => $this->coreLoginUrl(),
                'instanceName' => $this->brandName(),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
            ], 'guest');
            $response->setStatus(Http::STATUS_FORBIDDEN);
            return $response;
        }
        if ($exception instanceof PortalAuthRequiredException) {
            $rest = $this->restPath() ?? '';
            if ($this->request->getMethod() !== 'GET' || str_contains($rest, '/api/')) {
                return new JSONResponse(['ok' => false, 'error' => ['code' => 'AUTH_REQUIRED']], Http::STATUS_UNAUTHORIZED);
            }
            // #37: with the guest door off, anonymous internal users must not
            // be dead-ended on the guest login page — send them to the NC
            // login with a local-only return target. Door on (or legacy manual
            // construction without PermissionService) keeps the OTP login flow.
            if ($this->permissions !== null && !$this->permissions->externalCustomerAccessEnabled()) {
                $target = LocalRedirect::safeTarget($this->request->getRequestUri());
                $this->logger?->info(
                    '[portal-auth] Guest door off; anonymous GET redirected to Nextcloud login',
                    [
                        'reason' => 'external_access_off',
                        // Sanitized local path+query only; null when the URI failed NN-01.
                        'target' => $target,
                    ],
                );
                $query = $target !== null ? ['redirect_url' => $target] : [];
                return new RedirectResponse(
                    $this->urlGenerator->linkToRoute('core.login.showLoginForm', $query)
                );
            }
            return new RedirectResponse($this->urlGenerator->linkToRoute('ticketcheck.portalAuth.login'));
        }
        throw $exception;
    }

    /**
     * Core login URL carrying the validated current URI as redirect_url.
     * When the current URI fails LocalRedirect validation the parameter is
     * omitted rather than echoing an untrusted target (NN-01).
     */
    private function coreLoginUrl(): string
    {
        $target = LocalRedirect::safeTarget($this->request->getRequestUri());
        return $this->urlGenerator->linkToRoute(
            'core.login.showLoginForm',
            $target !== null ? ['redirect_url' => $target] : []
        );
    }

    private function brandName(): string
    {
        return $this->brand?->name() ?? InstanceBrandService::FALLBACK_NAME;
    }

    private function restPath(): ?string
    {
        $path = (string)($this->request->getPathInfo() ?: '');
        foreach (['/index.php/apps/ticketcheck', '/apps/ticketcheck'] as $p) { // urlgate:ok — path matching, not URL emission
            if (str_starts_with($path, $p)) {
                return substr($path, strlen($p));
            }
        }
        return null;
    }
}
