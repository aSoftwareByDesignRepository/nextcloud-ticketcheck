<?php

declare(strict_types=1);

/**
 * Guest portal page renderer.
 *
 * Single render path for every `CustomerPortalController` GET that returns
 * HTML. Wraps `TemplateResponse(..., 'guest')` and merges the base layout
 * params expected by `templates/layout.guest.php` (translations, theme color,
 * GDPR ack, etc.). Shell context (navigation, urls, scope strip, client
 * hints, asset registration) is handled by `EnrichTemplateShellContext` for
 * any template path starting with `portal/`.
 *
 * @copyright Copyright (c) 2026 Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Util;

class GuestPortalPageService
{
	public function __construct(
		private readonly GuestLayoutParamsProvider $layoutParams,
		private readonly NavigationContextService $navigation,
		private readonly PermissionService $permission,
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserSession $userSession,
		private readonly IFactory $l10nFactory,
		private readonly ?LocaleFormatService $localeFormat = null,
	) {
	}

	/**
	 * IL10N for portal rendering. External/contained guests render in their
	 * persisted switcher language (identity locale → session → legacy user
	 * value); Nextcloud-managed portal users keep the core-resolved
	 * instance from their NC profile (#23). Without this, the switcher
	 * stored the choice but every portal page rendered in the instance
	 * default (Atlas round 6 Lens 5).
	 */
	private function guestLanguage(): ?string
	{
		if ($this->localeFormat !== null && !$this->permission->isNcManagedPortalUser()) {
			return $this->localeFormat->guestPreferredLocale();
		}
		return null;
	}

	private function portalL10n(): \OCP\IL10N
	{
		$guestLang = $this->guestLanguage();
		if ($guestLang !== null) {
			return $this->l10nFactory->get(Application::APP_ID, $guestLang);
		}
		return $this->l10nFactory->get(Application::APP_ID);
	}

	/**
	 * Render a guest portal page.
	 *
	 * @param string $template         Template path under `templates/`, e.g. `portal/index`.
	 * @param string $pageId           Stable id matching `FrontEndAssetService` map (e.g. `portal-home`).
	 * @param array<string, mixed> $bodyParams Page-specific template params.
	 * @param string $pageTitle        Heading text for the page. When empty, `NavigationContextService::resolvePageMeta` fills it.
	 * @param string $pageHelp         Lead paragraph under the title. When empty, same fallback as above.
	 * @param array<string, mixed> $scopeContext Optional scope-strip context (projectName, customerName, scopeTicketRef, …).
	 */
	public function render(
		string $template,
		string $pageId,
		array $bodyParams = [],
		string $pageTitle = '',
		string $pageHelp = '',
		array $scopeContext = [],
	): TemplateResponse {
		$l = $this->portalL10n();

		$base = $this->layoutParams->getParams();

		// `Util::callRegister()` requires the `\OC` bootstrap; in unit tests
		// (which run without `\OC`) it would throw `Class "OC" not found`. We
		// guard it so the service stays directly unit-testable. The real
		// guest portal always runs in a fully-bootstrapped Nextcloud, where
		// the token will be present as expected.
		$requesttoken = '';
		if (class_exists('OC', false)) {
			$requesttoken = Util::callRegister();
		}

		$shell = [
			'pageId' => $pageId,
			'pageTitle' => $pageTitle,
			'pageHelp' => $pageHelp,
			'navMode' => 'guest',
			'urlGenerator' => $this->urlGenerator,
			'currentUser' => $this->userSession->getUser(),
			// Identity sessions have no IUser — the nav template falls back to
			// these for the avatar/name/email (spec §9.3 display model).
			'user_display_name' => $this->permission->getCurrentUserDisplayName() ?? 'Guest',
			'user_display_email' => $this->permission->getCurrentUserEmail() ?? '',
			'requesttoken' => $requesttoken,
			// NC-managed sessions (internal requesters + dual-role staff) get
			// the requester nav variant — guest-only items (logout/password/
			// deletion) are meaningless or destructive on an NC session
			// (spec D-R07 / NN-07).
			'isRequester' => $this->permission->isNcManagedPortalUser(),
			// #26: dual-role staff (portal surface, staff rights) get a way back
			// to the staff ticket list — the link exists only when the actor may
			// actually see it.
			'canViewStaff' => $this->permission->canViewStaffTicketList(
				(string)($this->permission->getCurrentUserId() ?? '')
			),
			'staffViewUrl' => $this->urlGenerator->linkToRoute('ticketcheck.page.index'),
			// #27: NC-managed portal users show their real NC avatar; external
			// guests and identity actors keep the initials fallback.
			'avatarUrl' => $this->ncManagedAvatarUrl(),
			'canCreateTicket' => $this->navigation->canGuestCreateTicket(),
			'showKnowledgeBase' => $this->permission->isKnowledgeBasePortalContentEnabled(),
			'scopeContext' => $scopeContext,
			'portalSpeculationRules' => $this->buildPortalSpeculationRules(),
		];

		// `l` must always be the localised IL10N instance for the portal templates.
		$shell['l'] = $l;

		// Layout language hints: core's guest layout reads $_['language'] /
		// $_['locale'] / $_['direction'], which core otherwise derives from
		// the (absent) NC user — keep <html lang> in sync with the rendered
		// guest language instead of the instance default.
		$guestLang = $this->guestLanguage();
		if ($guestLang !== null) {
			$shell['language'] = LocaleFormatService::canonicalHtmlLangFromLocaleString($guestLang);
			$shell['locale'] = $l->getLocaleCode();
			$shell['direction'] = $this->l10nFactory->getLanguageDirection($guestLang);
		}

		$params = array_merge($base, $shell, $bodyParams);

		return new TemplateResponse(Application::APP_ID, $template, $params, 'guest');
	}

	/**
	 * #27: avatar URL for NC-managed portal users only — external guests and
	 * identity sessions have no NC account avatar, so they get null and the
	 * nav template renders the initials tile. Fail-open to initials on any
	 * avatar lookup error.
	 */
	private function ncManagedAvatarUrl(): ?string
	{
		if (!$this->permission->isNcManagedPortalUser()) {
			return null;
		}
		$uid = $this->permission->getCurrentUserId();
		if ($uid === null || $uid === '') {
			return null;
		}
		try {
			// The core avatar route serves the custom avatar or the generated
			// initials fallback — the URL is always renderable.
			return $this->urlGenerator->linkToRoute('core.avatar.getAvatar', [
				'userId' => $uid,
				'size' => 64,
			]);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Speculation Rules payload emitted by `templates/common/page-start.php`
	 * (`<script type="speculationrules">`). Gives the MPA guest portal
	 * SPA-like navigation: Chromium/Safari hover-prerender the target page,
	 * other engines prefetch it; unsupported browsers ignore the block.
	 *
	 * Scope: same-origin `/portal/*` GET pages only. Excluded on purpose:
	 *   - `/portal/api/*` and `/portal/rate-limit/*` (JSON endpoints),
	 *   - attachment downloads (`/portal/tickets/{id}/attachments/{id}`),
	 *   - `a[download]`, new-tab links, in-page `#` anchors, opt-outs.
	 *
	 * @return array<string, mixed>|null Null when the portal base URL cannot
	 *                                   be resolved (e.g. unit tests without
	 *                                   a URL generator route table).
	 */
	private function buildPortalSpeculationRules(): ?array
	{
		$portalBase = (string)$this->urlGenerator->linkToRoute('ticketcheck.customerPortal.index');
		if ($portalBase === '') {
			return null;
		}

		$where = [
			'and' => [
				['href_matches' => $portalBase . '*'],
				['not' => ['href_matches' => $portalBase . '/api/*']],
				['not' => ['href_matches' => $portalBase . '/rate-limit/*']],
				['not' => ['href_matches' => $portalBase . '/tickets/*/attachments/*']],
				['not' => ['selector_matches' => 'a[download], a[target], a[href^="#"], a[data-tc-no-prerender]']],
			],
		];

		return [
			'prefetch' => [
				['source' => 'document', 'where' => $where, 'eagerness' => 'moderate'],
			],
			'prerender' => [
				['source' => 'document', 'where' => $where, 'eagerness' => 'moderate'],
			],
		];
	}
}
