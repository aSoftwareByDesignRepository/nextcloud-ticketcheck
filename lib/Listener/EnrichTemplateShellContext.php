<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Listener;

use OCA\Ticketcheck\AppInfo\Application;
use OCA\Ticketcheck\Service\CSPService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\InstanceBrandService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Util;

/**
 * Injects sidebar navigation, URLs, and client hints into every Ticketcheck TemplateResponse
 * so legacy templates do not render an empty navigation block.
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class EnrichTemplateShellContext implements IEventListener
{
	/** Templates that manage their own chrome (no staff sidebar). */
	private const SKIP_TEMPLATES = [
		'access-denied',
		'layout.guest',
	];

	public function __construct(
		private NavigationContextService $navigationContext,
		private PermissionService $permissionService,
		private LocaleFormatService $localeFormat,
		private FrontEndAssetService $frontEndAssets,
		private CSPService $cspService,
		private IURLGenerator $urlGenerator,
		private IFactory $l10nFactory,
		private IUserSession $userSession,
		private IRequest $request,
		private ?InstanceBrandService $instanceBrand = null,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof BeforeTemplateRenderedEvent) {
			return;
		}

		$response = $event->getResponse();
		if (!$response instanceof TemplateResponse || $response->getApp() !== Application::APP_ID) {
			return;
		}

		// #38: one resolved instance brand name for every Ticketcheck template.
		// Values explicitly supplied by a controller/middleware win; this also
		// covers the early-return branches below (redirect, skipped shells).
		$brandParams = $response->getParams();
		if (!is_string($brandParams['instanceName'] ?? null) || trim($brandParams['instanceName']) === '') {
			$brandParams['instanceName'] = $this->instanceName();
			$response->setParams($brandParams);
		}

		$template = $response->getTemplateName();
		$isPortalTemplate = str_starts_with($template, 'portal/');
		$isGuestRender = $response->getRenderAs() === TemplateResponse::RENDER_AS_GUEST;

		// SECURITY: guest portal uses NC core `layout.guest.php` (`cspNonce` meta).
		// Apply once here (before render) so template params override layout defaults.
		if ($isGuestRender || $isPortalTemplate) {
			$response = $this->cspService->applyPolicyWithNonce($response, 'guest');
		}

		if ($template === 'redirect') {
			$params = $response->getParams();
			$hints = $this->localeFormat->clientHints();
			$params['htmlLang'] = (string)($hints['htmlLang'] ?? $hints['locale'] ?? 'en');
			$params['clientHints'] = $params['clientHints'] ?? $hints;
			$response->setParams($params);
			Util::addStyle(Application::APP_ID, 'redirect');
			return;
		}

		if (in_array($template, self::SKIP_TEMPLATES, true)) {
			return;
		}

		// Portal templates render for identity sessions too — those are
		// anonymous to NC (isLoggedIn() is false) but are real guests.
		// renderAs 'guest' (e.g. the anonymous extmail optout page) renders
		// inside the same guest layout and must reach the guest asset
		// registration path as well.
		$isPortalRender = str_starts_with($template, 'portal/');
		if (!$event->isLoggedIn() && !$isPortalRender && !$isGuestRender) {
			return;
		}

		$params = $response->getParams();
		// Feedback mailto context: hand the raw request URI to the nav footer as a
		// template param — templates must never read $_SERVER themselves.
		if (!is_string($params['appFeedbackPageUrl'] ?? null)) {
			$params['appFeedbackPageUrl'] = $this->request->getRequestUri();
		}
		$shellComplete = !empty($params['navigation']) && is_array($params['navigation']);

		$isPortalTemplate = str_starts_with($template, 'portal/');
		$isGuest = $this->permissionService->isGuest() || $isPortalTemplate || $isGuestRender;

		$l = $params['l'] ?? null;
		if (!$l instanceof IL10N) {
			$l = $this->l10nFactory->get(Application::APP_ID);
		}
		// Guest safety net (Atlas round 6 Lens 5): a page that reaches the
		// shell with the core-default IL10N but an external guest behind it
		// must still render navigation/meta in the guest's persisted
		// switcher language. NC-managed portal users are excluded — their
		// locale belongs to their NC profile (#23).
		if ($isGuest && !$this->permissionService->isNcManagedPortalUser()) {
			$guestLang = $this->localeFormat->guestPreferredLocale();
			if ($guestLang !== null && $guestLang !== $l->getLanguageCode()) {
				$l = $this->l10nFactory->get(Application::APP_ID, $guestLang);
				$params['l'] = $l;
			}
		}

		// Rate-limit HTML is returned from create-ticket while the URL still matches
		// /portal/tickets/create — path-based pageId would wrongly show "Create ticket".
		if ($template === 'portal/rate-limit') {
			$params['pageId'] = 'rate-limit';
		}
		if ($template === 'error') {
			$params['pageId'] = 'error';
			$errorMeta = $this->navigationContext->resolvePageMeta('error', $l);
			if (trim((string)($params['pageTitle'] ?? '')) === '') {
				$params['pageTitle'] = $errorMeta['pageTitle'];
			}
			if (trim((string)($params['pageHelp'] ?? '')) === '') {
				$params['pageHelp'] = $errorMeta['pageHelp'];
			}
			// E-07: the portal is the in-app home for portal-scope users — the
			// recovery CTA must point there, not at a dashboard they lack.
			if (!isset($params['isPortalHome'])) {
				$params['isPortalHome'] = $this->permissionService->isGuest()
					|| $this->permissionService->isRequester();
			}
			// Support handle (spec §7): a requester reaching a denied surface
			// leaves one structured WARN line.
			$this->permissionService->logRequesterScopeDenial(
				(string)($this->request->getRequestUri() ?? 'error')
			);
		}

		$pageId = (string)($params['pageId'] ?? $this->navigationContext->resolvePageIdFromPath());
		// Pure requesters get the portal shell on error/denial pages too —
		// staff chrome would only offer links into more denials (E-07).
		// Dual-role staff keep the staff shell: their error context is staff.
		$navMode = (string)($params['navMode'] ?? ($isGuest || $this->permissionService->isRequester() ? 'guest' : 'staff'));
		$scopeInput = is_array($params['scopeContext'] ?? null) ? $params['scopeContext'] : [];

		if (empty($params['shellWidth'])) {
			$params['shellWidth'] = $this->resolveShellWidth($pageId);
		}

		if ($shellComplete) {
			$params['pageId'] = $pageId;
			$params = $this->mergeSidebarFooterStats($params, $navMode);
			$params = $this->mergeGuestShellParams($params, $isGuest || $navMode === 'guest');
			$params = $this->mergeGuestLanguageParams($params, $navMode);
			$response->setParams($params);
			$this->frontEndAssets->registerForPage($pageId, $navMode, $params);
			return;
		}

		$params['pageId'] = $pageId;
		if (trim((string)($params['pageTitle'] ?? '')) === '') {
			$meta = $this->navigationContext->resolvePageMeta($pageId, $l);
			$params['pageTitle'] = $meta['pageTitle'];
			if (trim((string)($params['pageHelp'] ?? '')) === '') {
				$params['pageHelp'] = $meta['pageHelp'];
			}
		} elseif (trim((string)($params['pageHelp'] ?? '')) === '') {
			$params['pageHelp'] = $this->navigationContext->resolvePageMeta($pageId, $l)['pageHelp'];
		}
		$params['navMode'] = $navMode;
		$settingsSection = isset($params['settingsSection']) ? (string)$params['settingsSection'] : null;
		if ($settingsSection === '') {
			$settingsSection = null;
		}
		$params['navigation'] = $this->navigationContext->buildNavigation(
			$pageId,
			$navMode,
			$l,
			$this->urlGenerator,
			$settingsSection,
		);
		$canonicalUrls = $this->navigationContext->buildCanonicalUrls($this->urlGenerator);
		$params['urls'] = array_merge($canonicalUrls, is_array($params['urls'] ?? null) ? $params['urls'] : []);
		if (!isset($params['urls']['settingsSections'])) {
			$params['urls']['settingsSections'] = $canonicalUrls['settingsSections'] ?? [];
		}
		$params['clientHints'] = $params['clientHints'] ?? $this->localeFormat->clientHints();
		$params['localeFormat'] = $params['localeFormat'] ?? $this->localeFormat;
		$params['scopeContext'] = $this->navigationContext->buildScopeContext($scopeInput, $navMode, $l);
		$params['isGuest'] = $isGuest;
		// Guest membership wins for chrome flags (dual-role stays portal-scoped).
		$params['isAdmin'] = $params['isAdmin'] ?? (!$this->permissionService->isGuest() && $this->permissionService->isHelpdeskAdmin());
		$params['isAgent'] = $params['isAgent'] ?? (!$this->permissionService->isGuest() && $this->permissionService->isAgent());
		$params['canExportData'] = $params['canExportData'] ?? $this->permissionService->canExportData();
		$params['kbIndexAvailable'] = $params['kbIndexAvailable'] ?? $this->permissionService->isKnowledgeBaseIndexAvailable();
		$params['showKnowledgeBase'] = $params['showKnowledgeBase'] ?? $this->permissionService->isKnowledgeBasePortalContentEnabled();

		if (!isset($params['urlGenerator'])) {
			$params['urlGenerator'] = $this->urlGenerator;
		}

		if ($navMode !== 'guest' && trim((string)($params['pageHeaderActionsHtml'] ?? '')) === '') {
			$params['pageHeaderActionsHtml'] = $this->navigationContext->buildDefaultHeaderActions(
				$pageId,
				$l,
				$this->urlGenerator,
				$params,
			);
		} elseif ($navMode === 'guest') {
			$params['pageHeaderActionsHtml'] = '';
		}

		$params = $this->mergeSidebarFooterStats($params, $navMode);
		$params = $this->mergeGuestShellParams($params, $isGuest || $navMode === 'guest');
		$params = $this->mergeGuestLanguageParams($params, $navMode);

		$this->frontEndAssets->registerForPage($pageId, $navMode, $params);

		$response->setParams($params);
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	private function mergeSidebarFooterStats(array $params, string $navMode): array
	{
		$current = is_array($params['stats'] ?? null) ? $params['stats'] : null;
		$needsTotal = $current === null || !isset($current['total']);
		$needsOpen = $current === null || !isset($current['open']);
		if (!$needsTotal && !$needsOpen) {
			return $params;
		}
		$footerStats = $this->navigationContext->buildSidebarFooterStats($navMode);
		if ($footerStats === null) {
			return $params;
		}
		if ($current === null) {
			$params['stats'] = $footerStats;
			return $params;
		}
		if ($needsTotal) {
			$current['total'] = $footerStats['total'];
		}
		if ($needsOpen) {
			$current['open'] = $footerStats['open'];
		}
		$params['stats'] = $current;
		return $params;
	}

	/**
	 * @param array<string,mixed> $params
	 * @param bool $guestShell Whether the guest sidebar chrome renders —
	 *                         true for guest/portal renders AND for
	 *                         NC-managed requesters on non-portal guest-nav
	 *                         pages (e.g. error.php), where isGuest stays
	 *                         false but the same exit block must render.
	 * @return array<string,mixed>
	 */
	private function mergeGuestShellParams(array $params, bool $guestShell): array
	{
		if (!$guestShell) {
			return $params;
		}
		// NC-managed sessions (internal requesters + dual-role staff) get the
		// exit-block nav variant on EVERY guest-nav page — not only pages
		// rendered via GuestPortalPageService. Without this, a requester on a
		// non-portal guest-nav page (e.g. error.php) saw the portal logout
		// form, which is meaningless or destructive on an NC session (D-R07).
		if (!isset($params['isRequester'])) {
			$params['isRequester'] = $this->permissionService->isNcManagedPortalUser();
		}
		if (trim((string)($params['requesttoken'] ?? '')) === '') {
			$params['requesttoken'] = Util::callRegister();
		}
		if (!isset($params['currentUser'])) {
			$params['currentUser'] = $this->userSession->getUser();
		}
		// #26: dual-role staff need the way back to the staff ticket list —
		// the nav link renders only when both params are truthy.
		if (!isset($params['canViewStaff'])) {
			$params['canViewStaff'] = $this->permissionService->canViewStaffTicketList(
				(string)($this->permissionService->getCurrentUserId() ?? '')
			);
		}
		if (!isset($params['staffViewUrl']) || $params['staffViewUrl'] === '') {
			$params['staffViewUrl'] = $this->urlGenerator->linkToRoute('ticketcheck.page.index');
		}
		// #27: NC-managed portal users get their NC avatar; guests/identity
		// actors get null → the nav renders the initials tile.
		if (!isset($params['avatarUrl'])) {
			$params['avatarUrl'] = $this->ncManagedAvatarUrl();
		}
		return $params;
	}

	/**
	 * #27: real NC avatar URL for NC-managed portal users only; fail-open to
	 * null (initials fallback) for external guests, identity sessions, and
	 * any avatar lookup error.
	 */
	private function ncManagedAvatarUrl(): ?string
	{
		if (!$this->permissionService->isNcManagedPortalUser()) {
			return null;
		}
		$uid = $this->permissionService->getCurrentUserId();
		if ($uid === null || $uid === '') {
			return null;
		}
		try {
			// The core avatar route serves the custom avatar or the
			// generated initials fallback — the URL is always renderable.
			return $this->urlGenerator->linkToRoute('core.avatar.getAvatar', [
				'userId' => $uid,
				'size' => 64,
			]);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Guest language switcher visibility + options (#23): Nextcloud-managed
	 * portal users (internal requesters and dual-role staff) have their
	 * locale owned by their Nextcloud profile, so the switcher is hidden
	 * for them exactly like the other guest-only controls. External guests
	 * (and contained NC guests, whose app account is portal-managed) get
	 * every shipped locale, derived from l10n/*.json — never a hardcoded
	 * EN/DE pair.
	 *
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	private function mergeGuestLanguageParams(array $params, string $navMode): array
	{
		$ncManaged = $this->permissionService->isNcManagedPortalUser();
		$show = $navMode === 'guest' && !$ncManaged;
		$params['isNcManagedPortalUser'] = $ncManaged;
		$params['showGuestLanguageSwitcher'] = $show;
		$params['guestLanguageOptions'] = $show ? $this->localeFormat->guestLanguageOptions() : [];
		return $params;
	}

	/**
	 * Resolved themed instance name (#38); the optional dependency keeps
	 * legacy manual listener constructions working in unit tests.
	 */
	private function instanceName(): string
	{
		return $this->instanceBrand?->name() ?? InstanceBrandService::FALLBACK_NAME;
	}

	/**
	 * Mirror PageRenderTrait shell-width defaults for legacy render paths.
	 */
	private function resolveShellWidth(string $pageId): string
	{
		$constrained = [
			'settings',
			'export',
			'ticket-form',
			'project-form',
			'customer-form',
			'guest-form',
			'guest-edit',
			'kb-form',
			'portal-password',
			'portal-signin',
			'portal-email-prefs',
			'access-denied',
		];
		$wide = [
			'tickets',
			'tickets-kanban',
			'my-requests',
			'dashboard',
			'projects',
			'customers',
			'guests',
			'guests-migration',
			'kb',
			'portal-home',
			'portal-tickets',
		];
		if (in_array($pageId, $constrained, true)) {
			return 'constrained';
		}
		if (in_array($pageId, $wide, true)) {
			return 'wide';
		}
		return 'standard';
	}
}
