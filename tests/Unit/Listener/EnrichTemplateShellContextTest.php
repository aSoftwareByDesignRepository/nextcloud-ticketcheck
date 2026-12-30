<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Listener;

use OCA\Ticketcheck\AppInfo\Application;
use OCA\Ticketcheck\Listener\EnrichTemplateShellContext;
use OCA\Ticketcheck\Service\CSPService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\InstanceBrandService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

class EnrichTemplateShellContextTest extends TestCase
{
    public function testInjectsNavigationForStaffDashboardTemplate(): void
    {
        $navigation = [[
            'group' => 'Operations',
            'items' => [['id' => 'dashboard', 'label' => 'Dashboard', 'url' => '/d', 'icon' => 'layout-grid', 'active' => true, 'hint' => '']],
        ]];
        // buildCanonicalUrls always carries a settingsSections map (multipage
        // settings) — mirror the real NavigationContextService shape.
        $urls = ['dashboard' => '/d', 'settingsSections' => ['access' => '/s/access']];
        $clientHints = ['locale' => 'en', 'htmlLang' => 'en-GB'];

        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->method('resolvePageIdFromPath')->willReturn('dashboard');
        $navContext->method('buildNavigation')->willReturn($navigation);
        $navContext->method('buildCanonicalUrls')->willReturn($urls);
        $navContext->method('buildScopeContext')->willReturn(['roleLabel' => 'Agent', 'roleBadge' => 'agent']);
        $navContext->method('resolvePageMeta')->willReturn(['pageTitle' => 'Dashboard', 'pageHelp' => '']);

        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(false);
        $perm->method('isHelpdeskAdmin')->willReturn(false);
        $perm->method('isAgent')->willReturn(true);
        $perm->method('isKnowledgeBaseIndexAvailable')->willReturn(true);
        $perm->method('isKnowledgeBasePortalContentEnabled')->willReturn(true);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn($clientHints);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $l10n = $this->createMock(IL10N::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $response = new TemplateResponse(Application::APP_ID, 'dashboard', ['stats' => []]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $frontEndAssets = $this->createMock(FrontEndAssetService::class);

        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn(null);
        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $frontEndAssets, $cspService, $urlGenerator, $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $params = $response->getParams();
        $this->assertSame($navigation, $params['navigation']);
        $this->assertSame('dashboard', $params['pageId']);
        $this->assertSame('staff', $params['navMode']);
        $this->assertSame($urls, $params['urls']);
        $this->assertSame($clientHints, $params['clientHints']);
    }

    public function testSkipsWhenNavigationAlreadySet(): void
    {
        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->expects($this->never())->method('buildNavigation');
        $navContext->method('resolvePageIdFromPath')->willReturn('tickets');

        $perm = $this->createMock(PermissionService::class);
        $localeFormat = $this->createMock(LocaleFormatService::class);
        $urlGenerator = $this->createMock(IURLGenerator::class);
        $l10nFactory = $this->createMock(IFactory::class);

        $existing = [['group' => 'X', 'items' => []]];
        $response = new TemplateResponse(Application::APP_ID, 'tickets', ['navigation' => $existing]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $frontEndAssets = $this->createMock(FrontEndAssetService::class);
        $frontEndAssets->expects($this->once())->method('registerForPage');

        $userSession = $this->createMock(IUserSession::class);
        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $frontEndAssets, $cspService, $urlGenerator, $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $this->assertSame($existing, $response->getParams()['navigation']);
    }

    public function testPreservesControllerPageHeaderActionsWhenNavigationAlreadySet(): void
    {
        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->expects($this->never())->method('buildNavigation');
        $navContext->method('resolvePageIdFromPath')->willReturn('tickets');
        $navContext->expects($this->never())->method('buildDefaultHeaderActions');

        $perm = $this->createMock(PermissionService::class);
        $localeFormat = $this->createMock(LocaleFormatService::class);
        $urlGenerator = $this->createMock(IURLGenerator::class);
        $l10nFactory = $this->createMock(IFactory::class);

        $headerHtml = '<a href="/apps/ticketcheck/tickets/create" class="helpdesk-btn helpdesk-btn--primary">New Ticket</a>';
        $response = new TemplateResponse(Application::APP_ID, 'tickets', [
            'navigation' => [['group' => 'X', 'items' => []]],
            'pageHeaderActionsHtml' => $headerHtml,
        ]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $frontEndAssets = $this->createMock(FrontEndAssetService::class);
        $userSession = $this->createMock(IUserSession::class);
        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $frontEndAssets, $cspService, $urlGenerator, $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $this->assertSame($headerHtml, $response->getParams()['pageHeaderActionsHtml']);
    }

    public function testPortalRateLimitTemplateForcesPageIdDespiteCreateTicketPath(): void
    {
        $navigation = [[
            'group' => 'Support',
            'items' => [['id' => 'portal-home', 'label' => 'Home', 'url' => '/h', 'icon' => 'home', 'active' => true, 'hint' => '']],
        ]];
        $urls = ['portalHome' => '/h'];
        $clientHints = ['locale' => 'en', 'htmlLang' => 'en-GB'];

        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->method('resolvePageIdFromPath')->willReturn('portal-create');
        $navContext->method('buildNavigation')->willReturn($navigation);
        $navContext->method('buildCanonicalUrls')->willReturn($urls);
        $navContext->method('buildScopeContext')->willReturn(['roleLabel' => 'Guest', 'roleBadge' => 'guest']);
        $navContext->method('resolvePageMeta')->willReturn(['pageTitle' => 'Please Slow Down', 'pageHelp' => 'Too many requests']);

        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(true);
        $perm->method('isHelpdeskAdmin')->willReturn(false);
        $perm->method('isAgent')->willReturn(false);
        $perm->method('isKnowledgeBaseIndexAvailable')->willReturn(false);
        $perm->method('isKnowledgeBasePortalContentEnabled')->willReturn(false);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn($clientHints);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $l10n = $this->createMock(IL10N::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $response = new TemplateResponse(Application::APP_ID, 'portal/rate-limit', [
            'l' => $l10n,
            'urlGenerator' => $urlGenerator,
            'requesttoken' => 'unit-test-csrf',
        ]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $frontEndAssets = $this->createMock(FrontEndAssetService::class);
        $frontEndAssets->expects($this->once())->method('registerForPage')->with(
            'rate-limit',
            'guest',
            $this->callback(static function (array $p): bool {
                return ($p['pageId'] ?? '') === 'rate-limit';
            }),
        );

        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn(null);
        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $frontEndAssets, $cspService, $urlGenerator, $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $this->assertSame('rate-limit', $response->getParams()['pageId']);
    }

    public function testDualRoleGuestDoesNotGetAdminAgentShellFlags(): void
    {
        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->method('resolvePageIdFromPath')->willReturn('portal-home');
        $navContext->method('buildNavigation')->willReturn([]);
        $navContext->method('buildCanonicalUrls')->willReturn(['portalHome' => '/h']);
        $navContext->method('buildScopeContext')->willReturn(['roleLabel' => 'Guest', 'roleBadge' => 'guest']);
        $navContext->method('resolvePageMeta')->willReturn(['pageTitle' => 'Home', 'pageHelp' => '']);

        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(true);
        $perm->method('isHelpdeskAdmin')->willReturn(true);
        $perm->method('isAgent')->willReturn(true);
        $perm->method('canExportData')->willReturn(false);
        $perm->method('isKnowledgeBaseIndexAvailable')->willReturn(false);
        $perm->method('isKnowledgeBasePortalContentEnabled')->willReturn(false);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn(['locale' => 'en', 'htmlLang' => 'en']);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $l10n = $this->createMock(IL10N::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $response = new TemplateResponse(Application::APP_ID, 'portal/index', [
            'l' => $l10n,
            'urlGenerator' => $urlGenerator,
            'requesttoken' => 'unit-test-csrf',
        ]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $listener = new EnrichTemplateShellContext(
            $navContext,
            $perm,
            $localeFormat,
            $this->createMock(FrontEndAssetService::class),
            $cspService,
            $urlGenerator,
            $l10nFactory,
            $this->createMock(IUserSession::class),
            $this->createMock(IRequest::class),
        );
        $listener->handle($event);

        $params = $response->getParams();
        $this->assertTrue($params['isGuest']);
        $this->assertFalse($params['isAdmin']);
        $this->assertFalse($params['isAgent']);
    }

    /**
     * Regression: the anonymous extmail optout page renders via renderAs 'guest'
     * on a non-portal template — the listener must NOT early-return, and the
     * guest asset registration path must run (app + guest-portal CSS).
     */
    public function testAnonymousGuestRenderOptoutReachesGuestAssetRegistration(): void
    {
        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->method('resolvePageIdFromPath')->willReturn('dashboard');
        $navContext->method('buildNavigation')->willReturn([]);
        $navContext->method('buildCanonicalUrls')->willReturn(['portalHome' => '/h']);
        $navContext->method('buildScopeContext')->willReturn(['roleLabel' => 'Guest', 'roleBadge' => 'guest']);
        $navContext->method('resolvePageMeta')->willReturn(['pageTitle' => 'E-mail preferences', 'pageHelp' => '']);
        $navContext->method('buildSidebarFooterStats')->willReturn(null);

        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(false);
        $perm->method('isRequester')->willReturn(false);
        $perm->method('isHelpdeskAdmin')->willReturn(false);
        $perm->method('isAgent')->willReturn(false);
        $perm->method('canExportData')->willReturn(false);
        $perm->method('isKnowledgeBaseIndexAvailable')->willReturn(false);
        $perm->method('isKnowledgeBasePortalContentEnabled')->willReturn(false);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn(['locale' => 'en', 'htmlLang' => 'en']);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $l10n = $this->createMock(IL10N::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $response = new TemplateResponse(Application::APP_ID, 'optout', [
            'state' => 'invalid',
            'formUrl' => '/apps/ticketcheck/extmail/optout',
            'pageId' => 'extmail-optout',
            'navMode' => 'guest',
            'requesttoken' => 'unit-test-csrf',
            'l' => $l10n,
        ], TemplateResponse::RENDER_AS_GUEST);
        // Anonymous request — BeforeTemplateRenderedEvent::isLoggedIn() is false.
        $event = new BeforeTemplateRenderedEvent(false, $response);

        $frontEndAssets = $this->createMock(FrontEndAssetService::class);
        $frontEndAssets->expects($this->once())->method('registerForPage')->with(
            'extmail-optout',
            'guest',
            $this->callback(static function (array $p): bool {
                return ($p['navMode'] ?? '') === 'guest';
            }),
        );

        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn(null);
        $cspService = $this->createMock(CSPService::class);
        $cspService->expects($this->once())->method('applyPolicyWithNonce')->with(
            $this->anything(),
            'guest',
        )->willReturnArgument(0);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $frontEndAssets, $cspService, $urlGenerator, $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $params = $response->getParams();
        $this->assertSame('guest', $params['navMode']);
        $this->assertTrue($params['isGuest']);
    }

    /**
     * Security: an anonymous request to a non-portal, non-guest app template
     * must still early-return — no asset/param enrichment leaks to renders the
     * app did not deliberately publish.
     */
    public function testAnonymousNonGuestNonPortalRenderStillEarlyReturns(): void
    {
        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->expects($this->never())->method('buildNavigation');

        $perm = $this->createMock(PermissionService::class);
        $localeFormat = $this->createMock(LocaleFormatService::class);
        $urlGenerator = $this->createMock(IURLGenerator::class);
        $l10nFactory = $this->createMock(IFactory::class);

        $response = new TemplateResponse(Application::APP_ID, 'tickets', [], TemplateResponse::RENDER_AS_USER);
        $event = new BeforeTemplateRenderedEvent(false, $response);

        $frontEndAssets = $this->createMock(FrontEndAssetService::class);
        $frontEndAssets->expects($this->never())->method('registerForPage');

        $userSession = $this->createMock(IUserSession::class);
        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $frontEndAssets, $cspService, $urlGenerator, $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $this->assertArrayNotHasKey('navigation', $response->getParams());
    }

    /**
     * #23 persona gate: a contained guest in guest mode gets the language
     * switcher with the options LocaleFormatService provides; the listener
     * must pass them through untouched (roster correctness is pinned by
     * LocaleRosterContractTest against the shipped l10n catalogs).
     */
    public function testGuestLanguageSwitcherShownForContainedGuestWithOptions(): void
    {
        $options = [
            ['code' => 'en', 'label' => 'English', 'short' => 'EN'],
            ['code' => 'fr', 'label' => 'Français', 'short' => 'FR'],
        ];

        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->method('resolvePageIdFromPath')->willReturn('portal-home');
        $navContext->method('buildNavigation')->willReturn([]);
        $navContext->method('buildCanonicalUrls')->willReturn(['portalHome' => '/h']);
        $navContext->method('buildScopeContext')->willReturn(['roleLabel' => 'Guest', 'roleBadge' => 'guest']);
        $navContext->method('resolvePageMeta')->willReturn(['pageTitle' => 'Home', 'pageHelp' => '']);

        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(true);
        $perm->method('isNcManagedPortalUser')->willReturn(false);
        $perm->method('isHelpdeskAdmin')->willReturn(false);
        $perm->method('isAgent')->willReturn(false);
        $perm->method('canExportData')->willReturn(false);
        $perm->method('isKnowledgeBaseIndexAvailable')->willReturn(false);
        $perm->method('isKnowledgeBasePortalContentEnabled')->willReturn(false);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn(['locale' => 'en', 'htmlLang' => 'en']);
        $localeFormat->expects($this->once())->method('guestLanguageOptions')->willReturn($options);

        $l10n = $this->createMock(IL10N::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $response = new TemplateResponse(Application::APP_ID, 'portal/index', [
            'l' => $l10n,
            'requesttoken' => 'unit-test-csrf',
        ]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn(null);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $this->createMock(FrontEndAssetService::class), $cspService, $this->createMock(IURLGenerator::class), $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $params = $response->getParams();
        $this->assertTrue($params['showGuestLanguageSwitcher']);
        $this->assertFalse($params['isNcManagedPortalUser']);
        $this->assertSame($options, $params['guestLanguageOptions']);
    }

    /**
     * #23 persona gate: an NC-managed portal user (internal requester or
     * dual-role staff in guest mode) must NOT get the switcher — their
     * locale belongs to their Nextcloud profile. Options must not even be
     * computed for them.
     */
    public function testGuestLanguageSwitcherHiddenForNcManagedPortalUser(): void
    {
        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->method('resolvePageIdFromPath')->willReturn('portal-home');
        $navContext->method('buildNavigation')->willReturn([]);
        $navContext->method('buildCanonicalUrls')->willReturn(['portalHome' => '/h']);
        $navContext->method('buildScopeContext')->willReturn(['roleLabel' => 'Requester', 'roleBadge' => 'requester']);
        $navContext->method('resolvePageMeta')->willReturn(['pageTitle' => 'Home', 'pageHelp' => '']);

        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(false);
        $perm->method('isRequester')->willReturn(true);
        $perm->method('isNcManagedPortalUser')->willReturn(true);
        $perm->method('isHelpdeskAdmin')->willReturn(false);
        $perm->method('isAgent')->willReturn(false);
        $perm->method('canExportData')->willReturn(false);
        $perm->method('isKnowledgeBaseIndexAvailable')->willReturn(false);
        $perm->method('isKnowledgeBasePortalContentEnabled')->willReturn(false);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn(['locale' => 'en', 'htmlLang' => 'en']);
        $localeFormat->expects($this->never())->method('guestLanguageOptions');

        $l10n = $this->createMock(IL10N::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $response = new TemplateResponse(Application::APP_ID, 'portal/index', [
            'l' => $l10n,
            'requesttoken' => 'unit-test-csrf',
        ]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn(null);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $this->createMock(FrontEndAssetService::class), $cspService, $this->createMock(IURLGenerator::class), $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $params = $response->getParams();
        $this->assertSame('guest', $params['navMode']);
        $this->assertFalse($params['showGuestLanguageSwitcher']);
        $this->assertTrue($params['isNcManagedPortalUser']);
        $this->assertSame([], $params['guestLanguageOptions']);
    }

    /**
     * #26 follow-up: a requester on a NON-portal guest-nav page (error.php,
     * isGuest stays false) must still get the exit-block shell params —
     * isRequester + canViewStaff + staffViewUrl — otherwise the sidebar
     * falls through to the portal logout form, which is meaningless or
     * destructive on an NC session (D-R07/NN-07).
     */
    public function testRequesterOnNonPortalGuestNavPageGetsExitBlockParams(): void
    {
        $navContext = $this->createMock(NavigationContextService::class);
        $navContext->method('buildNavigation')->willReturn([]);
        $navContext->method('buildCanonicalUrls')->willReturn(['portalHome' => '/h']);
        $navContext->method('buildScopeContext')->willReturn(['roleLabel' => 'Requester', 'roleBadge' => 'requester']);
        $navContext->method('resolvePageMeta')->willReturn(['pageTitle' => 'Error', 'pageHelp' => '']);
        $navContext->method('buildSidebarFooterStats')->willReturn(null);

        $perm = $this->createMock(PermissionService::class);
        $perm->method('isGuest')->willReturn(false);
        $perm->method('isRequester')->willReturn(true);
        $perm->method('isNcManagedPortalUser')->willReturn(true);
        $perm->method('isHelpdeskAdmin')->willReturn(false);
        $perm->method('isAgent')->willReturn(false);
        $perm->method('canExportData')->willReturn(false);
        $perm->method('isKnowledgeBaseIndexAvailable')->willReturn(false);
        $perm->method('isKnowledgeBasePortalContentEnabled')->willReturn(false);
        $perm->method('getCurrentUserId')->willReturn('req1');
        $perm->method('canViewStaffTicketList')->with('req1')->willReturn(false);

        $localeFormat = $this->createMock(LocaleFormatService::class);
        $localeFormat->method('clientHints')->willReturn(['locale' => 'en', 'htmlLang' => 'en']);

        $l10n = $this->createMock(IL10N::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRoute')->willReturn('/mock');
        $urlGenerator->method('linkToDefaultPageUrl')->willReturn('/home');

        // Non-portal template: the 'error' path forces navMode 'guest' for a
        // requester even though isGuest is false.
        $response = new TemplateResponse(Application::APP_ID, 'error', [
            'l' => $l10n,
            'requesttoken' => 'unit-test-csrf',
        ]);
        $event = new BeforeTemplateRenderedEvent(true, $response);

        $cspService = $this->createMock(CSPService::class);
        $cspService->method('applyPolicyWithNonce')->willReturnArgument(0);
        $userSession = $this->createMock(IUserSession::class);
        $userSession->method('getUser')->willReturn(null);
        $listener = new EnrichTemplateShellContext($navContext, $perm, $localeFormat, $this->createMock(FrontEndAssetService::class), $cspService, $urlGenerator, $l10nFactory, $userSession, $this->createMock(IRequest::class));
        $listener->handle($event);

        $params = $response->getParams();
        $this->assertSame('guest', $params['navMode']);
        $this->assertTrue($params['isRequester']);
        $this->assertTrue($params['isNcManagedPortalUser']);
        $this->assertFalse($params['canViewStaff']);
        $this->assertSame('/mock', $params['staffViewUrl']);
    }

    private function brandService(string $name): InstanceBrandService
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')
            ->with('theming', 'name', InstanceBrandService::FALLBACK_NAME)
            ->willReturn($name);
        return new InstanceBrandService($config);
    }

    /**
     * #38: the brand name is guaranteed on every Ticketcheck response, even
     * for templates in SKIP_TEMPLATES (access-denied returns before shell build).
     */
    public function testInjectsInstanceNameIntoSkippedAccessDeniedTemplate(): void
    {
        $response = new TemplateResponse(Application::APP_ID, 'access-denied', ['message' => 'denied']);
        $event = new BeforeTemplateRenderedEvent(false, $response);

        $listener = new EnrichTemplateShellContext(
            $this->createMock(NavigationContextService::class),
            $this->createMock(PermissionService::class),
            $this->createMock(LocaleFormatService::class),
            $this->createMock(FrontEndAssetService::class),
            $this->createMock(CSPService::class),
            $this->createMock(IURLGenerator::class),
            $this->createMock(IFactory::class),
            $this->createMock(IUserSession::class),
            $this->createMock(IRequest::class),
            $this->brandService('Acme Workspace'),
        );
        $listener->handle($event);

        self::assertSame('Acme Workspace', $response->getParams()['instanceName']);
    }

    public function testInjectsDefaultInstanceNameWhenBrandDependencyAbsent(): void
    {
        $response = new TemplateResponse(Application::APP_ID, 'access-denied', []);
        $event = new BeforeTemplateRenderedEvent(false, $response);

        $listener = new EnrichTemplateShellContext(
            $this->createMock(NavigationContextService::class),
            $this->createMock(PermissionService::class),
            $this->createMock(LocaleFormatService::class),
            $this->createMock(FrontEndAssetService::class),
            $this->createMock(CSPService::class),
            $this->createMock(IURLGenerator::class),
            $this->createMock(IFactory::class),
            $this->createMock(IUserSession::class),
            $this->createMock(IRequest::class),
        );
        $listener->handle($event);

        self::assertSame('Nextcloud', $response->getParams()['instanceName']);
    }

    public function testPreservesExplicitControllerInstanceName(): void
    {
        $response = new TemplateResponse(Application::APP_ID, 'access-denied', [
            'instanceName' => 'Controller Supplied Name',
        ]);
        $event = new BeforeTemplateRenderedEvent(false, $response);

        $listener = new EnrichTemplateShellContext(
            $this->createMock(NavigationContextService::class),
            $this->createMock(PermissionService::class),
            $this->createMock(LocaleFormatService::class),
            $this->createMock(FrontEndAssetService::class),
            $this->createMock(CSPService::class),
            $this->createMock(IURLGenerator::class),
            $this->createMock(IFactory::class),
            $this->createMock(IUserSession::class),
            $this->createMock(IRequest::class),
            $this->brandService('Acme Workspace'),
        );
        $listener->handle($event);

        self::assertSame('Controller Supplied Name', $response->getParams()['instanceName']);
    }
}
