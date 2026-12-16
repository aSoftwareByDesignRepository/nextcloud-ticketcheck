<?php

declare(strict_types=1);

/**
 * User preferences controller - SECURITY CRITICAL
 * Handles only the CURRENT user's preferences. Never accepts userId from request.
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\GuestLayoutParamsProvider;
use OCA\Ticketcheck\Service\PortalActorResolver;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class UserPreferencesController extends Controller
{
    public function __construct(
        string $appName,
        IRequest $request,
        private IUserSession $userSession,
        private EmailPreferencesService $emailPreferences,
        private IFactory $l10nFactory,
        private IGroupManager $groupManager,
        private LoggerInterface $logger,
        private IConfig $config,
        private ?\OCA\Ticketcheck\Service\PermissionService $permissionService = null,
        private ?\OCA\Ticketcheck\Service\GuestIdentityService $guestIdentities = null,
        private ?PortalActorResolver $portalActors = null,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Get current user's email preferences.
     * Returns 401 if not authenticated.
     *
     * #[PublicPage]: identity portal sessions carry no NC user, so the
     * dispatcher must not 401 before the actor checks below — the
     * controller itself 401s anonymous callers and binds every read/write
     * to the resolved actor (Atlas round 6: identity-guest autosave got a
     * core 401 "Current user is not logged in").
     */
    #[PublicPage]
    #[NoAdminRequired]
    public function getEmailPreferences(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        $user = $this->userSession->getUser();
        $actorId = (string)($this->permissionService?->getCurrentUserId() ?? '');
        if (!$user && $actorId === '') {
            return new JSONResponse(['error' => $l->t('not_authenticated')], 401);
        }

        $uid = $user !== null ? $user->getUID() : $actorId;
        $isGuest = $this->preferenceScopeIsGuest($user, $actorId);
        $prefs = $this->preferenceRosterMap($uid, $isGuest, $user !== null);
        // #25: async consumers render the same truth the send layer enforces —
        // keys whose type is globally off are listed so clients can disable
        // (not silently uncheck) the control.
        $globalDisabled = [];
        foreach (array_keys($prefs) as $key) {
            if (!$this->emailPreferences->globalTypeEnabled((string)$key)) {
                $globalDisabled[] = $key;
            }
        }
        return new JSONResponse(['preferences' => $prefs, 'globalDisabled' => $globalDisabled]);
    }

    /**
     * Save current user's email preferences.
     * SECURITY: Only saves for the authenticated actor. userId from request ignored.
     *
     * #[PublicPage] admits identity portal sessions (no NC user); ambient
     * CSRF authority is re-asserted by SessionCsrfMiddleware (tkc_csrf
     * double-submit for identity actors, requesttoken for NC sessions),
     * mirroring the other portal mutation endpoints.
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function saveEmailPreferences(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        $user = $this->userSession->getUser();
        // Identity sessions carry no NC user — the canonical actor is
        // 'portal:<id>' and prefs persist in helpdesk_guest_prefs.
        $actorId = (string)($this->permissionService?->getCurrentUserId() ?? '');
        if (!$user && $actorId === '') {
            return new JSONResponse(['error' => $l->t('not_authenticated')], 401);
        }

        $userId = $user !== null ? $user->getUID() : $actorId;

        $isGuest = $this->preferenceScopeIsGuest($user, $actorId);
        $validKeys = $isGuest
            ? EmailPreferencesService::getGuestValidKeys()
            : EmailPreferencesService::getValidKeys(false);
        $preferences = [];

        foreach ($validKeys as $key) {
            // #25: a globally-disabled type is never submittable (disabled
            // inputs do not reach POST). Writing 'no' here would silently
            // destroy a stored 'yes' the user cannot see or control — skip
            // the key so the stored value survives admin off→on cycles
            // byte-identical. Server-side skip is the authoritative guard;
            // the disabled input is defence in depth.
            if (!$this->emailPreferences->globalTypeEnabled($key)) {
                continue;
            }
            $value = $this->request->getParam($key);
            if ($value !== null && $value !== '') {
                $preferences[$key] = ($value === 'yes' || $value === '1' || $value === true || $value === 'on') ? 'yes' : 'no';
            } else {
                // Checkbox unchecked = not in FormData = default to no
                $preferences[$key] = 'no';
            }
        }

        try {
            $this->emailPreferences->setUserPreferences($userId, $preferences);
            return new JSONResponse([
                'success' => true,
                'preferences' => $this->preferenceRosterMap($userId, $isGuest, $user !== null),
            ]);
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('User preferences failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    /**
     * Resolve which preference roster the request targets.
     *
     * The roster follows the submitting surface, not group membership: the
     * portal prefs page renders the guest key set for every actor
     * (requester mail is governed by guest keys even for NC users — the
     * EmailService requester leg evaluates PREF_GUEST_* for uid
     * recipients), while NC personal settings renders the group-derived
     * roster. Deriving the write roster by group alone wiped every
     * unrendered key to 'no' and silently dropped the rendered guest
     * edits (F-01).
     *
     * The surface declares its roster via `prefs_scope` ('guest'|'staff').
     * Both rosters are self-scoped keys on the caller's own account, so
     * honouring the parameter cannot escalate. Anything unrecognised
     * (absent or foreign) keeps the legacy group-derived behaviour so
     * clients that predate the parameter (companion app, older web
     * builds) stay consistent with what they render.
     */
    private function preferenceScopeIsGuest(?IUser $user, string $actorId): bool
    {
        // Identity actors only own the guest roster.
        if ($user === null || PortalActorResolver::isIdentityActor($actorId)) {
            return true;
        }
        $scope = (string)($this->request->getParam('prefs_scope') ?? '');
        if ($scope === 'guest' || $scope === 'staff') {
            return $scope === 'guest';
        }
        return $this->groupManager->isInGroup($user->getUID(), 'helpdesk_customers');
    }

    /**
     * Read the prefs map restricted to exactly the roster the surface
     * renders and saves. For an NC user under guest scope the service
     * returns the staff+guest union — the staff half was never rendered
     * here and must not be echoed back as if it were.
     *
     * @return array<string, string>
     */
    private function preferenceRosterMap(string $userId, bool $isGuest, bool $isNcUser): array
    {
        $prefs = $this->emailPreferences->getUserPreferences($userId, $isGuest);
        if ($isGuest && $isNcUser) {
            $prefs = array_intersect_key(
                $prefs,
                array_flip(EmailPreferencesService::getGuestValidKeys())
            );
        }
        return $prefs;
    }

    /**
     * Persist portal privacy notice acknowledgement for the current user only.
     * Guests and internal users may call this; idempotent.
     */
    #[NoAdminRequired]
    public function dismissPortalPrivacyNotice(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        // Identity sessions persist the ack per identity, not per browser.
        // Resolve them before requiring an NC user: passwordless portal
        // sessions intentionally have no Nextcloud session account.
        $actorId = (string)($this->permissionService?->getCurrentUserId() ?? '');
        $identityId = PortalActorResolver::identityIdForActor($actorId);
        if ($identityId === null) {
            $identity = $this->portalActors?->currentIdentity();
            $identityId = $identity !== null ? (int)$identity->getId() : null;
        }
        if ($identityId !== null && $this->guestIdentities !== null) {
            $this->guestIdentities->setPref($identityId, 'gdpr_portal_ack', true);
            return new JSONResponse(['success' => true]);
        }

        $user = $this->userSession->getUser();
        if (!$user) {
            return new JSONResponse(['error' => $l->t('not_authenticated')], 401);
        }

        $this->config->setUserValue(
            $user->getUID(),
            $this->appName,
            GuestLayoutParamsProvider::USER_CONFIG_GDPR_PORTAL_ACK,
            (string)time(),
        );

        return new JSONResponse(['success' => true]);
    }
}
