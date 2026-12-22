<?php

declare(strict_types=1);

/**
 * Settings controller for helpdesk app
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Db\EscalationRule;
use OCA\Ticketcheck\Db\EscalationRuleMapper;
use OCA\Ticketcheck\Db\TcTimeCaptureMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\LicenseService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\MailDiagnosticsService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\EmailService;
use OCA\Ticketcheck\Service\EmailHeaderSanitizer;
use OCA\Ticketcheck\Service\ExternalMailOptoutService;
use OCA\Ticketcheck\Service\SettingsSectionCatalog;
use OCA\Ticketcheck\Service\SlaPolicyService;
use OCA\Ticketcheck\Service\SlaSettingsException;
use OCA\Ticketcheck\Service\InboundMailAuthService;
use OCA\Ticketcheck\Service\InboundMailConfigService;
use OCA\Ticketcheck\Service\InboundMailDetectService;
use OCA\Ticketcheck\Service\InboundMailOAuthService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\Ticketcheck\Support\AboutProjectLinks;
use OCA\Ticketcheck\Support\HelpdeskSmtpClient;
use OCA\Ticketcheck\Support\ImapConnection;
use OCA\Ticketcheck\Support\ImapSyncClient;
use OCA\Ticketcheck\Support\SupportUsLinks;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Controller for settings management
 */
class SettingsController extends Controller
{
    use CSPTrait;
    use PageRenderTrait;

    /** @internal Preview scans at most this many users (performance / abuse guard). */
    private const APP_ACCESS_PREVIEW_USER_SEARCH_LIMIT = 1000;

    /** @internal Preview returns at most this many names per allow/block column. */
    private const APP_ACCESS_PREVIEW_LIST_LIMIT = 200;

    private PermissionService $permissionService;
    private EmailService $emailService;
    private IConfig $config;
    private IURLGenerator $urlGenerator;
    private \OCA\Ticketcheck\Service\CategoryService $categoryService;
    private EmailHeaderSanitizer $emailHeaderSanitizer;
    private IFactory $l10nFactory;
    private LoggerInterface $logger;
    private EscalationRuleMapper $escalationRuleMapper;
    private IUserManager $userManager;
    private IGroupManager $groupManager;
    private LocaleFormatService $localeFormat;
    private NavigationContextService $navigationContext;
    private FrontEndAssetService $frontEndAssets;
    private LicenseService $licenseService;
    private SettingsSectionCatalog $settingsSections;
    private IUserSession $userSession;
    private ?InboundMailConfigService $inboundMailConfig;
    private ?InboundMailAuthService $inboundMailAuth;
    private ?InboundMailDetectService $inboundMailDetect;
    private ?InboundMailOAuthService $inboundMailOAuth;
    private ?ProjectService $projectService;
    private ?\OCA\Ticketcheck\Service\TicketCategoryService $ticketCategories;
    private ?\OCA\Ticketcheck\Service\TicketStatusService $ticketStatuses;
    private ?\OCA\Ticketcheck\Service\TicketResourceService $ticketResources;
    private SlaPolicyService $slaPolicy;
    private ?\OCA\Ticketcheck\ConfigTransfer\TransferReceiptStore $transferReceipts;
    private ?\OCA\Ticketcheck\Agent\AgentSettingsPayload $agentSettings;
    private ?TcTimeCaptureMapper $timeCaptureMapper;
    private ?ExternalMailOptoutService $optout;
    private ?MailDiagnosticsService $mailDiagnostics;

    public function __construct(
        string $appName,
        IRequest $request,
        PermissionService $permissionService,
        EmailService $emailService,
        IConfig $config,
        IURLGenerator $urlGenerator,
        \OCA\Ticketcheck\Service\CategoryService $categoryService,
        EmailHeaderSanitizer $emailHeaderSanitizer,
        IFactory $l10nFactory,
        LoggerInterface $logger,
        EscalationRuleMapper $escalationRuleMapper,
        IUserManager $userManager,
        IGroupManager $groupManager,
        LocaleFormatService $localeFormat,
        NavigationContextService $navigationContext,
        FrontEndAssetService $frontEndAssets,
        LicenseService $licenseService,
        SettingsSectionCatalog $settingsSections,
        IUserSession $userSession,
        ?InboundMailConfigService $inboundMailConfig = null,
        ?InboundMailAuthService $inboundMailAuth = null,
        ?InboundMailDetectService $inboundMailDetect = null,
        ?InboundMailOAuthService $inboundMailOAuth = null,
        ?ProjectService $projectService = null,
        ?\OCA\Ticketcheck\Service\TicketCategoryService $ticketCategories = null,
        ?\OCA\Ticketcheck\Service\TicketStatusService $ticketStatuses = null,
        ?\OCA\Ticketcheck\Service\TicketResourceService $ticketResources = null,
        ?SlaPolicyService $slaPolicy = null,
        ?\OCA\Ticketcheck\ConfigTransfer\TransferReceiptStore $transferReceipts = null,
        ?\OCA\Ticketcheck\Agent\AgentSettingsPayload $agentSettings = null,
        ?TcTimeCaptureMapper $timeCaptureMapper = null,
        ?ExternalMailOptoutService $optout = null,
        ?MailDiagnosticsService $mailDiagnostics = null,
    ) {
        parent::__construct($appName, $request);
        $this->permissionService = $permissionService;
        $this->emailService = $emailService;
        $this->config = $config;
        $this->urlGenerator = $urlGenerator;
        $this->categoryService = $categoryService;
        $this->emailHeaderSanitizer = $emailHeaderSanitizer;
        $this->l10nFactory = $l10nFactory;
        $this->logger = $logger;
        $this->escalationRuleMapper = $escalationRuleMapper;
        $this->userManager = $userManager;
        $this->groupManager = $groupManager;
        $this->localeFormat = $localeFormat;
        $this->navigationContext = $navigationContext;
        $this->frontEndAssets = $frontEndAssets;
        $this->licenseService = $licenseService;
        $this->settingsSections = $settingsSections;
        $this->userSession = $userSession;
        $this->inboundMailConfig = $inboundMailConfig;
        $this->inboundMailAuth = $inboundMailAuth;
        $this->inboundMailDetect = $inboundMailDetect;
        $this->inboundMailOAuth = $inboundMailOAuth;
        $this->projectService = $projectService;
        $this->ticketCategories = $ticketCategories;
        $this->ticketStatuses = $ticketStatuses;
        $this->ticketResources = $ticketResources;
        $this->slaPolicy = $slaPolicy ?? new SlaPolicyService($config);
        $this->transferReceipts = $transferReceipts;
        $this->agentSettings = $agentSettings;
        $this->timeCaptureMapper = $timeCaptureMapper;
        $this->optout = $optout;
        $this->mailDiagnostics = $mailDiagnostics;
    }

    protected function getFrontEndAssetService(): FrontEndAssetService
    {
        return $this->frontEndAssets;
    }

    protected function getPermissionService(): PermissionService
    {
        return $this->permissionService;
    }

    protected function getUrlGenerator(): IURLGenerator
    {
        return $this->urlGenerator;
    }

    protected function getLocaleFormatService(): LocaleFormatService
    {
        return $this->localeFormat;
    }

    protected function getPageL10n(): IL10N
    {
        return $this->l10nFactory->get($this->appName);
    }

    protected function getNavigationContextService(): NavigationContextService
    {
        return $this->navigationContext;
    }

    /**
     * Legacy single-page settings URL — redirects to the default sub-page.
     * Hard-denies non-admins (error template); TicketCheck has no soft denial card.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): Response
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            $response = $this->renderAppPage(
                'error',
                [
                    'message' => $l->t('permission_denied_admin_only_settings'),
                    'error' => $l->t('access_denied'),
                ],
                'error',
                $l->t('access_denied'),
                $l->t('permission_denied_admin_only_settings'),
            );
            $response->setStatus(Http::STATUS_FORBIDDEN);
            return $this->configureCSPWithNonce($response, 'settings');
        }

        return new RedirectResponse($this->urlGenerator->linkToRoute(
            'ticketcheck.settings.section',
            ['section' => SettingsSectionCatalog::DEFAULT_SECTION],
        ));
    }

    /**
     * One settings sub-page per former mega-page section.
     *
     * The route requirement already restricts {section} to the allowlist; the
     * catalog check below is defense in depth so a route change can never open
     * an unvalidated template dispatch.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function section(string $section): Response
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            $response = $this->renderAppPage(
                'error',
                [
                    'message' => $l->t('permission_denied_admin_only_settings'),
                    'error' => $l->t('access_denied'),
                ],
                'error',
                $l->t('access_denied'),
                $l->t('permission_denied_admin_only_settings'),
            );
            $response->setStatus(Http::STATUS_FORBIDDEN);
            return $this->configureCSPWithNonce($response, 'settings');
        }

        $section = strtolower(trim($section));
        if (!$this->settingsSections->isSection($section)) {
            return new NotFoundResponse();
        }

        if (in_array($section, ['knowledge-base', 'kb-categories'], true)) {
            $this->categoryService->ensureDefaultExists();
        }

        $settingsSectionLabels = [];
        foreach (SettingsSectionCatalog::routableSections() as $sectionId) {
            $settingsSectionLabels[$sectionId] = $this->settingsSections->navLabel($l, $sectionId);
        }

        $params = array_merge(
            [
                'settingsSection' => $section,
                'settingsSectionLabels' => $settingsSectionLabels,
                'breadcrumbParent' => [
                    'label' => $l->t('settings'),
                    'url' => $this->urlGenerator->linkToRoute('ticketcheck.settings.index'),
                ],
            ],
            $this->bodyParamsForSection($section, $l),
        );

        $response = $this->renderAppPage(
            'settings',
            $params,
            'settings',
            $this->settingsSections->label($l, $section),
            $this->settingsSections->help($l, $section),
            'settings',
        );

        return $this->configureCSPWithNonce($response, 'settings');
    }

    /**
     * Load only the template data needed for the active settings sub-page.
     *
     * @return array<string, mixed>
     */
    private function bodyParamsForSection(string $section, IL10N $l): array
    {
        return match ($section) {
            'access' => $this->accessSettingsExtras(),
            'categories' => $this->ticketCategorySettingsExtras(),
            'statuses' => $this->ticketStatusSettingsExtras(),
            'resources' => $this->ticketResourceSettingsExtras(),
            'time-capture' => ['timeCaptureSettings' => $this->timeCaptureSettingsPayload()],
            'comments' => [
                'commentEditWindowMinutes' => $this->permissionService->commentEditWindowMinutes(),
            ],
            'email' => ['emailSettings' => $this->emailSettingsPayload()],
            'inbound-mail' => $this->inboundMailSettingsExtras(),
            'mail-status' => [
                // PM-08: read-only view over the inbound rows + outbox ledger;
                // the bundle is redacted in MailDiagnosticsService.
                'mailStatus' => $this->mailDiagnostics?->overview() ?? [
                    'events' => [], 'review_count' => 0, 'outbox_pending' => 0, 'outbox_failed' => 0, 'limit' => MailDiagnosticsService::DEFAULT_LIMIT,
                ],
                'mailStatusBundle' => $this->mailDiagnostics?->diagnosticBundle() ?? [],
                'mailStatusReviewUrl' => $this->urlGenerator->linkToRoute('ticketcheck.settings.inboundMailReview'),
                'mailStatusPendingUrl' => $this->urlGenerator->linkToRoute('ticketcheck.settings.section', ['section' => 'mail-status']),
            ],
            'knowledge-base' => ['knowledgeBaseSettings' => $this->knowledgeBaseSettingsPayload()],
            'kb-categories' => [
                'knowledgeBaseSettings' => $this->knowledgeBaseSettingsPayload(),
                'kbCategories' => $this->categoryService->list(),
            ],
            'escalation' => $this->escalationSettingsExtras(),
            'sla' => [
                'slaSettings' => $this->slaPolicy->settingsPayload(),
                'slaTimezones' => \DateTimeZone::listIdentifiers(),
            ],
            'license' => $this->licenseSettingsExtras(),
            'support' => [
                'supportUsLinks' => new SupportUsLinks(
                    'TicketCheck',
                    true,
                    $this->urlGenerator->linkToRoute(
                        'ticketcheck.settings.section',
                        ['section' => 'license'],
                    ) . '#ticketcheck-license',
                ),
            ],
            'about' => $this->aboutSettingsExtras($l),
            // "AI access (MCP)" — scoped agent tokens. The partial self-guards
            // on agentAccess['visible']; assets load only for this section.
            'agent' => $this->agentSettingsExtras(),
            // Synced transfer part needs the system-admin flag (Replace is
            // sysadmin-only) and the last-receipt line for the import card.
            'transfer' => [
                'isSystemAdmin' => $this->isCurrentUserSystemAdmin(),
                'transferLastReceipt' => $this->transferReceipts?->lastReceipt(),
            ],
            default => [],
        };
    }

    private function isCurrentUserSystemAdmin(): bool
    {
        $uid = (string)($this->userSession->getUser()?->getUID() ?? '');
        return $uid !== '' && $this->groupManager->isAdmin($uid);
    }

    /** @return array<string, mixed> */
    private function agentSettingsExtras(): array
    {
        if ($this->agentSettings === null) {
            return ['agentAccess' => ['visible' => false]];
        }
        \OCP\Util::addScript(\OCA\Ticketcheck\AppInfo\Application::APP_ID, 'agent-access');
        // #29: the mint/secret/revoke dialogs emit the pack's dialog /
        // choice-card / form-row classes — load the synced pack instead of
        // carrying forked mirrors of its recipes in agent-access.css.
        \OCP\Util::addStyle(\OCA\Ticketcheck\AppInfo\Application::APP_ID, 'common/transfer');
        \OCP\Util::addStyle(\OCA\Ticketcheck\AppInfo\Application::APP_ID, 'agent-access');
        $uid = (string)($this->permissionService->getCurrentUserId() ?? '');
        return ['agentAccess' => $this->agentSettings->payload($uid)];
    }

