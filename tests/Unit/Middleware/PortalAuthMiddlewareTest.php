<?php

declare(strict_types=1);

/**
 * PortalAuthMiddleware is the gate for every /portal/** request —
 * anonymous → login, retired NC guests → explanation page, identity/
 * nc_guest/staff → pass. These tests pin the routing contract.
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller {
    /** Minimal controller in the OCA\Ticketcheck namespace — PHPUnit mocks
     *  carry MockObject_* names which fail the middleware's prefix check. */
    class PortalGateStubController extends \OCP\AppFramework\Controller
    {
        public function __construct(\OCP\IRequest $request) { parent::__construct('ticketcheck', $request); }
    }
}

namespace OCA\Ticketcheck\Tests\Unit\Middleware {

use OCA\Ticketcheck\Controller\PortalGateStubController;
use OCA\Ticketcheck\Exception\NcGuestLoginRetiredException;
use OCA\Ticketcheck\Exception\PortalAuthRequiredException;
use OCA\Ticketcheck\Exception\PortalDoorClosedException;
use OCA\Ticketcheck\Middleware\PortalAuthMiddleware;
use OCA\Ticketcheck\Service\InstanceBrandService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\PortalActorResolver;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PortalAuthMiddlewareTest extends TestCase
{
    private IRequest&MockObject $request;
    private PortalActorResolver&MockObject $actors;
    private PortalAuthMiddleware $mw;

    protected function setUp(): void
    {
        $this->request = $this->createMock(IRequest::class);
        $this->actors = $this->createMock(PortalActorResolver::class);
        $l10n = $this->createMock(IFactory::class);
        $l = $this->createMock(IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n->method('get')->willReturn($l);
        $this->mw = new PortalAuthMiddleware($this->request, $this->actors, $this->routeAwareUrlGenerator(), $l10n);
    }

    /**
     * Route-aware URL stub: core login gets a recognizable /login URL with
     * the query string rendered, portalAuth.login keeps its real app path.
     */
    private function routeAwareUrlGenerator(): IURLGenerator&MockObject
    {
        $url = $this->createMock(IURLGenerator::class);
        $url->method('linkToRoute')->willReturnCallback(
            static function (string $route, array $parameters = []): string {
                if ($route === 'core.login.showLoginForm') {
                    return '/index.php/login' . ($parameters === [] ? '' : '?' . http_build_query($parameters));
                }
                if ($route === 'ticketcheck.portalAuth.login') {
                    return '/index.php/apps/ticketcheck/portal/login';
                }
                return '/apps/ticketcheck/' . substr($route, strrpos($route, '.') + 1);
            }
        );
        return $url;
    }

    private function brandService(string $name = 'Acme Workspace'): InstanceBrandService
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')
            ->with('theming', 'name', InstanceBrandService::FALLBACK_NAME)
            ->willReturn($name);
        return new InstanceBrandService($config);
    }

    /**
     * Door-off middleware with the route-aware generator and key-passthrough l10n.
     *
     * @return array{0:PortalAuthMiddleware,1:IURLGenerator&MockObject,2:IFactory&MockObject}
     */
    private function doorOffResponseMiddleware(
        ?InstanceBrandService $brand = null,
        ?LoggerInterface $logger = null,
    ): array {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('externalCustomerAccessEnabled')->willReturn(false);
        $url = $this->routeAwareUrlGenerator();
        $l10n = $this->createMock(IFactory::class);
        $l = $this->createMock(IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n->method('get')->willReturn($l);
        $mw = new PortalAuthMiddleware(
            $this->request,
            $this->actors,
            $url,
            $l10n,
            $permissions,
            $brand,
            $logger,
        );
        return [$mw, $url, $l10n];
    }

    private function controller(): Controller
    {
        return new PortalGateStubController($this->request);
    }

    private function path(string $rest, string $method = 'GET'): void
    {
        $this->request->method('getPathInfo')->willReturn('/apps/ticketcheck' . $rest);
        $this->request->method('getMethod')->willReturn($method);
    }

    // --- beforeController -------------------------------------------------

    public function testNonTicketCheckControllerPasses(): void
    {
        $other = new class('other', $this->request) extends Controller {
            public function __construct(string $app, \OCP\IRequest $r) { parent::__construct($app, $r); }
        };
        $this->request->expects($this->never())->method('getPathInfo');
        $this->mw->beforeController($other, 'index');
        self::assertTrue(true); // reached → no throw
    }

    public function testNonPortalPathPasses(): void
    {
        $this->path('/tickets');
        $this->actors->expects($this->never())->method('kind');
        $this->mw->beforeController($this->controller(), 'index');
        self::assertTrue(true);
    }

    /** @dataProvider openPaths */
    public function testOpenPathsPassWithoutSession(string $rest): void
    {
        $this->path($rest);
        $this->actors->expects($this->never())->method('kind');
        $this->mw->beforeController($this->controller(), 'index');
        self::assertTrue(true);
    }

    public static function openPaths(): array
    {
        return [
            'login exact'     => ['/portal/login'],
            'otp endpoint'    => ['/portal/auth/otp'],
            'verify endpoint' => ['/portal/auth/verify'],
            'magic link'      => ['/portal/auth/magic/abc123'],
        ];
    }

    /** @dataProvider allowedKinds */
    public function testAllowedKindsPass(string $kind): void
    {
        $this->path('/portal');
        $this->actors->method('kind')->willReturn($kind);
        $this->mw->beforeController($this->controller(), 'index');
        self::assertTrue(true);
    }

    public static function allowedKinds(): array
    {
        return [['identity'], ['nc_guest'], ['staff']];
    }

    public function testRetiredNcGuestThrowsTypedException(): void
    {
        $this->path('/portal');
        $this->actors->method('kind')->willReturn('nc_guest_refused');
        $this->expectException(NcGuestLoginRetiredException::class);
        $this->mw->beforeController($this->controller(), 'index');
    }

    public function testDisabledIdentityThrowsDisabled(): void
    {
        $this->path('/portal');
        $this->actors->method('kind')->willReturn('identity_disabled');
        try {
            $this->mw->beforeController($this->controller(), 'index');
            self::fail('expected PortalAuthRequiredException');
        } catch (PortalAuthRequiredException $e) {
            self::assertStringContainsString('disabled', $e->getMessage());
        }
    }

    public function testAnonymousThrowsAuthRequired(): void
    {
        $this->path('/portal');
        $this->actors->method('kind')->willReturn('anonymous');
        $this->expectException(PortalAuthRequiredException::class);
        $this->mw->beforeController($this->controller(), 'index');
    }

    // --- afterException ---------------------------------------------------

    public function testRequiredGetRedirectsToPortalLoginWhenDoorStateUnknown(): void
    {
        // Default middleware has no PermissionService (legacy construction) →
        // door treated as ON → existing OTP portal login redirect unchanged.
        $this->path('/portal', 'GET');
        $r = $this->mw->afterException($this->controller(), 'index', new PortalAuthRequiredException());
        self::assertInstanceOf(RedirectResponse::class, $r);
        self::assertSame('/index.php/apps/ticketcheck/portal/login', $r->getRedirectURL());
    }

    public function testDoorOnGetRedirectsToPortalLoginUnchanged(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('externalCustomerAccessEnabled')->willReturn(true);
        $l10n = $this->createMock(IFactory::class);
        $l = $this->createMock(IL10N::class);
        $l->method('t')->willReturnArgument(0);
        $l10n->method('get')->willReturn($l);
        $mw = new PortalAuthMiddleware(
            $this->request,
            $this->actors,
            $this->routeAwareUrlGenerator(),
            $l10n,
            $permissions,
        );
        $this->path('/portal/tickets/create', 'GET');
        $this->request->method('getRequestUri')
            ->willReturn('/index.php/apps/ticketcheck/portal/tickets/create');

        $r = $mw->afterException($this->controller(), 'create', new PortalAuthRequiredException());

        self::assertInstanceOf(RedirectResponse::class, $r);
        self::assertSame('/index.php/apps/ticketcheck/portal/login', $r->getRedirectURL());
    }

    public function testDoorOffAnonymousGetRedirectsToCoreLoginWithRedirectUrl(): void
    {
        $uri = '/index.php/apps/ticketcheck/portal/tickets/create?x=1';
        $this->path('/portal/tickets/create', 'GET');
        $this->request->method('getRequestUri')->willReturn($uri);
        [$mw] = $this->doorOffResponseMiddleware();

        $r = $mw->afterException($this->controller(), 'create', new PortalAuthRequiredException());

        self::assertInstanceOf(RedirectResponse::class, $r);
        $location = $r->getRedirectURL();
        self::assertStringStartsWith('/index.php/login?', $location);
        $query = parse_url($location, PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $params);
        self::assertSame($uri, $params['redirect_url'] ?? null);
    }

    public function testDoorOffAnonymousGetOnShortPortalPathAlsoRedirects(): void
    {
        $uri = '/apps/ticketcheck/portal';
        $this->path('/portal', 'GET');
        $this->request->method('getRequestUri')->willReturn($uri);
        [$mw] = $this->doorOffResponseMiddleware();

        $r = $mw->afterException($this->controller(), 'index', new PortalAuthRequiredException());

        self::assertInstanceOf(RedirectResponse::class, $r);
        $query = parse_url($r->getRedirectURL(), PHP_URL_QUERY);
        parse_str((string)$query, $params);
        self::assertSame($uri, $params['redirect_url'] ?? null);
    }

    public function testDoorOffNonGetStillReturnsJson401(): void
    {
        $this->path('/portal/tickets', 'POST');
        $this->request->method('getRequestUri')
            ->willReturn('/index.php/apps/ticketcheck/portal/tickets');
        [$mw] = $this->doorOffResponseMiddleware();

        $r = $mw->afterException($this->controller(), 'create', new PortalAuthRequiredException());

        self::assertInstanceOf(JSONResponse::class, $r);
        self::assertSame(Http::STATUS_UNAUTHORIZED, $r->getStatus());
        self::assertSame(['ok' => false, 'error' => ['code' => 'AUTH_REQUIRED']], $r->getData());
    }

    public function testDoorOffApiGetStillReturnsJson401(): void
    {
        $this->path('/portal/api/v1/tickets', 'GET');
        $this->request->method('getRequestUri')
            ->willReturn('/index.php/apps/ticketcheck/portal/api/v1/tickets');
        [$mw] = $this->doorOffResponseMiddleware();

        $r = $mw->afterException($this->controller(), 'index', new PortalAuthRequiredException());

        self::assertInstanceOf(JSONResponse::class, $r);
        self::assertSame(Http::STATUS_UNAUTHORIZED, $r->getStatus());
        self::assertSame(['ok' => false, 'error' => ['code' => 'AUTH_REQUIRED']], $r->getData());
    }

    /**
     * @dataProvider maliciousRequestUris
     */
    public function testDoorOffMaliciousUriNeverReachesLoginRedirect(string $malicious): void
    {
        $this->path('/portal/tickets/create', 'GET');
        $this->request->method('getRequestUri')->willReturn($malicious);
        [$mw] = $this->doorOffResponseMiddleware();

        $r = $mw->afterException($this->controller(), 'create', new PortalAuthRequiredException());

        self::assertInstanceOf(RedirectResponse::class, $r);
        $location = $r->getRedirectURL();
        // Rejected targets produce the bare login URL — no redirect_url at all.
        self::assertSame('/index.php/login', $location);
        self::assertStringNotContainsString('redirect_url', $location);
        self::assertStringNotContainsString('evil', $location);
        self::assertDoesNotMatchRegularExpression('/[\r\n]/', $location);
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function maliciousRequestUris(): array
    {
        return [
            'protocol-relative' => ['//evil.example/x'],
            'absolute scheme' => ['https://evil.example/x'],
            'backslash escape' => ['/\\evil'],
            'crlf injection' => ["/x\r\nY: z"],
            'javascript scheme' => ['javascript:alert(1)'],
            'empty uri' => [''],
        ];
    }

    public function testDoorOffRedirectLogsExternalAccessOffReasonAndSanitizedTarget(): void
    {
        $uri = '/index.php/apps/ticketcheck/portal/tickets/create?x=1';
        $this->path('/portal/tickets/create', 'GET');
        $this->request->method('getRequestUri')->willReturn($uri);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            self::isType('string'),
            self::callback(static function (array $context) use ($uri): bool {
                return ($context['reason'] ?? null) === 'external_access_off'
                    && ($context['target'] ?? null) === $uri;
            }),
        );

        [$mw] = $this->doorOffResponseMiddleware(null, $logger);
        $mw->afterException($this->controller(), 'create', new PortalAuthRequiredException());
    }

    public function testDoorOffRejectedUriLogsNullTarget(): void
    {
        $this->path('/portal/tickets/create', 'GET');
        $this->request->method('getRequestUri')->willReturn('//evil.example/x');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            self::isType('string'),
            self::callback(static function (array $context): bool {
                return ($context['reason'] ?? null) === 'external_access_off'
                    && array_key_exists('target', $context)
                    && $context['target'] === null;
            }),
        );

        [$mw] = $this->doorOffResponseMiddleware(null, $logger);
        $mw->afterException($this->controller(), 'create', new PortalAuthRequiredException());
    }

    public function testDoorClosedHtmlResponseCarriesLoginActionAndBrand(): void
    {
        $uri = '/index.php/apps/ticketcheck/portal/tickets/create';
        $this->path('/portal/tickets/create', 'GET');
        $this->request->method('getRequestUri')->willReturn($uri);
        [$mw] = $this->doorOffResponseMiddleware($this->brandService('Acme Workspace'));

        $r = $mw->afterException($this->controller(), 'create', new PortalDoorClosedException());

        self::assertInstanceOf(TemplateResponse::class, $r);
        self::assertSame(Http::STATUS_FORBIDDEN, $r->getStatus());
        self::assertSame('portal/login-unavailable', $r->getTemplateName());
        $params = $r->getParams();
        self::assertSame('portal_external_access_off', $params['reason'] ?? null);
        self::assertSame('Acme Workspace', $params['instanceName'] ?? null);
        self::assertIsString($params['ncLoginUrl'] ?? null);
        self::assertStringStartsWith('/index.php/login?', $params['ncLoginUrl']);
        parse_str((string)parse_url($params['ncLoginUrl'], PHP_URL_QUERY), $query);
        self::assertSame($uri, $query['redirect_url'] ?? null);
    }

    public function testDoorClosedHtmlFallsBackToDefaultBrandWhenNotInjected(): void
    {
        $this->path('/portal', 'GET');
        $this->request->method('getRequestUri')->willReturn('/apps/ticketcheck/portal');
        [$mw] = $this->doorOffResponseMiddleware();

        $r = $mw->afterException($this->controller(), 'index', new PortalDoorClosedException());

        self::assertInstanceOf(TemplateResponse::class, $r);
        $params = $r->getParams();
        self::assertSame('Nextcloud', $params['instanceName'] ?? null);
        self::assertIsString($params['ncLoginUrl'] ?? null);
        self::assertStringContainsString('/index.php/login', $params['ncLoginUrl']);
    }

    public function testRequiredNonGetReturnsJson401(): void
    {
        $this->path('/portal', 'POST');
        $r = $this->mw->afterException($this->controller(), 'index', new PortalAuthRequiredException());
        self::assertInstanceOf(JSONResponse::class, $r);
        self::assertSame(Http::STATUS_UNAUTHORIZED, $r->getStatus());
    }

    public function testRetiredGetRendersExplanation403(): void
    {
        $this->path('/portal', 'GET');
        $this->actors->method('resolve')->willReturn(['identity' => null]);
        $r = $this->mw->afterException($this->controller(), 'index', new NcGuestLoginRetiredException());
        self::assertInstanceOf(TemplateResponse::class, $r);
        self::assertSame(Http::STATUS_FORBIDDEN, $r->getStatus());
        self::assertSame('portal/nc-login-retired', $r->getTemplateName());
    }

    public function testRetiredNonGetReturnsJson403(): void
    {
        $this->path('/portal', 'POST');
        $r = $this->mw->afterException($this->controller(), 'index', new NcGuestLoginRetiredException());
        self::assertInstanceOf(JSONResponse::class, $r);
        self::assertSame(Http::STATUS_FORBIDDEN, $r->getStatus());
    }

    public function testUnrelatedExceptionRethrows(): void
    {
        $this->path('/portal', 'GET');
        $this->expectException(\RuntimeException::class);
        $this->mw->afterException($this->controller(), 'index', new \RuntimeException('x'));
    }

    public function testIndexPhpPrefixAlsoMatched(): void
    {
        // /index.php/apps/ticketcheck/portal must resolve to /portal the same way.
        $this->request->method('getPathInfo')
            ->willReturn('/index.php/apps/ticketcheck/portal/login');
        $this->actors->expects($this->never())->method('kind');
        $this->mw->beforeController($this->controller(), 'index');
        self::assertTrue(true);
    }

    // --- FM-24 door ---------------------------------------------------------

    private function doorOffMiddleware(): PortalAuthMiddleware
    {
        $permissions = $this->createMock(\OCA\Ticketcheck\Service\PermissionService::class);
        $permissions->method('externalCustomerAccessEnabled')->willReturn(false);
        $url = $this->createMock(IURLGenerator::class);
        $l10n = $this->createMock(IFactory::class);
        return new PortalAuthMiddleware($this->request, $this->actors, $url, $l10n, $permissions);
    }

    public function testIdentityBlockedWhenDoorOff(): void
    {
        $this->path('/portal');
        $this->actors->method('kind')->willReturn('identity');
        $this->expectException(PortalDoorClosedException::class);
        $this->doorOffMiddleware()->beforeController($this->controller(), 'index');
    }

    /** AS-04: NC guests keep their existing scope rules under door-off. */
    public function testNcGuestPassesWhenDoorOff(): void
    {
        $this->path('/portal');
        $this->actors->method('kind')->willReturn('nc_guest');
        $this->doorOffMiddleware()->beforeController($this->controller(), 'index');
        self::assertTrue(true);
    }

    /** AC-24.8: session revocation stays reachable while the door is off. */
    public function testRevokePathExemptWhenDoorOff(): void
    {
        $this->path('/portal/sessions/5/revoke', 'POST');
        $this->actors->method('kind')->willReturn('identity');
        $this->doorOffMiddleware()->beforeController($this->controller(), 'revokeSession');
        self::assertTrue(true);
    }
}
}