    /** @return array<string, mixed> */
    private function accessSettingsExtras(): array
    {
        $appAccess = $this->permissionService->getAppAccessSettings();
        return [
            'appAccessSettings' => $appAccess,
            'appAccessExtraGroupsPicker' => $this->formatExtraGroupsForPicker($appAccess['extra_groups']),
            'appAccessRequesterGroupsPicker' => $this->formatExtraGroupsForPicker($appAccess['requester_groups'] ?? []),
            'appAccessAllowedUsersPicker' => $this->formatUsersForPicker($appAccess['access_allowed_user_ids']),
            'appAccessAppAdminsPicker' => $this->formatUsersForPicker($appAccess['app_admin_user_ids']),
            'appAccessSearchUsersUrl' => $this->urlGenerator->linkToRoute('ticketcheck.settings.searchNextcloudUsers'),
        ];
    }

    /** @return array<string, string|list<string>> */
    private function emailSettingsPayload(): array
    {
        $payload = [
            'from_name' => $this->config->getAppValue('ticketcheck', 'email_from_name', 'Helpdesk'),
            'enabled' => $this->config->getAppValue('ticketcheck', 'email_notifications_enabled', 'yes'),
            'daily_digest_enabled' => $this->config->getAppValue('ticketcheck', 'daily_digest_enabled', 'yes'),
            'weekly_digest_enabled' => $this->config->getAppValue('ticketcheck', 'weekly_digest_enabled', 'yes'),
            'external_customer_mail_enabled' => $this->config->getAppValue('ticketcheck', 'external_customer_mail_enabled', 'yes'),
            'email_attachments_enabled' => $this->config->getAppValue('ticketcheck', 'email_attachments_enabled', 'yes'),
            'email_attachments_max_total_bytes' => $this->config->getAppValue('ticketcheck', 'email_attachments_max_total_bytes', '8388608'),
            'inbound_email_address' => $this->config->getAppValue('ticketcheck', 'inbound_email_address', ''),
            'inbound_email_enabled' => $this->config->getAppValue('ticketcheck', 'inbound_email_enabled', 'no'),
            'inbound_email_webhook_provider' => $this->config->getAppValue('ticketcheck', 'inbound_email_webhook_provider', 'generic'),
            // PM-06 admin list: hashed addresses only, never plaintext.
            'suppressed_addresses' => $this->optout?->globalOptoutHashes() ?? [],
            'external_leg_global_hourly_cap' => $this->config->getAppValue('ticketcheck', 'external_leg_global_hourly_cap', '10'),
        ];
        // FM-19 (#19): per-type globals derive from the canonical map.
        foreach (EmailPreferencesService::NEW_GLOBAL_KEYS as $globalKey) {
            $payload[$globalKey] = $this->config->getAppValue('ticketcheck', $globalKey, 'yes');
        }
        return $payload;
    }

    /** @return array<string, string> */
    private function knowledgeBaseSettingsPayload(): array
    {
        return [
            'enabled' => $this->config->getAppValue('ticketcheck', 'kb_enabled', 'yes'),
            'portal_enabled' => $this->config->getAppValue('ticketcheck', 'kb_portal_enabled', 'yes'),
            'feedback_enabled' => $this->config->getAppValue('ticketcheck', 'kb_feedback_enabled', 'yes'),
            'comments_enabled' => $this->config->getAppValue('ticketcheck', 'kb_comments_enabled', 'yes'),
        ];
    }

    /** @return array<string, mixed> */
    private function escalationSettingsExtras(): array
    {
        $escalationPriorities = Ticket::getPriorities();
        $escalationStatuses = array_unique(array_merge(
            Ticket::getStatuses(),
            ['open', 'resolved', 'closed', 'waiting_customer', 'working']
        ));
        sort($escalationStatuses);

        return [
            'escalationPriorities' => $escalationPriorities,
            'escalationStatuses' => $escalationStatuses,
            'assignableUsers' => $this->getAssignableUsers(),
        ];
    }

    /**
     * "About this project" (Prototype Fund / BMFTR funding acknowledgement).
     * The logo file ships unaltered under img/funding/ — locale selects the
     * official DE or EN variant, never a request value.
     *
     * @return array<string, mixed>
     */
    private function aboutSettingsExtras(IL10N $l): array
    {
        $aboutLinks = new AboutProjectLinks();
        $languageCode = method_exists($l, 'getLanguageCode') ? (string)$l->getLanguageCode() : 'en';
        return [
            'aboutLinks' => $aboutLinks->forLocale($languageCode),
            'aboutBmftrLogoUrl' => $aboutLinks->assetUrl(
                $this->urlGenerator,
                $aboutLinks->logoFile($languageCode),
            ),
            'aboutPfLogoUrl' => $aboutLinks->assetUrl(
                $this->urlGenerator,
                AboutProjectLinks::PF_LOGO_FILE,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function licenseSettingsExtras(): array
    {
        $licenseStatus = null;
        $licenseSeatsList = null;
        try {
            $licenseStatus = $this->licenseService->status();
            $licenseSeatsList = $this->licenseService->listSeats(50, 0);
        } catch (\Throwable) {
            $licenseStatus = null;
            $licenseSeatsList = null;
        }
        $licenseSeatsUrl = $this->urlGenerator->linkToRoute('ticketcheck.license.seats');
        $licenseApiUrl = $this->urlGenerator->linkToRoute('ticketcheck.license.show');
        return [
            'licenseStatus' => $licenseStatus,
            'licenseSeatsList' => $licenseSeatsList,
            'licenseApiUrl' => $licenseApiUrl,
            'licenseClearUrl' => $licenseApiUrl,
            'licenseSeatsUrl' => $licenseSeatsUrl,
            'licenseAssignSeatUrl' => $licenseSeatsUrl,
            'licenseRemoveSeatBase' => rtrim($licenseSeatsUrl, '/') . '/',
            'licenseSearchUsersUrl' => $this->urlGenerator->linkToRoute('ticketcheck.license.searchUsers'),
            'requesttoken' => \OCP\Util::callRegister(),
        ];
    }

    /**
     * Update the SLA targets per priority and the business-hours calendar.
     */
    #[NoAdminRequired]
    public function updateSla(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $targets = $this->request->getParam('targets', []);
        $days = $this->request->getParam('business_days', []);
        try {
            $this->slaPolicy->save(
                is_array($targets) ? $targets : [],
                $this->normalizeYesNo($this->request->getParam('business_hours_enabled', 'no')) === 'yes',
                is_array($days) ? array_values($days) : [],
                (string)$this->request->getParam('business_start', ''),
                (string)$this->request->getParam('business_end', ''),
                (string)$this->request->getParam('holidays', ''),
                (string)$this->request->getParam('timezone', ''),
            );
        } catch (SlaSettingsException $e) {
            $message = $l->t($e->getL10nKey(), [$e->getParameter()]);
            return new JSONResponse([
                'error' => $message,
                'fields' => array_fill_keys($e->getFields(), $message),
            ], 400);
        }

        return new JSONResponse([
            'success' => true,
            'saved_values' => $this->slaPolicy->settingsPayload(),
        ]);
    }

    /**
     * Update comment lifecycle settings — currently only the author
     * self-edit window (minutes; 0 = author self-edit disabled). Values are
     * clamped to a sane non-negative integer so a hand-crafted POST cannot
     * poison the window used inside the lifecycle lock.
     */
    #[NoAdminRequired]
    /** @return array<string,mixed> */
    private function timeCaptureSettingsPayload(): array
    {
        $flag = fn(string $key, string $default): bool => $this->config->getAppValue('ticketcheck', $key, $default) === '1';
        return [
            'timeCaptureEnabled' => $flag('timecapture_enabled', '1'),
            'projectCheckSyncEnabled' => $flag('timecapture_projectcheck_enabled', '0'),
            'projectRequired' => $flag('timecapture_require_project', '0'),
            'syncCounts' => $this->timeCaptureMapper?->countBySyncState() ?? ['none' => 0, 'pending' => 0, 'synced' => 0, 'failed' => 0, 'blocked' => 0],
        ];
    }

    /** Persist TimeCapture feature and accounting-sync controls. */
    #[NoAdminRequired]
    public function updateTimeCapture(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        foreach (['timecapture_enabled', 'timecapture_projectcheck_enabled', 'timecapture_require_project'] as $key) {
            $raw = $this->request->getParam($key, '0');
            if (!in_array($raw, ['0', '1', 0, 1, 'false', 'true'], true)) {
                return new JSONResponse([
                    'error' => $l->t('timecapture_admin_invalid_flag'),
                    'fields' => [$key => $l->t('timecapture_admin_invalid_flag')],
                ], 400);
            }
        }
        $enabled = in_array($this->request->getParam('timecapture_enabled', '0'), ['1', 1, 'true'], true) ? '1' : '0';
        $sync = in_array($this->request->getParam('timecapture_projectcheck_enabled', '0'), ['1', 1, 'true'], true) ? '1' : '0';
        $require = in_array($this->request->getParam('timecapture_require_project', '0'), ['1', 1, 'true'], true) ? '1' : '0';
        if ($enabled === '0') {
            $sync = '0';
            $require = '0';
        }
        if ($sync === '0') {
            $require = '0';
        }
        $this->config->setAppValue('ticketcheck', 'timecapture_enabled', $enabled);
        $this->config->setAppValue('ticketcheck', 'timecapture_projectcheck_enabled', $sync);
        $this->config->setAppValue('ticketcheck', 'timecapture_require_project', $require);
        return new JSONResponse([
            'success' => true,
            'saved_values' => [
                'timecapture_enabled' => $enabled,
                'timecapture_projectcheck_enabled' => $sync,
                'timecapture_require_project' => $require,
            ],
        ]);
    }

    public function updateComments(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $raw = $this->request->getParam('edit_window_minutes', '');
        $minutes = filter_var($raw, FILTER_VALIDATE_INT);
        if ($minutes === false || $minutes < 0 || $minutes > 100000) {
            return new JSONResponse([
                'error' => $l->t('settings_comments_window_invalid'),
                'fields' => ['edit_window_minutes' => $l->t('settings_comments_window_invalid')],
            ], 400);
        }

        $this->config->setAppValue('ticketcheck', 'comment_edit_window_minutes', (string)$minutes);

        return new JSONResponse([
            'success' => true,
            'saved_values' => ['edit_window_minutes' => $minutes],
        ]);
    }

    /**
     * Update knowledge base feature flags.
     */
    #[NoAdminRequired]
    public function updateKnowledgeBase(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $enabled = $this->normalizeYesNo($this->request->getParam('enabled', 'yes'));
        $portalEnabled = $this->normalizeYesNo($this->request->getParam('portal_enabled', 'yes'));
        $feedbackEnabled = $this->normalizeYesNo($this->request->getParam('feedback_enabled', 'yes'));
        $commentsEnabled = $this->normalizeYesNo($this->request->getParam('comments_enabled', 'yes'));

        // If KB is globally disabled, dependent features are forced off.
        if ($enabled !== 'yes') {
            $portalEnabled = 'no';
            $feedbackEnabled = 'no';
            $commentsEnabled = 'no';
        }

        $this->config->setAppValue('ticketcheck', 'kb_enabled', $enabled);
        $this->config->setAppValue('ticketcheck', 'kb_portal_enabled', $portalEnabled);
        $this->config->setAppValue('ticketcheck', 'kb_feedback_enabled', $feedbackEnabled);
        $this->config->setAppValue('ticketcheck', 'kb_comments_enabled', $commentsEnabled);

        return new JSONResponse([
            'success' => true,
            'saved_values' => [
                'enabled' => $enabled,
                'portal_enabled' => $portalEnabled,
                'feedback_enabled' => $feedbackEnabled,
                'comments_enabled' => $commentsEnabled,
            ],
        ]);
    }

    /**
     * Update app-wide access controls.
     */
    #[NoAdminRequired]
    public function updateAppAccess(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $allowAdmins = $this->normalizeYesNo($this->request->getParam('allow_helpdesk_admins', 'yes'));
        $allowAgents = $this->normalizeYesNo($this->request->getParam('allow_helpdesk_agents', 'yes'));
        $allowCustomers = $this->normalizeYesNo($this->request->getParam('allow_helpdesk_customers', 'yes'));
        $allowRequesters = $this->normalizeYesNo($this->request->getParam('allow_helpdesk_requesters', 'yes'));
        $extraGroups = $this->normalizeGroupList((string)$this->request->getParam('extra_groups', ''));
        $requesterGroups = $this->parseGroupList((string)$this->request->getParam('requester_groups', ''));
        $requesterAllUsers = $this->normalizeYesNo($this->request->getParam('requester_all_users', 'no'));
        $requesterProjectAccess = $this->normalizeYesNo($this->request->getParam('requester_project_access', 'no'));
        $requesterRequireProject = $this->normalizeYesNo($this->request->getParam('requester_require_project', 'no'));
        $restriction = $this->normalizeYesNo($this->request->getParam('access_restriction_enabled', 'no'));
        $allowedUsers = $this->normalizeUidListParam($this->request->getParam('access_allowed_user_ids', ''));
        $appAdmins = $this->normalizeUidListParam($this->request->getParam('app_admin_user_ids', ''));
        $acknowledgeRisk = $this->normalizeYesNo($this->request->getParam('acknowledge_non_admin_lockout_risk', 'no')) === 'yes';

        // Requester group list is bounded (spec §7/E-14): evaluation stays
        // O(cap) and the picker cannot smuggle an unbounded list.
        if (count($requesterGroups) > PermissionService::REQUESTER_GROUPS_LIMIT) {
            return new JSONResponse([
                'error' => $l->t('app_access_requester_groups_limit', [(string)PermissionService::REQUESTER_GROUPS_LIMIT]),
            ], 422);
        }

        // Fail-safe: ensure at least one explicit role/group remains enabled.
        if ($allowAdmins !== 'yes' && $allowAgents !== 'yes' && $allowCustomers !== 'yes'
            && $allowRequesters !== 'yes' && $extraGroups === '' && $requesterGroups === []) {
            return new JSONResponse(['error' => $l->t('app_access_requires_one_enabled_scope')], 422);
        }

        if ($restriction === 'yes' && $allowedUsers === [] && $extraGroups === '' && $allowCustomers !== 'yes'
            && $allowRequesters !== 'yes') {
            return new JSONResponse(['error' => $l->t('app_access_restricted_needs_allowlist')], 422);
        }

        $unknownGroups = [];
        foreach (array_merge($this->parseGroupList($extraGroups), $requesterGroups) as $groupId) {
            if ($this->groupManager->get($groupId) === null) {
                $unknownGroups[] = $groupId;
            }
        }
        if (!empty($unknownGroups)) {
            return new JSONResponse([
                'error' => $l->t('app_access_unknown_groups', [implode(', ', $unknownGroups)]),
            ], 422);
        }

        $unknownUsers = [];
        foreach (array_merge($allowedUsers, $appAdmins) as $uid) {
            if (!$this->userManager->userExists($uid)) {
                $unknownUsers[] = $uid;
            }
        }
        if (!empty($unknownUsers)) {
            return new JSONResponse([
                'error' => $l->t('app_access_unknown_users', [implode(', ', array_values(array_unique($unknownUsers)))]),
            ], 422);
        }

        // Self-lockout guard for dedicated app admins (non–NC-admins).
        $actor = $this->userSession->getUser();
        $actorUid = $actor !== null ? $actor->getUID() : '';
        if ($actorUid !== ''
            && !$this->groupManager->isAdmin($actorUid)
            && !$this->groupManager->isInGroup($actorUid, PermissionService::GROUP_HELPDESK_ADMINS)
            && $this->permissionService->isAppAdmin($actorUid)
            && !in_array($actorUid, $appAdmins, true)) {
            return new JSONResponse(['error' => $l->t('app_access_admin_self_lockout')], 422);
        }

        $proposedSettings = [
            'allow_helpdesk_admins' => $allowAdmins === 'yes',
            'allow_helpdesk_agents' => $allowAgents === 'yes',
            'allow_helpdesk_customers' => $allowCustomers === 'yes',
            'allow_helpdesk_requesters' => $allowRequesters === 'yes',
            'requester_groups' => $requesterGroups,
            'requester_all_users' => $requesterAllUsers === 'yes',
            'requester_project_access' => $requesterProjectAccess === 'yes',
            'requester_require_project' => $requesterRequireProject === 'yes',
            'extra_groups' => $this->parseGroupList($extraGroups),
            'access_restriction_enabled' => $restriction === 'yes',
            'access_allowed_user_ids' => $allowedUsers,
            'app_admin_user_ids' => $appAdmins,
        ];

        $impact = $this->calculatePolicyImpact($proposedSettings);
        if (($impact['affected_non_admin_count'] ?? 0) > 0 && !$acknowledgeRisk) {
            return new JSONResponse([
                'error' => $l->t('app_access_blocks_currently_allowed_non_admins'),
                'impact' => $impact,
            ], 409);
        }

        $this->config->setAppValue('ticketcheck', 'app_access_helpdesk_admins', $allowAdmins);
        $this->config->setAppValue('ticketcheck', 'app_access_helpdesk_agents', $allowAgents);
        $this->config->setAppValue('ticketcheck', 'app_access_helpdesk_customers', $allowCustomers);
        $this->config->setAppValue('ticketcheck', 'app_access_helpdesk_requesters', $allowRequesters);
        $this->config->setAppValue('ticketcheck', 'app_access_requester_groups', json_encode(array_values($requesterGroups), JSON_THROW_ON_ERROR));
        $this->config->setAppValue('ticketcheck', 'app_access_requester_all_users', $requesterAllUsers);
        $this->config->setAppValue('ticketcheck', 'app_access_requester_project_access', $requesterProjectAccess);
        $this->config->setAppValue('ticketcheck', 'app_access_requester_require_project', $requesterRequireProject);
        $this->config->setAppValue('ticketcheck', 'app_access_extra_groups', $extraGroups);
        $this->config->setAppValue('ticketcheck', 'access_restriction_enabled', $restriction === 'yes' ? '1' : '0');
        $this->config->setAppValue('ticketcheck', 'access_allowed_user_ids', json_encode(array_values($allowedUsers), JSON_THROW_ON_ERROR));
        $this->config->setAppValue('ticketcheck', 'app_admin_user_ids', json_encode(array_values($appAdmins), JSON_THROW_ON_ERROR));

        return new JSONResponse([
            'success' => true,
            'saved_values' => [
                'allow_helpdesk_admins' => $allowAdmins,
                'allow_helpdesk_agents' => $allowAgents,
                'allow_helpdesk_customers' => $allowCustomers,
                'allow_helpdesk_requesters' => $allowRequesters,
                'requester_groups' => $requesterGroups,
                'requester_all_users' => $requesterAllUsers,
                'requester_project_access' => $requesterProjectAccess,
                'requester_require_project' => $requesterRequireProject,
                'extra_groups' => $extraGroups,
                'access_restriction_enabled' => $restriction,
                'access_allowed_user_ids' => $allowedUsers,
                'app_admin_user_ids' => $appAdmins,
            ],
            'impact' => $impact,
        ]);
    }

    /**
     * Search Nextcloud groups for the app-access picker (admin settings).
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function searchNextcloudGroups(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $query = trim((string)$this->request->getParam('q', ''));
        $limit = 25;
        $groups = $query === ''
            ? []
            : $this->groupManager->search($query, $limit, 0);

        $items = [];
        foreach ($groups as $group) {
            $gid = $group->getGID();
            $items[] = [
                'id' => $gid,
                'displayName' => $group->getDisplayName() !== '' ? $group->getDisplayName() : $gid,
            ];
        }

        return new JSONResponse([
            'success' => true,
            'groups' => $items,
        ]);
    }

    /**
     * Full directory user search for access allow-list / app-admin pickers.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function searchNextcloudUsers(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $query = trim((string)$this->request->getParam('q', ''));
        if (mb_strlen($query) < 2) {
            return new JSONResponse(['success' => true, 'users' => []]);
        }
        $limit = 25;
        $byId = (array)$this->userManager->search($query, $limit * 2, 0);
        $byName = (array)$this->userManager->searchDisplayName($query, $limit * 2, 0);
        $merged = [];
        foreach ([$byId, $byName] as $batch) {
            foreach ($batch as $user) {
                if (!$user->isEnabled()) {
                    continue;
                }
                $uid = $user->getUID();
                if ($uid === '' || isset($merged[$uid])) {
                    continue;
                }
                $merged[$uid] = [
                    'id' => $uid,
                    'displayName' => $user->getDisplayName() !== '' ? $user->getDisplayName() : $uid,
                ];
            }
        }
        $items = array_values($merged);
        usort($items, static fn (array $a, array $b): int => strcasecmp($a['displayName'], $b['displayName']));
        return new JSONResponse([
            'success' => true,
            'users' => array_slice($items, 0, $limit),
        ]);
    }

    /**
     * Preview effective app access for current policy.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function getAppAccessPreview(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $impact = $this->calculatePolicyImpact($this->permissionService->getAppAccessSettings());

        return new JSONResponse([
            'success' => true,
            'summary' => $impact['summary'],
            'allowed_users' => $impact['allowed_users'],
            'blocked_users' => $impact['blocked_users'],
            'truncated' => $impact['truncated'],
            'preview_limits' => $impact['preview_limits'],
            'strings' => $this->buildAppAccessPreviewStrings($l, $impact),
            'impact' => $impact,
        ]);
    }

    /**
     * Localized strings for the settings UI (avoids relying on async JS l10n for security-sensitive preview).
     *
     * @param array $impact Output shape of calculatePolicyImpact()
     * @return array<string, string>
     */
    private function buildAppAccessPreviewStrings(IL10N $l, array $impact): array
    {
        $summary = $impact['summary'];
        $limits = $impact['preview_limits'];
        $trunc = $impact['truncated'];
        $strings = [
            'summary_line' => strtr($l->t('app_access_preview_summary'), [
                '{total}' => (string) $summary['total_users'],
                '{allowed}' => (string) $summary['allowed_users'],
                '{blocked}' => (string) $summary['blocked_users'],
            ]),
            'none' => $l->t('none'),
            'list_truncated' => $l->t('list_truncated'),
            'live_announce' => strtr($l->t('app_access_preview_live_announce'), [
                '{total}' => (string) $summary['total_users'],
                '{allowed}' => (string) $summary['allowed_users'],
                '{blocked}' => (string) $summary['blocked_users'],
            ]),
        ];
        if ($limits['user_sample_reached_cap']) {
            $strings['user_sample_warning'] = strtr($l->t('app_access_preview_user_sample_capped'), [
                '{limit}' => (string) $limits['user_search_limit'],
            ]);
        } else {
            $strings['user_sample_warning'] = '';
        }
        if (($trunc['allowed'] ?? false) || ($trunc['blocked'] ?? false)) {
            $strings['names_list_cap_notice'] = strtr($l->t('app_access_preview_names_limited_notice'), [
                '{limit}' => (string) $limits['display_list_limit'],
            ]);
        } else {
            $strings['names_list_cap_notice'] = '';
        }
        return $strings;
    }

    /**
     * Update email settings
     */
    #[NoAdminRequired]
    public function updateEmail(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $fromName = $this->emailHeaderSanitizer->sanitizeWithDefault(
            $this->request->getParam('from_name'),
            'Helpdesk'
        );
        // Normalize to 'yes'|'no' for persistence
        $enabled = $this->normalizeYesNo($this->request->getParam('enabled', 'yes'));
        $dailyDigestEnabled = $this->normalizeYesNo($this->request->getParam('daily_digest_enabled', 'yes'));
        $weeklyDigestEnabled = $this->normalizeYesNo($this->request->getParam('weekly_digest_enabled', 'yes'));
        $externalCustomerMailEnabled = $this->normalizeYesNo($this->request->getParam('external_customer_mail_enabled', 'yes'));
        $inboundEmailEnabled = $this->normalizeYesNo($this->request->getParam('inbound_email_enabled', 'no'));

        $inboundAddressRaw = $this->request->getParam('inbound_email_address');
        $inboundAddress = is_string($inboundAddressRaw) ? trim($inboundAddressRaw) : '';
        if ($inboundAddress !== '' && !filter_var($inboundAddress, FILTER_VALIDATE_EMAIL)) {
            return new JSONResponse(['error' => $l->t('invalid_email_address')], 422);
        }
        if ($inboundEmailEnabled === 'yes' && $inboundAddress === '') {
            return new JSONResponse(['error' => $l->t('inbound_email_address_required_when_enabled')], 422);
        }

        // FM-07: attachment egress controls. The size must be a plain
        // non-negative integer within 0..25 MiB — reject before ANY write.
        $attachmentsMaxRaw = $this->request->getParam('email_attachments_max_total_bytes', null);
        if ($attachmentsMaxRaw !== null) {
            $attachmentsMaxStr = trim((string)$attachmentsMaxRaw);
            if (preg_match('/^\d+$/', $attachmentsMaxStr) !== 1 || (int)$attachmentsMaxStr > 26214400) {
                return new JSONResponse([
                    'error' => $l->t('email_attachments_invalid_size'),
                    'error_code' => 'email_attachments_invalid_size',
                ], 422);
            }
        }

        // PM-06: address-level cap (0 disables). Validated before ANY write.
        $addressCapRaw = $this->request->getParam('external_leg_global_hourly_cap', null);
        $addressCapStr = null;
        if ($addressCapRaw !== null) {
            $addressCapStr = trim((string)$addressCapRaw);
            if (preg_match('/^\d+$/', $addressCapStr) !== 1 || (int)$addressCapStr > 1000) {
                return new JSONResponse(['error' => $l->t('external_leg_global_hourly_cap_invalid')], 422);
            }
        }

        // Dependent settings are forced off when global notifications are disabled.
        // external_customer_mail_enabled persists its own value — it gates only
        // the raw-address leg; the global toggle already silences all mail.
        if ($enabled !== 'yes') {
            $dailyDigestEnabled = 'no';
            $weeklyDigestEnabled = 'no';
            $inboundEmailEnabled = 'no';
        }

        // FM-19 persist rule (normative, AC-19.4/19.5): persist a per-type
        // global only when present in the payload AND the master is on;
        // otherwise preserve the saved value (read-before-write). The new
        // keys are never force-'no' — the master silences everything anyway.
        $perTypeValues = [];
        foreach (EmailPreferencesService::NEW_GLOBAL_KEYS as $globalKey) {
            $submitted = $this->request->getParam($globalKey, null);
            if ($submitted !== null && $enabled === 'yes') {
                $perTypeValues[$globalKey] = $this->normalizeYesNo($submitted);
            } else {
                $savedRaw = $this->config->getAppValue('ticketcheck', $globalKey, 'yes');
                $perTypeValues[$globalKey] = ($savedRaw === null || $savedRaw === '')
                    ? 'yes' : $this->normalizeYesNo($savedRaw);
            }
        }

        $this->config->setAppValue('ticketcheck', 'email_from_name', $fromName);
        $this->config->setAppValue('ticketcheck', 'email_notifications_enabled', $enabled);
        $this->config->setAppValue('ticketcheck', 'daily_digest_enabled', $dailyDigestEnabled);
        $this->config->setAppValue('ticketcheck', 'weekly_digest_enabled', $weeklyDigestEnabled);
        $this->config->setAppValue('ticketcheck', 'external_customer_mail_enabled', $externalCustomerMailEnabled);
        // FM-19 absent-preserve applies here too: the UI disables + omits
        // both attachment controls while the master toggle is off, so a
        // submitted value is honored only when present AND master is on.
        $attachmentsEnabledRaw = $this->request->getParam('email_attachments_enabled', null);
        if ($attachmentsEnabledRaw !== null && $enabled === 'yes') {
            $emailAttachmentsEnabled = $this->normalizeYesNo($attachmentsEnabledRaw);
        } else {
            $savedAttEnabled = $this->config->getAppValue('ticketcheck', 'email_attachments_enabled', 'yes');
            $emailAttachmentsEnabled = ($savedAttEnabled === null || $savedAttEnabled === '')
                ? 'yes' : $this->normalizeYesNo($savedAttEnabled);
        }
        if ($attachmentsMaxRaw !== null && $enabled === 'yes') {
            $emailAttachmentsMaxBytes = trim((string)$attachmentsMaxRaw);
        } else {
            $savedAttMax = $this->config->getAppValue('ticketcheck', 'email_attachments_max_total_bytes', '8388608');
            $emailAttachmentsMaxBytes = ($savedAttMax === null || $savedAttMax === '') ? '8388608' : $savedAttMax;
        }
        $this->config->setAppValue('ticketcheck', 'email_attachments_enabled', $emailAttachmentsEnabled);
        $this->config->setAppValue('ticketcheck', 'email_attachments_max_total_bytes', $emailAttachmentsMaxBytes);
        if ($addressCapStr !== null) {
            $this->config->setAppValue('ticketcheck', 'external_leg_global_hourly_cap', $addressCapStr);
        }
        // PM-06: clearing a suppression is part of the same settings save.
        $clearSuppressed = $this->request->getParam('clear_suppressed', []);
        if (is_array($clearSuppressed) && $this->optout !== null) {
            foreach ($clearSuppressed as $suppressedHash) {
                if (is_string($suppressedHash)) {
                    $this->optout->clearGlobalOptout($suppressedHash);
                }
            }
        }
        $this->config->setAppValue('ticketcheck', 'inbound_email_address', $inboundAddress);
        $this->config->setAppValue('ticketcheck', 'inbound_email_enabled', $inboundEmailEnabled);
        foreach ($perTypeValues as $globalKey => $globalValue) {
            $this->config->setAppValue('ticketcheck', $globalKey, $globalValue);
        }

        // Verify the values were saved
        $savedFromName = $this->config->getAppValue('ticketcheck', 'email_from_name');
        $savedEnabled = $this->config->getAppValue('ticketcheck', 'email_notifications_enabled');
        $savedDailyDigest = $this->config->getAppValue('ticketcheck', 'daily_digest_enabled');
        $savedWeeklyDigest = $this->config->getAppValue('ticketcheck', 'weekly_digest_enabled');
        $savedExternalCustomerMail = $this->config->getAppValue('ticketcheck', 'external_customer_mail_enabled');
        $savedAttachmentsEnabled = $this->config->getAppValue('ticketcheck', 'email_attachments_enabled');
        $savedAttachmentsMaxBytes = $this->config->getAppValue('ticketcheck', 'email_attachments_max_total_bytes');
        $savedInboundAddress = $this->config->getAppValue('ticketcheck', 'inbound_email_address');
        $savedInboundEnabled = $this->config->getAppValue('ticketcheck', 'inbound_email_enabled');
        $savedPerType = [];
        foreach ($perTypeValues as $globalKey => $globalValue) {
            $savedRaw = $this->config->getAppValue('ticketcheck', $globalKey);
            $savedPerType[$globalKey] = ($savedRaw === null || $savedRaw === '') ? $globalValue : $savedRaw;
        }

        return new JSONResponse([
            'success' => true,
            'saved_values' => [
                'from_name' => $savedFromName,
                'enabled' => $savedEnabled,
                'daily_digest_enabled' => $savedDailyDigest,
                'weekly_digest_enabled' => $savedWeeklyDigest,
                'external_customer_mail_enabled' => $savedExternalCustomerMail,
                'email_attachments_enabled' => $savedAttachmentsEnabled,
                'email_attachments_max_total_bytes' => $savedAttachmentsMaxBytes,
                'inbound_email_address' => $savedInboundAddress,
                'inbound_email_enabled' => $savedInboundEnabled,
                'suppressed_addresses' => $this->optout?->globalOptoutHashes() ?? [],
                'external_leg_global_hourly_cap' => $this->config->getAppValue('ticketcheck', 'external_leg_global_hourly_cap', '10'),
            ] + $savedPerType
        ]);
    }


    /**
     * Test email configuration
     */
    #[NoAdminRequired]
    public function testEmail(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        $email = $this->request->getParam('email');
        $name = $this->emailHeaderSanitizer->sanitizeWithDefault(
            $this->request->getParam('name'),
            'Test User'
        );

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return new JSONResponse(['error' => $l->t('invalid_email_address')], 400);
        }

        try {
            $success = $this->emailService->sendTestEmail($email, $name);

            if ($success) {
                return new JSONResponse([
                    'success' => true,
                    'message' => $l->t('test_email_sent_successfully_to', [$email])
                ]);
            } else {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('failed_to_send_test_email_check_configuration')
                ], 500);
            }
        } catch (\Exception $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('error_sending_test_email')
            ], 500);
        }
    }

    /**
     * List KB categories
     */
    #[NoAdminRequired]
    public function listKBCategories(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->isKnowledgeBaseEnabled()) {
            return new JSONResponse(['error' => $l->t('knowledge_base_disabled_message')], 403);
        }
        return new JSONResponse(array_map(static function ($c) {
            return [
                'id' => $c->getId(),
                'name' => $c->getName(),
                'position' => $c->getPosition(),
            ];
        }, $this->categoryService->list()));
    }

    /**
     * Create KB category
     */
    #[NoAdminRequired]
    public function createKBCategory(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->isKnowledgeBaseEnabled()) {
            return new JSONResponse(['error' => $l->t('knowledge_base_disabled_message')], 403);
        }
        $name = trim((string)$this->request->getParam('name', ''));
        if ($name === '') {
            return new JSONResponse(['error' => $l->t('name_required')], 422);
        }
        try {
            $created = $this->categoryService->create($name);
            return new JSONResponse([
                'success' => true,
                'category' => ['id' => $created->getId(), 'name' => $created->getName(), 'position' => $created->getPosition()]
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    /**
     * Update KB category (name or position)
     */
    #[NoAdminRequired]
    public function updateKBCategory(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->isKnowledgeBaseEnabled()) {
            return new JSONResponse(['error' => $l->t('knowledge_base_disabled_message')], 403);
        }
        try {
            $name = $this->request->getParam('name');
            $position = $this->request->getParam('position');
            if ($name !== null && trim((string)$name) === '') {
                return new JSONResponse(['error' => $l->t('name_required')], 422);
            }
            $updated = $this->categoryService->update($id, $name !== null ? trim((string)$name) : null, $position !== null ? (int)$position : null);
            return new JSONResponse([
                'success' => true,
                'category' => ['id' => $updated->getId(), 'name' => $updated->getName(), 'position' => $updated->getPosition()]
            ]);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $l->t('category_not_found')], 404);
        }
    }

    /**
     * Ticket categories settings payload — list incl. per-locale labels,
     * available locales, and the configured default key.
     *
     * @return array<string, mixed>
     */
    private function ticketCategorySettingsExtras(): array
    {
        $categories = [];
        $defaultKey = \OCA\Ticketcheck\Service\TicketCategoryService::DEFAULT_KEY;
        if ($this->ticketCategories !== null) {
            $defaultKey = $this->ticketCategories->defaultKey();
            // One grouped COUNT for the whole list — not N queries.
            $categories = $this->ticketCategories->listArrays();
        }
        return [
            'ticketCategories' => $categories,
            'ticketCategoryLocales' => $this->ticketCategories !== null
                ? $this->ticketCategories->availableLocales()
                : ['en'],
            'ticketCategoryDefaultKey' => $defaultKey,
        ];
    }

    private function ticketStatusSettingsExtras(): array
    {
        $statuses = [];
        if ($this->ticketStatuses !== null) {
            try {
                $statuses = $this->ticketStatuses->listDtos($this->currentLocale());
            } catch (\Throwable) {
                $statuses = [];
            }
        }
        return [
            'ticketStatuses' => $statuses,
        ];
    }

    private function ticketCategoryActorUid(): string
    {
        return (string)($this->userSession->getUser()?->getUID() ?? '');
    }

    /**
     * Uniform "not found" payload for category routes — unknown and
     * inaccessible keys collapse into one response (no existence oracle).
     */
    private function ticketCategoryNotFound(IL10N $l): JSONResponse
    {
        return new JSONResponse(['success' => false, 'error' => $l->t('category_not_found')], 404);
    }

    /**
     * Category mutations hold a fail-fast global lock — a contender gets a
     * retryable 409, not an opaque 400/404 that masks a transient conflict.
     */
    private function ticketCategoryBusy(IL10N $l): JSONResponse
    {
        return new JSONResponse(['success' => false, 'error' => $l->t('category_busy')], 409);
    }

    /**
     * List ticket categories (key, labels, effective label, flags).
     */
    #[NoAdminRequired]
    public function listTicketCategories(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        return new JSONResponse($this->ticketCategories->listArrays());
    }

    /**
     * Create ticket category — labels: {locale: label}; key auto-generated.
     */
    #[NoAdminRequired]
    public function createTicketCategory(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $labels = $this->request->getParam('labels', []);
        if (!is_array($labels)) {
            $labels = [];
        }
        try {
            $created = $this->ticketCategories->create($labels, $this->ticketCategoryActorUid());
            return new JSONResponse([
                'success' => true,
                'category' => $this->ticketCategories->toArray($created),
            ]);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('category_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketCategoryBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    /**
     * Update ticket category (labels, position, enabled).
     */
    #[NoAdminRequired]
    public function updateTicketCategory(string $key): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $labels = $this->request->getParam('labels');
        $position = $this->request->getParam('position');
        $enabled = $this->request->getParam('enabled');
        try {
            $updated = $this->ticketCategories->update(
                $key,
                is_array($labels) ? $labels : null,
                $position !== null ? (int)$position : null,
                // checkbox-style params arrive as "1"/"0" strings — parse
                // explicitly, never truthiness (api-security §4).
                $enabled !== null ? in_array(strtolower((string)$enabled), ['1', 'true', 'yes'], true) : null,
                $this->ticketCategoryActorUid(),
            );
            return new JSONResponse([
                'success' => true,
                'category' => $this->ticketCategories->toArray($updated),
            ]);
        } catch (DoesNotExistException) {
            return $this->ticketCategoryNotFound($l);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('category_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketCategoryBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Delete ticket category — custom keys only; reassign_to mandatory while
     * tickets or inbound routing rules still reference the key.
     */
    #[NoAdminRequired]
    public function deleteTicketCategory(string $key): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $reassignTo = $this->request->getParam('reassign_to');
        try {
            $result = $this->ticketCategories->delete(
                $key,
                is_string($reassignTo) && trim($reassignTo) !== '' ? trim($reassignTo) : null,
                $this->ticketCategoryActorUid(),
            );
            return new JSONResponse(['success' => true] + $result);
        } catch (\OCA\Ticketcheck\Exception\CategoryReassignRequiredException $e) {
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('category_reassign_required'),
                'reassignRequired' => true,
                'ticketCount' => $e->getTicketCount(),
                'routingCount' => $e->getRoutingCount(),
            ], 422);
        } catch (DoesNotExistException) {
            return $this->ticketCategoryNotFound($l);
        } catch (ValidationException $e) {
            $errors = $e->getErrors();
            $status = in_array('builtin_cannot_be_deleted', $errors, true) ? 400 : 422;
            return new JSONResponse(['error' => $l->t('category_validation_failed'), 'fields' => $errors], $status);
        } catch (LockedException) {
            return $this->ticketCategoryBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Export the full category snapshot (JSON for transfer between instances).
     */
    #[NoAdminRequired]
    public function exportTicketCategories(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        return new JSONResponse($this->ticketCategories->exportCategories());
    }

    /**
     * Import a category snapshot (upsert-only — never deletes categories).
     */
    #[NoAdminRequired]
    public function importTicketCategories(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $payload = $this->request->getParam('payload');
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($payload)) {
            return new JSONResponse(['error' => $l->t('category_import_invalid')], 422);
        }
        try {
            $result = $this->ticketCategories->importCategories($payload, $this->ticketCategoryActorUid());
            return new JSONResponse(['success' => true] + $result);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('category_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketCategoryBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    /**
     * Persist the full category order (single atomic call — the client sends
     * the complete ordered key list, not per-row position writes).
     */
    #[NoAdminRequired]
    public function reorderTicketCategories(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $keys = $this->request->getParam('keys', []);
        if (!is_array($keys)) {
            return new JSONResponse(['error' => $l->t('category_validation_failed'), 'fields' => ['order' => 'invalid_category_order']], 422);
        }
        $keys = array_values(array_map(
            fn (mixed $k): string => is_scalar($k) ? (string)$k : '',
            $keys,
        ));
        try {
            $this->ticketCategories->reorder($keys, $this->ticketCategoryActorUid());
            return new JSONResponse(['success' => true]);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('category_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketCategoryBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    #[NoAdminRequired]
    public function listTicketStatuses(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketStatuses === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        return new JSONResponse($this->ticketStatuses->listDtos($this->currentLocale()));
    }

    #[NoAdminRequired]
    public function createTicketStatus(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketStatuses === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $labels = $this->request->getParam('labels', []);
        $stateClass = $this->request->getParam('stateClass', $this->request->getParam('state_class', ''));
        if (!is_array($labels)) {
            $labels = [];
        }
        try {
            $status = $this->ticketStatuses->createStatus(['labels' => $labels, 'stateClass' => (string)$stateClass], $this->currentLocale());
            $this->auditBestEffort('status_create', (string)$status['key'], ['stateClass' => $status['stateClass']]);
            return new JSONResponse(['success' => true, 'status' => $status], 201);
        } catch (\InvalidArgumentException $e) {
            return $this->statusValidationError($l, $e);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    #[NoAdminRequired]
    public function updateTicketStatus(string $key): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketStatuses === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $input = [];
        $labels = $this->request->getParam('labels');
        if (is_array($labels)) { $input['labels'] = $labels; }
        $position = $this->request->getParam('position');
        if ($position !== null && $position !== '') { $input['position'] = (int)$position; }
        $enabled = $this->request->getParam('enabled');
        if ($enabled !== null) { $input['enabled'] = $enabled; }
        $stateClass = $this->request->getParam('stateClass', $this->request->getParam('state_class'));
        if ($stateClass !== null && $stateClass !== '') { $input['stateClass'] = (string)$stateClass; }
        try {
            $status = $this->ticketStatuses->updateStatus($key, $input, $this->currentLocale());
            $this->auditBestEffort('status_update', (string)$status['key'], ['enabled' => $status['enabled'], 'position' => $status['position']]);
            return new JSONResponse(['success' => true, 'status' => $status]);
        } catch (DoesNotExistException) {
            return new JSONResponse(['success' => false, 'error' => $l->t('status_not_found')], 404);
        } catch (\InvalidArgumentException $e) {
            return $this->statusValidationError($l, $e);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    #[NoAdminRequired]
    public function deleteTicketStatus(string $key): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketStatuses === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $reassignTo = $this->request->getParam('reassign_to');
        try {
            $result = $this->ticketStatuses->deleteStatus($key, is_string($reassignTo) ? $reassignTo : null);
            $this->auditBestEffort('status_delete', $key, $result);
            return new JSONResponse(['success' => true] + $result);
        } catch (DoesNotExistException) {
            return new JSONResponse(['success' => false, 'error' => $l->t('status_not_found')], 404);
        } catch (\InvalidArgumentException $e) {
            if ($e->getMessage() === 'status_reassign_required') {
                $counts = $this->ticketStatuses->listDtos($this->currentLocale());
                $ticketCount = 0;
                foreach ($counts as $row) { if (($row['key'] ?? '') === $key) { $ticketCount = (int)($row['ticketCount'] ?? 0); break; } }
                return new JSONResponse(['success' => false, 'error' => $l->t('status_reassign_required'), 'reassignRequired' => true, 'ticketCount' => $ticketCount], 422);
            }
            return $this->statusValidationError($l, $e);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    #[NoAdminRequired]
    public function reorderTicketStatuses(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketStatuses === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $keys = $this->request->getParam('keys', []);
        if (!is_array($keys)) {
            return new JSONResponse(['error' => $l->t('status_validation_failed'), 'fields' => ['order' => 'invalid_status_order']], 422);
        }
        $keys = array_values(array_map(fn(mixed $k): string => is_scalar($k) ? (string)$k : '', $keys));
        try {
            $this->ticketStatuses->reorder($keys);
            $this->auditBestEffort('status_reorder', '', ['count' => count($keys)]);
            return new JSONResponse(['success' => true]);
        } catch (\InvalidArgumentException $e) {
            return $this->statusValidationError($l, $e);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    #[NoAdminRequired]
    public function exportTicketStatuses(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketStatuses === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        return new JSONResponse($this->ticketStatuses->exportSnapshot($this->currentLocale()));
    }

    #[NoAdminRequired]
    public function importTicketStatuses(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketStatuses === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $payload = $this->request->getParam('payload');
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($payload)) {
            return new JSONResponse(['error' => $l->t('status_import_invalid')], 422);
        }
        try {
            $result = $this->ticketStatuses->importSnapshot($payload, $this->currentLocale());
            $this->auditBestEffort('status_import', '', $result);
            return new JSONResponse(['success' => true] + $result);
        } catch (\InvalidArgumentException $e) {
            return $this->statusValidationError($l, $e);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    private function statusValidationError($l, \InvalidArgumentException $e): JSONResponse
    {
        $code = $e->getMessage();
        $fieldMap = [
            'status_label_required' => ['labels' => 'required'],
            'status_label_too_long' => ['labels' => 'too_long'],
            'invalid_state_class' => ['stateClass' => 'invalid_state_class'],
            'state_class_immutable' => ['stateClass' => 'state_class_immutable'],
            'builtin_status_cannot_be_disabled' => ['enabled' => 'builtin_status_cannot_be_disabled'],
            'builtin_status_cannot_be_deleted' => ['status' => 'builtin_status_cannot_be_deleted'],
            'invalid_reassign_target' => ['reassign_to' => 'invalid_reassign_target'],
            'invalid_status_order' => ['order' => 'invalid_status_order'],
            'status_limit_reached' => ['status' => 'status_limit_reached'],
            'invalid_import_payload' => ['payload' => 'invalid_import_payload'],
            'invalid_status_key' => ['key' => 'invalid_status_key'],
            'reserved_status_key' => ['key' => 'reserved_status_key'],
        ];
        $fields = $fieldMap[$code] ?? ['status' => $code];
        $status = in_array($code, ['builtin_status_cannot_be_deleted'], true) ? 400 : 422;
        return new JSONResponse(['success' => false, 'error' => $l->t('status_validation_failed'), 'fields' => $fields, 'error_code' => $code], $status);
    }

    private function currentLocale(): string
    {
        try {
            $uid = $this->userSession->getUser()?->getUID();
            if (is_string($uid) && $uid !== '') {
                return (string)$this->config->getUserValue($uid, 'core', 'lang', $this->config->getSystemValueString('default_language', 'en'));
            }
        } catch (\Throwable) {}
        return $this->config->getSystemValueString('default_language', 'en');
    }

    private function auditBestEffort(string $action, string $target, array $meta = []): void
    {
        try {
            $user = $this->userSession->getUser();
            $uid = $user?->getUID() ?? 'unknown';
            $this->logger->info('TicketCheck status registry mutation', ['actor' => $uid, 'action' => $action, 'target' => $target, 'meta' => $meta]);
        } catch (\Throwable) {}
    }

    /**
     * Set the default category applied to new tickets.
     */
    #[NoAdminRequired]
    public function setDefaultTicketCategory(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketCategories === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $key = (string)$this->request->getParam('key', '');
        try {
            $this->ticketCategories->setDefaultKey($key, $this->ticketCategoryActorUid());
            return new JSONResponse(['success' => true, 'key' => $this->ticketCategories->defaultKey()]);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('category_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketCategoryBusy($l);
        }
    }

    /**
     * Delete KB category
     */
    #[NoAdminRequired]
    public function deleteKBCategory(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->isKnowledgeBaseEnabled()) {
            return new JSONResponse(['error' => $l->t('knowledge_base_disabled_message')], 403);
        }
        try {
            // Prevent deleting default "General"
            foreach ($this->categoryService->list() as $c) {
                if ($c->getId() === $id && $c->getName() === 'General') {
                    return new JSONResponse(['error' => $l->t('cannot_delete_default_category')], 400);
                }
            }
            $this->categoryService->delete($id);
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $l->t('category_not_found')], 404);
        }
    }

    /**
     * Get escalation rules
     */
    #[NoAdminRequired]
    public function getEscalationRules(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        try {
            $rules = $this->escalationRuleMapper->findAll();
            $data = array_map(static function (EscalationRule $r) {
                return [
                    'id' => $r->getId(),
                    'name' => $r->getName(),
                    'conditions' => $r->getConditionsDecoded(),
                    'action' => $r->getActionDecoded(),
                    'is_active' => $r->getIsActive(),
                    'created_at' => $r->getCreatedAt()?->format('c'),
                ];
            }, $rules);
            return new JSONResponse($data);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to get escalation rules', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Create escalation rule
     */
    #[NoAdminRequired]
    public function createEscalationRule(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        $name = trim((string)$this->request->getParam('name', ''));
        if ($name === '') {
            return new JSONResponse(['error' => $l->t('name_required')], 422);
        }
        $conditions = $this->parseConditions($this->request->getParam('conditions', []));
        $action = $this->parseAction($this->request->getParam('action', []));
        if (!$this->isAssignableUserValid($action['assign_to'])) {
            return new JSONResponse(['error' => $l->t('invalid_user_id')], 422);
        }
        $isActive = (int)($this->request->getParam('is_active') !== false);

        $rule = new EscalationRule();
        $rule->setName($name);
        $rule->setConditions($conditions);
        $rule->setAction($action);
        $rule->setIsActive($isActive);
        $rule->setCreatedAt(new \DateTime());

        try {
            $created = $this->escalationRuleMapper->insertRule($rule);
            return new JSONResponse([
                'success' => true,
                'rule' => [
                    'id' => $created->getId(),
                    'name' => $created->getName(),
                    'conditions' => $created->getConditionsDecoded(),
                    'action' => $created->getActionDecoded(),
                    'is_active' => $created->getIsActive(),
                    'created_at' => $created->getCreatedAt()?->format('c'),
                ],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create escalation rule', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Update escalation rule
     */
    #[NoAdminRequired]
    public function updateEscalationRule(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        try {
            $rule = $this->escalationRuleMapper->find($id);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $l->t('rule_not_found')], 404);
        }

        $name = $this->request->getParam('name');
        if ($name !== null) {
            $name = trim((string)$name);
            if ($name === '') {
                return new JSONResponse(['error' => $l->t('name_required')], 422);
            }
            $rule->setName($name);
        }
        if ($this->request->getParam('conditions') !== null) {
            $rule->setConditions($this->parseConditions($this->request->getParam('conditions', [])));
        }
        if ($this->request->getParam('action') !== null) {
            $action = $this->parseAction($this->request->getParam('action', []));
            if (!$this->isAssignableUserValid($action['assign_to'])) {
                return new JSONResponse(['error' => $l->t('invalid_user_id')], 422);
            }
            $rule->setAction($action);
        }
        if ($this->request->getParam('is_active') !== null) {
            $rule->setIsActive((int)filter_var($this->request->getParam('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        try {
            $updated = $this->escalationRuleMapper->updateRule($rule);
            return new JSONResponse([
                'success' => true,
                'rule' => [
                    'id' => $updated->getId(),
                    'name' => $updated->getName(),
                    'conditions' => $updated->getConditionsDecoded(),
                    'action' => $updated->getActionDecoded(),
                    'is_active' => $updated->getIsActive(),
                    'created_at' => $updated->getCreatedAt()?->format('c'),
                ],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update escalation rule', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Delete escalation rule
     */
    #[NoAdminRequired]
    public function deleteEscalationRule(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        try {
            $rule = $this->escalationRuleMapper->find($id);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $l->t('rule_not_found')], 404);
        }
        try {
            $this->escalationRuleMapper->deleteRule($rule);
            return new JSONResponse(['success' => true]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to delete escalation rule', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    private function parseConditions(mixed $raw = []): array
    {
        $conditions = is_array($raw) ? $raw : [];
        $ageHours = isset($conditions['age_hours']) ? (int)$conditions['age_hours'] : 24;
        $ageHours = max(1, min(8760, $ageHours)); // 1h–1y
        $minPriority = isset($conditions['min_priority']) ? (string)$conditions['min_priority'] : null;
        if ($minPriority !== null && !in_array($minPriority, Ticket::getPriorities(), true)) {
            $minPriority = null;
        }

        $statuses = [];
        if (isset($conditions['statuses']) && is_array($conditions['statuses'])) {
            foreach ($conditions['statuses'] as $statusRaw) {
                $normalized = $this->normalizeEscalationStatusToken((string)$statusRaw);
                if ($normalized !== null) {
                    $statuses[] = $normalized;
                }
            }
            $statuses = array_values(array_unique($statuses));
        }

        return [
            'age_hours' => $ageHours,
            'min_priority' => $minPriority,
            'statuses' => $statuses,
        ];
    }

    private function parseAction(mixed $raw = []): array
    {
        $action = is_array($raw) ? $raw : [];
        $setPriority = isset($action['set_priority']) ? (string)$action['set_priority'] : null;
        $assignTo = isset($action['assign_to']) ? trim((string)$action['assign_to']) : null;
        if ($assignTo === '') {
            $assignTo = null;
        }
        return [
            'set_priority' => $setPriority,
            'assign_to' => $assignTo,
        ];
    }

    /**
     * Build assignable users for escalation actions.
     *
     * @return array<int,array{user_id:string,user_name:string}>
     */
    private function getAssignableUsers(): array
    {
        $usersById = [];
        $helpdeskGroups = [PermissionService::GROUP_HELPDESK_ADMINS, PermissionService::GROUP_HELPDESK_AGENTS];
        foreach ($helpdeskGroups as $groupId) {
            $group = $this->groupManager->get($groupId);
            if ($group === null) {
                continue;
            }
            foreach ($group->getUsers() as $user) {
                // Group membership can outlive the login itself — a deactivated
                // account must never be offered as an escalation target.
                if (!$user->isEnabled()) {
                    continue;
                }
                $uid = $user->getUID();
                if (!isset($usersById[$uid])) {
                    $usersById[$uid] = [
                        'user_id' => $uid,
                        'user_name' => $user->getDisplayName(),
                    ];
                }
            }
        }

        if (empty($usersById)) {
            $allUsers = $this->userManager->search('', 200);
            foreach ($allUsers as $user) {
                if (!$user->isEnabled()) {
                    continue;
                }
                $uid = $user->getUID();
                if ($this->groupManager->isInGroup($uid, PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
                    continue;
                }
                $usersById[$uid] = [
                    'user_id' => $uid,
                    'user_name' => $user->getDisplayName(),
                ];
            }
        }

        $users = array_values($usersById);
        usort($users, static function (array $a, array $b): int {
            return strcmp($a['user_name'], $b['user_name']);
        });
        return $users;
    }

    private function isAssignableUserValid(?string $assignTo): bool
    {
        if ($assignTo === null || $assignTo === '') {
            return true;
        }
        foreach ($this->getAssignableUsers() as $user) {
            if ($user['user_id'] === $assignTo) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalize a value to 'yes' or 'no' for config storage.
     */
    /**
     * Inbound-mail settings page payload: live status (secrets-free) plus the
     * project/category pickers for the routing table.
     *
     * @return array<string, mixed>
     */
    private function inboundMailSettingsExtras(): array
    {
        // The trusted-relay table reuses the review queue's card-transform
        // recipe (tc-agent-table + tc-table--cards live in agent-access.css).
        \OCP\Util::addStyle(\OCA\Ticketcheck\AppInfo\Application::APP_ID, 'agent-access');
        $projects = [];
        if ($this->projectService !== null) {
            foreach ($this->projectService->getAllProjects(200) as $project) {
                $projects[] = [
                    'id' => (int)($project['id'] ?? 0),
                    'name' => (string)($project['name'] ?? ''),
                ];
            }
        }
        // Ticket categories come from the dynamic category table so the
        // routing table can never offer values the ticket model would reject.
        $categories = $this->ticketCategories !== null
            ? array_map(
                static fn (array $o): array => ['id' => $o['key'], 'name' => $o['label']],
                $this->ticketCategories->options(),
            )
            : array_map(
                static fn (string $cat): array => ['id' => $cat, 'name' => $cat],
                Ticket::getCategories(),
            );

        return [
            'inboundMailStatus' => $this->inboundMailConfig !== null ? $this->inboundMailConfig->status() : [],
            'inboundMailProjects' => $projects,
            'inboundMailCategories' => $categories,
            'inboundImapOauthBeginUrl' => $this->urlGenerator->linkToRoute('ticketcheck.settings.inboundImapOauthBegin'),
            'inboundMailReviewUrl' => $this->urlGenerator->linkToRoute('ticketcheck.settings.inboundMailReview'),
        ];
    }

    /**
     * Inbound-mail endpoints share the settings authz surface (NC-admin or
     * delegated app-admins). Returns false when the optional wiring is absent.
     */
    private function inboundMailReady(): bool
    {
        return $this->inboundMailConfig !== null
            && $this->inboundMailAuth !== null
            && $this->inboundMailDetect !== null;
    }

    /**
     * GET: live mailbox status — never returns secrets, only *_set flags.
     */
    #[NoAdminRequired]
    public function inboundImapStatus(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->inboundMailReady()) {
            return new JSONResponse(['error' => $l->t('inbound_err_unavailable')], 500);
        }
        assert($this->inboundMailConfig !== null);

        return new JSONResponse(['status' => $this->inboundMailConfig->status()]);
    }

    /**
     * POST: validate + persist mailbox config. Field-level errors serialize
     * for inline rendering (never a bare banner).
     */
    #[NoAdminRequired]
    public function inboundImapSave(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->inboundMailReady()) {
            return new JSONResponse(['error' => $l->t('inbound_err_unavailable')], 500);
        }
        assert($this->inboundMailConfig !== null && $this->inboundMailAuth !== null && $this->inboundMailDetect !== null);

        $raw = [
            'address' => $this->request->getParam('address'),
            'auth_mode' => $this->request->getParam('auth_mode'),
            'oauth_provider' => $this->request->getParam('oauth_provider'),
            'host' => $this->request->getParam('host'),
            'port' => $this->request->getParam('port'),
            'enc' => $this->request->getParam('enc'),
            'username' => $this->request->getParam('username'),
            'folder' => $this->request->getParam('folder'),
            'password' => $this->request->getParam('password'),
            'allow_private_host' => $this->request->getParam('allow_private_host'),
            'allow_self_signed' => $this->request->getParam('allow_self_signed'),
            'process_backlog' => $this->request->getParam('process_backlog'),
            'require_reply_token' => $this->request->getParam('require_reply_token'),
            'static_reply_to' => $this->request->getParam('static_reply_to'),
            'send_via_smtp' => $this->request->getParam('send_via_smtp'),
            'dsgvo_ack' => $this->request->getParam('dsgvo_ack'),
            'unknown_sender_policy' => $this->request->getParam('unknown_sender_policy'),
            'verify_policy' => $this->request->getParam('verify_policy'),
            'routing' => $this->request->getParam('routing'),
            'trusted_relays' => $this->request->getParam('trusted_relays'),
            'relay_authserv' => $this->request->getParam('relay_authserv'),
            'smtp_host' => $this->request->getParam('smtp_host'),
            'smtp_port' => $this->request->getParam('smtp_port'),
            'smtp_enc' => $this->request->getParam('smtp_enc'),
            'smtp_username' => $this->request->getParam('smtp_username'),
            'smtp_password' => $this->request->getParam('smtp_password'),
            'smtp_from' => $this->request->getParam('smtp_from'),
            'enable_after_test' => $this->request->getParam('enable_after_test'),
        ];

        try {
            $validated = $this->inboundMailConfig->validateInput($raw);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('inbound_err_validation'), 'fields' => $e->getErrors()], 422);
        }

        $this->inboundMailConfig->save($validated);

        if (!$this->inboundMailConfig->truthy($raw['enable_after_test'] ?? null)) {
            return new JSONResponse([
                'success' => true,
                'status' => $this->inboundMailConfig->status(),
            ]);
        }

        // DEC-22/MH-27 one-request orchestration: save → detect/test → enable.
        // Test-fail keeps the saved config (no input loss), enabled stays off,
        // and error_class drives the contextual opt-in reveal (MH-29).
        if (!$this->inboundMailConfig->hasTestableConfig()) {
            return new JSONResponse([
                'success' => true,
                'enabled' => false,
                'error_class' => 'auth',
                'error' => $l->t('inbound_err_not_configured'),
                'status' => $this->inboundMailConfig->status(),
            ]);
        }
        if (!$this->inboundMailConfig->probeThrottleCheck()) {
            return new JSONResponse([
                'success' => true,
                'enabled' => false,
                'error_class' => 'network',
                'error' => $l->t('inbound_err_rate_limited'),
                'status' => $this->inboundMailConfig->status(),
            ]);
        }

        $probe = $this->probeInboundImap();
        if (empty($probe['imap']['ok'])) {
            $class = $this->inboundErrorClass($probe['imap'], $probe['smtp'] ?? null);
            return new JSONResponse([
                'success' => true,
                'enabled' => false,
                'error_class' => $class,
                'error' => $this->inboundProbeMessage($probe['imap'], $class),
                // Same wire contract as inboundImapTest: never echo probe
                // internals (sanitized server detail included).
                'imap' => ['ok' => false, 'error' => (string)($probe['imap']['error'] ?? $probe['imap']['reason'] ?? 'unreachable')],
                'smtp' => $probe['smtp'],
                'status' => $this->inboundMailConfig->status(),
            ]);
        }

        $enableError = $this->enableInboundImapNow($probe['cfg']);
        $smtpFailed = isset($probe['smtp']) && empty($probe['smtp']['ok']);

        return new JSONResponse([
            'success' => true,
            'enabled' => $enableError === null,
            'error_class' => $enableError !== null ? 'network' : ($smtpFailed ? 'network' : null),
            'error' => $enableError !== null ? $l->t($enableError) : ($smtpFailed ? $this->inboundProbeMessage($probe['smtp'], 'network') : null),
            'imap' => array_intersect_key($probe['imap'], array_flip(['ok', 'host', 'port', 'enc'])),
            'smtp' => $probe['smtp'],
            'status' => $this->inboundMailConfig->status(),
        ]);
    }

    /**
     * POST: probe the STORED config (save → test → enable is one flow in the
     * UI, but the probe always tests what is persisted). Throttled so the
     * endpoint cannot become a credential-confirmation oracle. Results never
     * echo secrets or raw server responses.
     */
    #[NoAdminRequired]
    public function inboundImapTest(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->inboundMailReady()) {
            return new JSONResponse(['error' => $l->t('inbound_err_unavailable')], 500);
        }
        assert($this->inboundMailConfig !== null && $this->inboundMailAuth !== null && $this->inboundMailDetect !== null);
        if (!$this->inboundMailConfig->probeThrottleCheck()) {
            return new JSONResponse(['error' => $l->t('inbound_err_rate_limited')], 429);
        }

        if (!$this->inboundMailConfig->hasTestableConfig()) {
            return new JSONResponse(['error' => $l->t('inbound_err_not_configured')], 422);
        }

        $probe = $this->probeInboundImap();
        $imapOk = !empty($probe['imap']['ok']);
        $smtp = $probe['smtp'];

        return new JSONResponse([
            'success' => $imapOk && ($smtp === null || !empty($smtp['ok'])),
            'error_class' => $imapOk ? ($smtp !== null && empty($smtp['ok']) ? 'network' : null)
                : $this->inboundErrorClass($probe['imap'], $smtp),
            'imap' => $imapOk
                ? array_intersect_key($probe['imap'], array_flip(['ok', 'host', 'port', 'enc']))
                : ['ok' => false, 'error' => (string)($probe['imap']['error'] ?? $probe['imap']['reason'] ?? 'unreachable')],
            'smtp' => $smtp,
            'status' => $this->inboundMailConfig->status(),
        ]);
    }

    /**
     * Dial/detect the stored config + optional SMTP probe. A successful
     * auto-detect persists the endpoint (DEC-22 — otherwise the poll job
     * could never connect) and markTestPassed hashes the persisted values.
     *
     * @return array{imap: array<string, mixed>, smtp: ?array<string, mixed>, cfg: array<string, mixed>}
     */
    private function probeInboundImap(): array
    {
        assert($this->inboundMailConfig !== null && $this->inboundMailAuth !== null && $this->inboundMailDetect !== null);
        $cfg = $this->inboundMailConfig->mailboxConfig();
        try {
            $cred = $this->inboundMailAuth->resolve($cfg);
        } catch (\Throwable) {
            return ['imap' => ['ok' => false, 'error' => 'auth'], 'smtp' => null, 'cfg' => $cfg];
        }

        if (trim((string)$cfg['host']) !== '') {
            // Explicit host — single dial.
            $imap = ImapSyncClient::connect([
                'host' => (string)$cfg['host'],
                'port' => (int)$cfg['port'],
                'enc' => (string)$cfg['enc'],
                'user' => $cred['user'],
                'secret' => $cred['secret'],
                'authMode' => $cred['mode'],
                'allowSelfSigned' => !empty($cfg['allow_self_signed']),
                'allowPrivateHost' => !empty($cfg['allow_private_host']),
                'timeoutSeconds' => 15.0,
            ]);
            if (!empty($imap['ok']) && !empty($imap['client'])) {
                $imap['client']->close();
                $imap = ['ok' => true, 'detected' => false];
            }
        } else {
            $imap = $this->inboundMailDetect->detect($cfg, $cred['secret'], !empty($cfg['allow_private_host']));
            if (!empty($imap['ok'])) {
                // Write race: a concurrent save may have installed an
                // explicit host while detect was dialing — never clobber
                // it, and never stamp test_passed for a config we did not
                // actually dial.
                $fresh = $this->inboundMailConfig->mailboxConfig();
                if (trim((string)$fresh['host']) === '') {
                    $this->inboundMailConfig->applyDetectedEndpoint(
                        (string)$imap['host'], (int)$imap['port'], (string)$imap['enc'],
                        (string)$cred['user'],
                    );
                    $cfg = $this->inboundMailConfig->mailboxConfig();
                } else {
                    $imap['stale'] = true;
                    $cfg = $fresh;
                }
            }
        }

        $smtp = null;
        if (!empty($imap['ok']) && !empty($cfg['send_via_smtp'])) {
            $smtpCfg = $this->inboundMailConfig->smtpConfig();
            if ($smtpCfg['host'] !== '') {
                try {
                    $smtpCred = $this->inboundMailAuth->resolveSmtp($smtpCfg, $cfg);
                    HelpdeskSmtpClient::probe([
                        'host' => $smtpCfg['host'],
                        'port' => $smtpCfg['port'],
                        'enc' => $smtpCfg['enc'],
                        'username' => $smtpCred['user'],
                        'password' => $smtpCred['secret'],
                        'authMode' => $smtpCred['mode'],
                        'from' => $smtpCfg['from'] !== '' ? $smtpCfg['from'] : (string)$cfg['address'],
                        'to' => (string)$cfg['address'],
                        'subject' => 'probe',
                        'allowPrivateHost' => !empty($cfg['allow_private_host']),
                        'allowSelfSignedCert' => !empty($cfg['allow_self_signed']),
                    ]);
                    $smtp = ['ok' => true];
                } catch (\Throwable $e) {
                    $smtp = ['ok' => false, 'error' => $this->inboundProbeError($e)];
                }
            }
        }

        if (!empty($imap['ok']) && empty($imap['stale'])) {
            $this->inboundMailConfig->markTestPassed($cfg);
        }

        return ['imap' => $imap, 'smtp' => $smtp, 'cfg' => $cfg];
    }

    /**
     * Map a failed probe to the MH-29 error_class enum that drives the
     * contextual opt-in reveal: {auth|cert|network|private_host|blocked}.
     *
     * @param array<string, mixed> $imap
     * @param array<string, mixed>|null $smtp
     */
    private function inboundErrorClass(array $imap, ?array $smtp): string
    {
        $reason = (string)($imap['error'] ?? $imap['reason'] ?? '');
        if ($reason === 'missing_credentials') {
            return 'auth';
        }
        if (in_array($reason, ['auth', 'cert', 'network', 'private_host', 'blocked'], true)) {
            if ($reason === 'blocked') {
                $detail = (string)($imap['detail'] ?? '');
                return str_contains($detail, 'dialed') ? 'blocked' : 'private_host';
            }
            return $reason;
        }
        if ($reason !== '') {
            $cls = ImapConnection::classifyError($reason);
            return $cls === 'unknown' ? 'network' : $cls;
        }
        if ($smtp !== null && empty($smtp['ok'])) {
            $cls = ImapConnection::classifyError((string)($smtp['error'] ?? ''));
            return $cls === 'unknown' ? 'network' : $cls;
        }

        return 'network';
    }

    /**
     * Plain-language failure line for the result region — never echoes raw
     * server banners (same contract as inboundProbeError).
     *
     * @param array<string, mixed> $probe
     */
    private function inboundProbeMessage(array $probe, ?string $errorClass = null): string
    {
        $l = $this->l10nFactory->get('ticketcheck');
        $reason = (string)($probe['error'] ?? $probe['reason'] ?? 'unreachable');
        // 'blocked' covers pre-dial private-host refusal AND post-connect
        // peer refusal — the class carries the discrimination for the text.
        if ($reason === 'blocked' && $errorClass !== null) {
            $reason = $errorClass;
        }
        $key = 'inbound_reason_' . $reason;
        $translated = $l->t($key);
        if ($translated === $key && $errorClass !== null) {
            $classKey = 'inbound_reason_' . $errorClass;
            $translated = $l->t($classKey);
            if ($translated !== $classKey) {
                return $translated;
            }
        }

        return $translated !== $key ? $translated : $l->t('inbound_reason_unreachable');
    }

    /**
     * Collapse probe exceptions into stable machine reasons — raw exception
     * text may carry server banners or hostnames a delegated admin must not
     * use as an oracle.
     */
    private function inboundProbeError(\Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            $errors = $e->getErrors();
            $msg = strtolower(implode(' ', array_values($errors)));
            if (str_contains($msg, 'auth')) {
                return 'auth';
            }
            if (str_contains($msg, 'blocked') || str_contains($msg, 'private')) {
                return 'host_blocked';
            }
            return 'config';
        }

        return 'network';
    }

    /**
     * POST: enable polling. Hard gate — requires a passing probe against the
     * CURRENT stored config, then baselines the UID cursor (UIDNEXT-1, or 0
     * when process_backlog is on).
     */
    #[NoAdminRequired]
    public function inboundImapEnable(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->inboundMailReady()) {
            return new JSONResponse(['error' => $l->t('inbound_err_unavailable')], 500);
        }
        assert($this->inboundMailConfig !== null && $this->inboundMailAuth !== null && $this->inboundMailDetect !== null);

        $cfg = $this->inboundMailConfig->mailboxConfig();
        $error = $this->enableInboundImapNow($cfg);
        if ($error === 'inbound_err_test_required') {
            return new JSONResponse(['error' => $l->t($error)], 422);
        }
        if ($error !== null) {
            return new JSONResponse(['error' => $l->t($error)], 502);
        }

        return new JSONResponse(['success' => true, 'status' => $this->inboundMailConfig->status()]);
    }

    /**
     * Connect + baseline + flip enabled. Shared by the enable endpoint and
     * the DEC-22 save-orchestrated path. Returns an l10n error key or null.
     *
     * @param array<string, mixed> $cfg
     */
    private function enableInboundImapNow(array $cfg): ?string
    {
        assert($this->inboundMailConfig !== null && $this->inboundMailAuth !== null && $this->inboundMailDetect !== null);
        if (!$this->inboundMailConfig->configMatchesLastPass($cfg)) {
            return 'inbound_err_test_required';
        }

        try {
            $cred = $this->inboundMailAuth->resolve($cfg);
        } catch (\Throwable) {
            return 'inbound_err_test_required';
        }

        $res = ImapSyncClient::connect([
            'host' => (string)$cfg['host'],
            'port' => (int)$cfg['port'],
            'enc' => (string)$cfg['enc'],
            'user' => $cred['user'],
            'secret' => $cred['secret'],
            'authMode' => $cred['mode'],
            'allowSelfSigned' => !empty($cfg['allow_self_signed']),
            'allowPrivateHost' => !empty($cfg['allow_private_host']),
            'timeoutSeconds' => 15.0,
        ]);
        if (empty($res['ok']) || empty($res['client'])) {
            return 'inbound_err_enable_unreachable';
        }

        try {
            $select = $res['client']->selectFolder((string)$cfg['folder']);
            if (empty($select['ok'])) {
                return 'inbound_err_enable_unreachable';
            }
            $uidvalidity = (int)($select['uidvalidity'] ?? 0);
            $uidnext = (int)($select['uidnext'] ?? 1);
            $baseline = $this->inboundMailConfig->baselineForEnable($cfg, $uidnext, $uidvalidity);
            $this->inboundMailConfig->enable($cfg, $baseline, $uidvalidity);
        } finally {
            $res['client']->close();
        }

        return null;
    }

    /**
     * POST: stop polling. Config is kept; secrets untouched.
     */
    #[NoAdminRequired]
    public function inboundImapDisable(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->inboundMailConfig === null) {
            return new JSONResponse(['error' => $l->t('inbound_err_unavailable')], 500);
        }

        $this->inboundMailConfig->disable();

        return new JSONResponse(['success' => true, 'status' => $this->inboundMailConfig->status()]);
    }

    /**
     * POST: dismiss the current ignored-review notice. Manager/admin only.
     * Stores a timestamp; rows received after it reappear (FM-07).
     */
    #[NoAdminRequired]
    public function inboundImapDismissIgnored(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->inboundMailReady()) {
            return new JSONResponse(['error' => $l->t('inbound_err_unavailable')], 500);
        }

        assert($this->inboundMailConfig !== null);
        $this->inboundMailConfig->setIgnoredReviewDismissedAt((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM));

        return new JSONResponse([
            'success' => true,
            'status' => $this->inboundMailConfig->status(),
        ]);
    }

    /**
     * GET: admin-only read-only review queue for set-aside inbound mail (FM-05/06).
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function inboundMailReview(): Response
    {
        // The review table is a tc-agent-table/tc-table--cards card-transform
        // table (agent-access.css): without this sheet the ≤640px blanket
        // .tc-table-wrap hide in app.css wins and the whole queue is
        // display:none on phones (found by e2e seeded test at 320px,
        // 2026-12-10 review fix). The agent-settings section already loads
        // it the same way (agentSettingsExtras). The shared transfer pack
        // supplies the dialog/choice-card/form-row recipes the dialogs emit —
        // agent-access.css must not fork them (FM-29).
        \OCP\Util::addStyle(\OCA\Ticketcheck\AppInfo\Application::APP_ID, 'common/transfer');
        \OCP\Util::addStyle(\OCA\Ticketcheck\AppInfo\Application::APP_ID, 'agent-access');
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            $response = $this->renderAppPage(
                'error',
                [
                    'message' => $l->t('permission_denied_admin_only_settings'),
                    'error' => $l->t('access_denied'),
                ],
                'error',
                $l->t('access_denied'),
                $l->t('permission_denied_admin_only_settings'),
            );
            $response->setStatus(Http::STATUS_FORBIDDEN);
            return $this->configureCSPWithNonce($response, 'settings');
        }
        if ($this->inboundMailConfig === null || !$this->inboundMailConfig->reviewStorageAvailable()) {
            $response = $this->renderAppPage(
                'error',
                [
                    'message' => $l->t('inbound_err_unavailable'),
                    'error' => $l->t('inbound_err_unavailable'),
                ],
                'error',
                $l->t('inbound_review_page_title'),
                $l->t('inbound_review_page_help'),
            );
            $response->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
            return $this->configureCSPWithNonce($response, 'settings');
        }

        $limitRaw = $this->request->getParam('limit', 50);
        $limit = is_numeric($limitRaw) ? (int)$limitRaw : 50;
        if ($limit <= 0) {
            $limit = 50;
        }
        $limit = min(100, $limit);
        $offsetRaw = $this->request->getParam('offset', 0);
        $offset = is_numeric($offsetRaw) ? (int)$offsetRaw : 0;
        $offset = max(0, $offset);
        $actions = InboundMailConfigService::reviewActions();

        $items = [];
        $total = 0;
        $reviewError = '';
        try {
            // The review page lists every set-aside row. The dismiss timestamp
            // only silences the status-card notice (FM-07); it must not hide
            // evidence from the admin who deliberately opens this page.
            $total = $this->inboundMailConfig->countReviewItems($actions);
            // A hand-edited offset beyond the last page would otherwise render
            // an inverted "Showing 10000–9999 of N" head count over a misleading
            // empty state. Clamp to the last page start so the count the admin
            // reads stays truthful (spec FM-04: invalid offset normalizes).
            if ($total > 0 && $offset >= $total) {
                $offset = intdiv($total - 1, $limit) * $limit;
            }
            $rows = $this->inboundMailConfig->findReviewItems($actions, $limit, $offset);
            $items = array_map(function (\OCA\Ticketcheck\Db\InboundMessage $row) use ($l): array {
                return [
                    'id' => (int)$row->getId(),
                    'received_at' => $row->getReceivedAt() ? $row->getReceivedAt()->format('Y-m-d H:i:s') : '',
                    'from_addr' => (string)($row->getFromAddr() ?? ''),
                    // Claimed identity (verified relay Reply-To) vs transport
                    // sender: the admin must see who the mail claimed to be.
                    'customer_addr' => (string)($row->getCustomerAddr() ?? ''),
                    'subject' => (string)($row->getSubject() ?? ''),
                    'action' => (string)$row->getAction(),
                    'action_label' => $this->inboundReviewActionLabel($l, (string)$row->getAction()),
                    'error' => (string)($row->getError() ?? ''),
                ];
            }, $rows);
        } catch (\Throwable $e) {
            $this->logger->error('Inbound mail review query failed: ' . $e->getMessage(), ['exception' => $e]);
            $reviewError = $l->t('inbound_review_error');
        }

        // Compact summary for the page head (FM-05): configured mailbox
        // address + last check. Same manager-gated surface as the settings
        // card, so no new exposure; empty values render as a dash.
        $reviewMailboxAddress = '';
        $reviewLastSyncAt = '';
        try {
            $reviewStatus = $this->inboundMailConfig->status();
            $reviewMailboxAddress = (string)($reviewStatus['address'] ?? '');
            $reviewLastSyncAt = (string)($reviewStatus['last_sync_at'] ?? '');
        } catch (\Throwable $e) {
            $this->logger->error('Inbound mail review summary failed: ' . $e->getMessage(), ['exception' => $e]);
        }

        $nextOffset = $offset + $limit;
        $reviewUrl = $this->urlGenerator->linkToRoute('ticketcheck.settings.inboundMailReview');
        $params = [
            'reviewItems' => $items,
            'reviewTotal' => $total,
            'reviewLimit' => $limit,
            'reviewOffset' => $offset,
            'reviewNextOffset' => $nextOffset,
            'reviewPrevOffset' => max(0, $offset - $limit),
            'reviewHasPrev' => $offset > 0,
            'reviewHasNext' => $nextOffset < $total,
            'reviewPrevUrl' => $reviewUrl . '?limit=' . $limit . '&offset=' . max(0, $offset - $limit),
            'reviewNextUrl' => $reviewUrl . '?limit=' . $limit . '&offset=' . $nextOffset,
            'reviewError' => $reviewError,
            'reviewMailboxAddress' => $reviewMailboxAddress,
            'reviewLastSyncAt' => $reviewLastSyncAt,
            'reviewBackUrl' => $this->urlGenerator->linkToRoute('ticketcheck.settings.section', ['section' => 'inbound-mail']),
            'breadcrumbParent' => [
                'label' => $l->t('inbound_mail_settings_title'),
                'url' => $this->urlGenerator->linkToRoute('ticketcheck.settings.section', ['section' => 'inbound-mail']),
            ],
        ];

        $response = $this->renderAppPage(
            'inbound-mail-review',
            $params,
            'settings',
            $l->t('inbound_review_page_title'),
            $l->t('inbound_review_page_help'),
            null,
        );
        if ($reviewError !== '') {
            $response->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        return $this->configureCSPWithNonce($response, 'settings');
    }

    private function inboundReviewActionLabel(\OCP\IL10N $l, string $action): string
    {
        return match ($action) {
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_CAP => $l->t('inbound_review_reason_cap'),
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_UNAUTHORIZED => $l->t('inbound_review_reason_unauthorized'),
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_NO_TICKET => $l->t('inbound_review_reason_no_ticket'),
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_BAD_TOKEN => $l->t('inbound_review_reason_bad_token'),
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_POLICY => $l->t('inbound_review_reason_policy'),
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_EMPTY => $l->t('inbound_review_reason_empty'),
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_RELAY_AUTH => $l->t('inbound_review_reason_relay_auth'),
            \OCA\Ticketcheck\Db\InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED => $l->t('inbound_review_reason_sender_unverified'),
            default => $l->t('inbound_review_reason_unknown'),
        };
    }

    /**
     * GET: redirect the admin into the provider consent flow. The state token
     * is single-use, expires in 10 min, and is bound to the initiating UID.
     * The attribute is mandatory: only callers are tokenless browser
     * navigations; the state token minted in-method is the real CSRF guard.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function inboundImapOauthBegin(): Response
    {
        $l = $this->l10nFactory->get('ticketcheck');
        $user = $this->userSession->getUser();
        if (!$this->permissionService->canManageSettings() || $user === null) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->inboundMailOAuth === null || $this->inboundMailConfig === null) {
            return new JSONResponse(['error' => $l->t('inbound_err_unavailable')], 500);
        }

        $provider = (string)$this->request->getParam('provider', '');
        try {
            $begin = $this->inboundMailOAuth->beginAuthorize($user->getUID(), $provider);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('inbound_err_validation'), 'fields' => $e->getErrors()], 422);
        }

        return new RedirectResponse($begin['authorizeUrl']);
    }

    /**
     * GET (provider redirect, no CSRF token possible): single-use state +
     * admin-UID binding inside completeAuthorize() provide the CSRF
     * equivalent. Ends back on the settings page with a machine flag.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function inboundImapOauthCallback(): Response
    {
        $target = $this->urlGenerator->linkToRoute('ticketcheck.settings.section', ['section' => 'inbound-mail']);
        $l = $this->l10nFactory->get('ticketcheck');
        $user = $this->userSession->getUser();
        if (!$this->permissionService->canManageSettings() || $user === null || $this->inboundMailOAuth === null) {
            return new RedirectResponse($target . '?oauth=forbidden');
        }

        try {
            $this->inboundMailOAuth->completeAuthorize(
                (string)$this->request->getParam('state', ''),
                (string)$this->request->getParam('code', ''),
                $user->getUID(),
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Inbound mail OAuth callback failed', [
                'app' => 'ticketcheck',
                'exception' => $e,
            ]);
            return new RedirectResponse($target . '?oauth=error');
        }

        return new RedirectResponse($target . '?oauth=ok');
    }

    private function normalizeYesNo(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        $v = strtolower(trim((string) $value));
        return in_array($v, ['yes', '1', 'true', 'on'], true) ? 'yes' : 'no';
    }

    private function isKnowledgeBaseEnabled(): bool
    {
        return $this->config->getAppValue('ticketcheck', 'kb_enabled', 'yes') === 'yes';
    }

    private function normalizeGroupList(string $raw): string
    {
        $groups = $this->parseGroupList($raw);
        return implode(',', $groups);
    }

    /**
     * @return array<int, string>
     */
    private function parseGroupList(string $raw): array
    {
        $groups = array_map(static fn (string $group): string => trim($group), explode(',', $raw));
        $groups = array_filter($groups, static fn (string $group): bool => $group !== '');
        return array_values(array_unique($groups));
    }

    /**
     * @param array<int, string> $groupIds
     * @return list<array{id: string, displayName: string}>
     */
    private function formatExtraGroupsForPicker(array $groupIds): array
    {
        $items = [];
        foreach ($groupIds as $groupId) {
            $gid = trim((string)$groupId);
            if ($gid === '') {
                continue;
            }
            $group = $this->groupManager->get($gid);
            $displayName = $group !== null && $group->getDisplayName() !== ''
                ? $group->getDisplayName()
                : $gid;
            $items[] = [
                'id' => $gid,
                'displayName' => $displayName,
                // Deleted/stale groups stay removable but get a "not found"
                // badge in the chip so admins can spot dead config.
                'missing' => $group === null,
            ];
        }
        return $items;
    }

    /**
     * @param list<string> $userIds
     * @return list<array{id: string, displayName: string}>
     */
    private function formatUsersForPicker(array $userIds): array
    {
        $items = [];
        foreach ($userIds as $userId) {
            $uid = trim((string)$userId);
            if ($uid === '') {
                continue;
            }
            $user = $this->userManager->get($uid);
            $items[] = [
                'id' => $uid,
                'displayName' => $user !== null && $user->getDisplayName() !== ''
                    ? $user->getDisplayName()
                    : $uid,
            ];
        }
        return $items;
    }

    /**
     * @return list<string>
     */
    private function normalizeUidListParam(mixed $raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $raw = trim((string)$raw);
            if ($raw === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $parts = $decoded;
            } else {
                $parts = preg_split('/[\s,;]+/', $raw) ?: [];
            }
        }
        $out = [];
        foreach ($parts as $uid) {
            if (!is_string($uid) && !is_int($uid)) {
                continue;
            }
            $uid = trim((string)$uid);
            if ($uid !== '' && !in_array($uid, $out, true)) {
                $out[] = $uid;
            }
        }
        return $out;
    }

    /**
     * @param array{
     *   allow_helpdesk_admins: bool,
     *   allow_helpdesk_agents: bool,
     *   allow_helpdesk_customers: bool,
     *   extra_groups: array<int, string>,
     *   access_restriction_enabled: bool,
     *   access_allowed_user_ids: list<string>,
     *   app_admin_user_ids: list<string>
     * } $settings
     * @return array{
     *   summary: array{total_users:int,allowed_users:int,blocked_users:int},
     *   allowed_users: array<int, array{uid:string,display_name:string}>,
     *   blocked_users: array<int, array{uid:string,display_name:string}>,
     *   truncated: array{allowed:bool,blocked:bool},
     *   preview_limits: array{user_search_limit:int,display_list_limit:int,user_sample_reached_cap:bool},
     *   affected_non_admin_count:int,
     *   affected_non_admin_users: array<int, array{uid:string,display_name:string}>,
     *   affected_includes_current_user: bool
     * }
     */
    private function calculatePolicyImpact(array $settings): array
    {
        $users = $this->userManager->search('', self::APP_ACCESS_PREVIEW_USER_SEARCH_LIMIT);
        if (!is_array($users)) {
            $users = [];
        }
        $allowed = [];
        $blocked = [];
        $affectedNonAdmins = [];
        $evaluated = 0;

        $currentUserId = $this->permissionService->getCurrentUserId();
        $currentSettings = $this->permissionService->getAppAccessSettings();
        $affectedIncludesCurrentUser = false;

        foreach ($users as $user) {
            // A deactivated account can never use the app — counting it in the
            // impact preview would overstate the blast radius of the change.
            if (!$user->isEnabled()) {
                continue;
            }
            $evaluated++;
            $uid = $user->getUID();
            $entry = [
                'uid' => $uid,
                'display_name' => $user->getDisplayName(),
            ];
            $isAllowedCurrent = $this->permissionService->canUserAccessAppWithSettings($uid, $currentSettings);
            $isAllowedProposed = $this->permissionService->canUserAccessAppWithSettings($uid, $settings);
            if ($isAllowedProposed) {
                $allowed[] = $entry;
            } else {
                $blocked[] = $entry;
            }

            $isInstanceAdmin = $this->groupManager->isAdmin($uid);
            if (!$isInstanceAdmin && $isAllowedCurrent && !$isAllowedProposed) {
                $affectedNonAdmins[] = $entry;
                if ($currentUserId !== null && $uid === $currentUserId) {
                    $affectedIncludesCurrentUser = true;
                }
            }
        }

        usort($allowed, static fn (array $a, array $b): int => strcmp($a['display_name'], $b['display_name']));
        usort($blocked, static fn (array $a, array $b): int => strcmp($a['display_name'], $b['display_name']));
        usort($affectedNonAdmins, static fn (array $a, array $b): int => strcmp($a['display_name'], $b['display_name']));

        return [
            'summary' => [
                // Evaluated population only — deactivated accounts are skipped
                // above and must not inflate the total.
                'total_users' => $evaluated,
                'allowed_users' => count($allowed),
                'blocked_users' => count($blocked),
            ],
            'allowed_users' => array_slice($allowed, 0, self::APP_ACCESS_PREVIEW_LIST_LIMIT),
            'blocked_users' => array_slice($blocked, 0, self::APP_ACCESS_PREVIEW_LIST_LIMIT),
            'truncated' => [
                'allowed' => count($allowed) > self::APP_ACCESS_PREVIEW_LIST_LIMIT,
                'blocked' => count($blocked) > self::APP_ACCESS_PREVIEW_LIST_LIMIT,
            ],
            'preview_limits' => [
                'user_search_limit' => self::APP_ACCESS_PREVIEW_USER_SEARCH_LIMIT,
                'display_list_limit' => self::APP_ACCESS_PREVIEW_LIST_LIMIT,
                'user_sample_reached_cap' => count($users) >= self::APP_ACCESS_PREVIEW_USER_SEARCH_LIMIT,
            ],
            'affected_non_admin_count' => count($affectedNonAdmins),
            'affected_non_admin_users' => array_slice($affectedNonAdmins, 0, 50),
            'affected_includes_current_user' => $affectedIncludesCurrentUser,
        ];
    }

    private function normalizeEscalationStatusToken(string $status): ?string
    {
        $token = strtolower(trim($status));
        if ($token === '') {
            return null;
        }

        $map = [
            'open' => Ticket::STATUS_IN_PROGRESS,
            'working' => Ticket::STATUS_IN_PROGRESS,
            'in_progress' => Ticket::STATUS_IN_PROGRESS,
            'waiting_customer' => Ticket::STATUS_WAITING,
            'waiting' => Ticket::STATUS_WAITING,
            'new' => Ticket::STATUS_NEW,
            'resolved' => Ticket::STATUS_DONE,
            'closed' => Ticket::STATUS_DONE,
            'done' => Ticket::STATUS_DONE,
        ];

        $normalized = $map[$token] ?? null;
        if ($normalized === null) {
            return null;
        }
        return in_array($normalized, Ticket::getStatuses(), true) ? $normalized : null;
    }
    /**
     * Settings extras for the resources section.
     */
    private function ticketResourceSettingsExtras(): array
    {
        return [
            'ticketResources' => $this->ticketResources !== null
                ? $this->ticketResources->listArrays() : [],
        ];
    }

    private function ticketResourceNotFound(IL10N $l): JSONResponse
    {
        return new JSONResponse(['success' => false, 'error' => $l->t('resource_not_found')], 404);
    }

    private function ticketResourceBusy(IL10N $l): JSONResponse
    {
        return new JSONResponse(['success' => false, 'error' => $l->t('resource_busy')], 409);
    }

    #[NoAdminRequired]
    public function listTicketResources(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketResources === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        return new JSONResponse($this->ticketResources->listArrays());
    }

    #[NoAdminRequired]
    public function createTicketResource(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketResources === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        try {
            $typeParam = $this->request->getParam('type');
            $created = $this->ticketResources->create(
                (string)$this->request->getParam('name', ''),
                $this->ticketCategoryActorUid(),
                is_string($typeParam) ? $typeParam : null,
            );
            return new JSONResponse(['success' => true, 'resource' => $this->ticketResources->toArray($created)], 201);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('resource_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketResourceBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    #[NoAdminRequired]
    public function updateTicketResource(string $key): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketResources === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $name = $this->request->getParam('name');
        $position = $this->request->getParam('position');
        $enabled = $this->request->getParam('enabled');
        $type = $this->request->getParam('type');
        try {
            $updated = $this->ticketResources->update(
                $key,
                $name !== null ? (string)$name : null,
                $position !== null ? (int)$position : null,
                $enabled !== null ? in_array(strtolower((string)$enabled), ['1', 'true', 'yes'], true) : null,
                $this->ticketCategoryActorUid(),
                is_string($type) ? $type : null,
            );
            return new JSONResponse(['success' => true, 'resource' => $this->ticketResources->toArray($updated)]);
        } catch (DoesNotExistException) {
            return $this->ticketResourceNotFound($l);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('resource_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketResourceBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    #[NoAdminRequired]
    public function deleteTicketResource(string $key): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketResources === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $replaceWith = $this->request->getParam('replace_with');
        try {
            $result = $this->ticketResources->delete(
                $key,
                $this->ticketCategoryActorUid(),
                is_string($replaceWith) && trim($replaceWith) !== '' ? trim($replaceWith) : null,
            );
            return new JSONResponse(['success' => true] + $result);
        } catch (DoesNotExistException) {
            return $this->ticketResourceNotFound($l);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('resource_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketResourceBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
    }

    #[NoAdminRequired]
    public function reorderTicketResources(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketResources === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $keys = $this->request->getParam('keys', []);
        if (!is_array($keys) || array_filter($keys, static fn ($k) => !is_string($k)) !== []) {
            return new JSONResponse(['error' => $l->t('resource_validation_failed'), 'fields' => ['order' => 'invalid_resource_order']], 422);
        }
        try {
            $this->ticketResources->reorder(array_values($keys), $this->ticketCategoryActorUid());
            return new JSONResponse(['success' => true]);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('resource_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketResourceBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    #[NoAdminRequired]
    public function exportTicketResources(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketResources === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        return new JSONResponse($this->ticketResources->exportResources());
    }

    #[NoAdminRequired]
    public function importTicketResources(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canManageSettings()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if ($this->ticketResources === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 500);
        }
        $payload = $this->request->getParam('payload');
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($payload)) {
            return new JSONResponse(['error' => $l->t('resource_import_invalid')], 422);
        }
        try {
            $result = $this->ticketResources->importResources($payload, $this->ticketCategoryActorUid());
            return new JSONResponse(['success' => true] + $result);
        } catch (ValidationException $e) {
            return new JSONResponse(['error' => $l->t('resource_validation_failed'), 'fields' => $e->getErrors()], 422);
        } catch (LockedException) {
            return $this->ticketResourceBusy($l);
        } catch (\Throwable $e) {
            $this->logger->error('Settings operation failed', ['exception' => $e]);
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

}
