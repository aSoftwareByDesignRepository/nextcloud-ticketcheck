<?php

declare(strict_types=1);

/**
 * Customer portal controller (guest-facing TicketCheck routes under /portal/*).
 *
 * **Rendering:** Actions return `TemplateResponse(..., 'guest')`, which wraps body HTML in
 * `templates/layout.guest.php`. That layout sets `#content` to `app-ticketcheck` (Nextcloud app id).
 * In-app staff pages use the default user layout with `PageRenderTrait` and `page-start.php` instead.
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\GuestLayoutParamsProvider;
use OCA\Ticketcheck\Service\GuestPasswordPolicyService;
use OCA\Ticketcheck\Service\GuestPortalPageService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\HtmlSanitizerService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCA\Ticketcheck\Service\SurveyService;
use OCA\Ticketcheck\Service\TicketLinkService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentDisplayHelper;
use OCA\Ticketcheck\Service\KbSearchTextHelper;
use OCA\Ticketcheck\Service\PortalTicketDisplay;
use OCA\Ticketcheck\Service\PortalTicketListFilterService;
use OCA\Ticketcheck\Service\TicketCategoryService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Db\KBArticleMapper;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Support\Mail\InstanceMailerTransport;
use OCA\Ticketcheck\Support\Mail\TicketMail;
use OCA\Theming\Service\ThemesService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\Util;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Controller for customer portal operations
 */
class CustomerPortalController extends Controller
{
    use CSPTrait;
    private TicketService $ticketService;
    private PermissionService $permissionService;
    private ProjectService $projectService;
    private TicketMapper $ticketMapper;
    private KBArticleMapper $kbArticleMapper;
    private AttachmentMapper $attachmentMapper;
    private IURLGenerator $urlGenerator;
    private IUserSession $userSession;
    private IGroupManager $groupManager;
    private IUserManager $userManager;
    /** @phpstan-ignore-next-line */
    private ThemesService $themesService;
    private \OCP\ISession $session;
    private EmailPreferencesService $emailPreferences;
    private SafeFilenameService $safeFilenameService;
    private IConfig $config;
    private IFactory $l10nFactory;
    private HtmlSanitizerService $htmlSanitizerService;
    private IMailer $mailer;
    private ?OutboundMailBudgetService $outboundMailBudget = null;
    private LoggerInterface $logger;
    private GuestLayoutParamsProvider $guestLayoutParamsProvider;
    private GuestPortalPageService $portalPageService;
    private SurveyService $surveyService;
    private TicketLinkService $ticketLinkService;
    private AttachmentUploadService $attachmentUploadService;
    private NavigationContextService $navigationContext;
    private GuestPasswordPolicyService $guestPasswordPolicy;
    private PortalTicketListFilterService $portalTicketListFilter;
    private AttachmentDeliveryService $attachmentDelivery;
    private ?TicketCategoryService $ticketCategories;
    private ?\OCA\Ticketcheck\Service\PortalSessionService $portalSessions = null;
    private ?\OCA\Ticketcheck\Db\GuestIdentityMapper $guestIdentities = null;
    private ?\OCA\Ticketcheck\Service\TicketNotificationDispatcher $notificationDispatcher = null;
    private ?\OCA\Ticketcheck\Service\TicketFilesAttachmentService $filesAttachments = null;
    private ?\OCA\Ticketcheck\Service\RequestTemplateService $requestTemplates = null;
    private ?\OCA\Ticketcheck\Service\LocaleFormatService $localeFormat = null;

    /** Maximum tickets loaded for guest list pages (email-scoped). */
    private const PORTAL_TICKET_LIST_LIMIT = 500;

    public function __construct(
        string $appName,
        IRequest $request,
        TicketService $ticketService,
        PermissionService $permissionService,
        ProjectService $projectService,
        TicketMapper $ticketMapper,
        KBArticleMapper $kbArticleMapper,
        AttachmentMapper $attachmentMapper,
        IURLGenerator $urlGenerator,
        IUserSession $userSession,
        IGroupManager $groupManager,
        IUserManager $userManager,
        ThemesService $themesService,
        \OCP\ISession $session,
        EmailPreferencesService $emailPreferences,
        SafeFilenameService $safeFilenameService,
        IConfig $config,
        IFactory $l10nFactory,
        HtmlSanitizerService $htmlSanitizerService,
        IMailer $mailer,
        LoggerInterface $logger,
        GuestLayoutParamsProvider $guestLayoutParamsProvider,
        SurveyService $surveyService,
        TicketLinkService $ticketLinkService,
        AttachmentUploadService $attachmentUploadService,
        NavigationContextService $navigationContext,
        GuestPortalPageService $portalPageService,
        GuestPasswordPolicyService $guestPasswordPolicy,
        PortalTicketListFilterService $portalTicketListFilter,
        AttachmentDeliveryService $attachmentDelivery,
        ?TicketCategoryService $ticketCategories = null,
        ?\OCA\Ticketcheck\Service\PortalSessionService $portalSessions = null,
        ?\OCA\Ticketcheck\Db\GuestIdentityMapper $guestIdentities = null,
        ?\OCA\Ticketcheck\Service\TicketNotificationDispatcher $notificationDispatcher = null,
        ?\OCA\Ticketcheck\Service\TicketFilesAttachmentService $filesAttachments = null,
        ?\OCA\Ticketcheck\Service\GuestIdentityService $guestIdentityService = null,
        ?\OCA\Ticketcheck\Service\RequestTemplateService $requestTemplates = null,
        ?\OCA\Ticketcheck\Service\LocaleFormatService $localeFormatSvc = null,
        private readonly ?\OCA\Ticketcheck\Service\CommentAttachmentUploadService $commentAttachmentUploads = null,
        ?OutboundMailBudgetService $outboundMailBudget = null,
    ) {
        $this->outboundMailBudget = $outboundMailBudget;
        $this->localeFormat = $localeFormatSvc;
        $this->requestTemplates = $requestTemplates;
        $this->notificationDispatcher = $notificationDispatcher;
        $this->filesAttachments = $filesAttachments;
        $this->guestIdentityService = $guestIdentityService;
        $this->portalSessions = $portalSessions;
        $this->guestIdentities = $guestIdentities;
        parent::__construct($appName, $request);
        $this->ticketService = $ticketService;
        $this->permissionService = $permissionService;
        $this->projectService = $projectService;
        $this->ticketMapper = $ticketMapper;
        $this->kbArticleMapper = $kbArticleMapper;
        $this->attachmentMapper = $attachmentMapper;
        $this->urlGenerator = $urlGenerator;
        $this->userSession = $userSession;
        $this->groupManager = $groupManager;
        $this->userManager = $userManager;
        $this->themesService = $themesService;
        $this->session = $session;
        $this->emailPreferences = $emailPreferences;
        $this->safeFilenameService = $safeFilenameService;
        $this->config = $config;
        $this->l10nFactory = $l10nFactory;
        $this->htmlSanitizerService = $htmlSanitizerService;
        $this->mailer = $mailer;
        $this->logger = $logger;
        $this->guestLayoutParamsProvider = $guestLayoutParamsProvider;
        $this->surveyService = $surveyService;
        $this->ticketLinkService = $ticketLinkService;
        $this->attachmentUploadService = $attachmentUploadService;
        $this->navigationContext = $navigationContext;
        $this->portalPageService = $portalPageService;
        $this->guestPasswordPolicy = $guestPasswordPolicy;
        $this->portalTicketListFilter = $portalTicketListFilter;
        $this->attachmentDelivery = $attachmentDelivery;
        $this->ticketCategories = $ticketCategories;
    }

    /**
     * Dynamic ticket-category template params — `categories` as
     * `[{key,label}]` option pairs plus `categoryLabelMap` for rendering
     * stored keys. Filters pass $includeDisabled so historic tickets stay
     * filterable. Falls back to the static enum when the service is not
     * wired (manual construction in tests).
     *
     * @return array{categories: list<array{key:string,label:string,enabled?:bool}>, categoryLabelMap: array<string,string>}
     */
    private function categoryTemplateParams(bool $includeDisabled = false): array
    {
        if ($this->ticketCategories !== null) {
            // Portal language explicitly: guests render in their persisted
            // switcher language, not the instance default (Lens 5).
            $locale = $this->portalL10n()->getLanguageCode();
            return [
                'categories' => $this->ticketCategories->options($locale !== '' ? $locale : null, $includeDisabled),
                'categoryLabelMap' => $this->ticketCategories->labelMap($locale !== '' ? $locale : null),
            ];
        }
        $l = $this->portalL10n();
        $keys = Ticket::getCategories();
        $map = [];
        foreach ($keys as $key) {
            $map[$key] = $l->t('category_' . $key);
        }
        return [
            'categories' => array_map(
                static fn (string $k): array => ['key' => $k, 'label' => $map[$k]],
                $keys
            ),
            'categoryLabelMap' => $map,
        ];
    }

    /**
     * Render a guest portal page through the single canonical path.
     *
     * Wraps {@see GuestPortalPageService::render()} so every guest GET goes
     * through the same merge of layout params (theme, GDPR ack), shell
     * context (navigation, requesttoken, …) and page-specific body params.
     *
     * @param array<string,mixed> $bodyParams
     * @param array<string,mixed> $scopeContext
     */
    private function renderPortalPage(
        string $template,
        string $pageId,
        array $bodyParams = [],
        string $pageTitle = '',
        string $pageHelp = '',
        array $scopeContext = [],
    ): TemplateResponse {
        $kbEnabled = $this->config->getAppValue('ticketcheck', 'kb_enabled', 'yes') === 'yes';
        $kbPortalEnabled = $this->config->getAppValue('ticketcheck', 'kb_portal_enabled', 'yes') === 'yes';
        $bodyParams += [
            'kbEnabled' => $kbEnabled,
            'kbPortalEnabled' => $kbPortalEnabled,
        ];
        // SECURITY: guest CSP + nonce are applied once by CSPMiddleware
        // (scoped to /apps/ticketcheck). Do not call configureCSPWithNonce
        // here — a second nonce would desync NC core's layout meta from scripts.
        return $this->portalPageService->render(
            $template,
            $pageId,
            $bodyParams,
            $pageTitle,
            $pageHelp,
            $scopeContext,
        );
    }

    /**
     * Portal index (show tickets)
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse
    {
        // SECURITY: Guests only see tickets they may open (project + authz),
        // never other customers' titles in a shared project list.
        if ($this->isPortalScopedActor()) {
            $tickets = $this->loadGuestVisibleTickets();
            $projects = $this->buildAccessiblePortalProjects();
        } else {
            // #31: "Your tickets" is the user's own requester-scope list for
            // EVERY NC-managed actor — requesters already take this path via
            // isPortalScopedActor; dual-role and pure staff previously landed
            // here and saw a mislabeled team queue (other people's tickets
            // shown, their own requests in foreign projects missing).
            // findByCreatorOrEmail scopes candidates to own tickets, so no
            // staff visibility can leak in. Team queues live at /tickets
            // and /projects.
            $tickets = $this->loadRequesterVisibleTickets();
            $projects = $this->projectsForTickets($tickets);
        }

        // Canonical status summary (sidebar `open` = not done; KPI buckets).
        $stats = $this->buildPortalStatusStats($tickets);

        // Build creator names per ticket (actual creator, not viewer)
        $creatorNames = [];
        foreach ($tickets as $t) {
            $creatorName = '';
            if ($t->getCreatedByGuest()) {
                // Guest created: use customer name
                $creatorName = $t->getCustomerName();
            } else {
                // Staff or registered user: resolve display name from user id
                $creatorId = $t->getCreatedBy();
                if ($creatorId) {
                    $user = $this->userManager->get($creatorId);
                    if ($user) {
                        $creatorName = $user->getDisplayName();
                    } else {
                        $creatorName = $creatorId;
                    }
                } else {
                    // Fallback to customer name if no creator id present
                    $creatorName = $t->getCustomerName();
                }
            }
            $creatorNames[$t->getId()] = $creatorName ?: 'Unknown';
        }

        return $this->renderPortalPage(
            'portal/index',
            'portal-home',
            [
                'tickets' => $tickets,
                'projects' => $projects,
                'stats' => $stats,
                ...$this->categoryTemplateParams(true),
                'userName' => $this->permissionService->getCurrentUserDisplayName(),
                'creatorNames' => $creatorNames,
            ],
        );
    }

    /**
     * Show my tickets
     *
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function myTickets(): TemplateResponse
    {
        // Guests: same visibility as the support dashboard (project-scoped tickets).
        // Email-only lists looked empty while the dashboard showed project tickets —
        // that mismatch was confusing and contradicted the portal security model.
        if ($this->isPortalScopedActor()) {
            $tickets = $this->loadGuestVisibleTickets();
        } else {
            $userEmail = (string)($this->permissionService->getCurrentUserEmail() ?? '');
            $tickets = $this->ticketMapper->findByCustomerEmail($userEmail, self::PORTAL_TICKET_LIST_LIMIT);
        }
        $filterBaseUrl = $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.myTickets');

        return $this->renderPortalPage(
            'portal/my-tickets',
            'portal-tickets',
            $this->buildPortalTicketListTemplateParams($tickets, null, $filterBaseUrl),
        );
    }

    /**
     * Show tickets for a specific project
     *
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function projectTickets(int $projectId): TemplateResponse
    {
        $l = $this->portalL10n();
        $userId = (string)($this->permissionService->getCurrentUserId() ?? '');
        // Verify user has access to this project. Guests keep the shipped
        // canAccessProject rule; uid actors may also reach a project they
        // can submit into (requester intake, FM-06) — the list below stays
        // self-scoped either way.
        $hasProjectAccess = $this->permissionService->isGuest()
            ? $this->permissionService->canAccessProject($projectId)
            : ($this->permissionService->canAccessProject($projectId)
                || $this->permissionService->requesterIntakeAccessForUid($userId, $projectId));
        if (!$hasProjectAccess) {
            return $this->renderPortalPage(
                'portal/error',
                'error',
                ['message' => $l->t('no_project_access')],
            );
        }

        // Get project details
        $project = $this->projectService->getProject($projectId);
        if (!$project) {
            return $this->renderPortalPage(
                'portal/error',
                'error',
                ['message' => $l->t('project_not_found')],
            );
        }

        // Get tickets for this specific project (guests: all project tickets they can access)
        if ($this->isPortalScopedActor()) {
            $tickets = array_values(array_filter(
                $this->loadGuestVisibleTickets(),
                static function ($ticket) use ($projectId) {
                    return (int)$ticket->getProjectId() === $projectId;
                }
            ));
        } elseif ($userId !== '' && $this->permissionService->isRequesterGroupMember($userId)) {
            // Dual-role staff on an intake project: only their own
            // requester-scoped tickets — never the project queue (FM-06 AC-2).
            $userEmail = (string)($this->permissionService->getCurrentUserEmail() ?? '');
            $candidates = $this->ticketMapper->findByCreatorOrEmail(
                $userId,
                $userEmail,
                self::PORTAL_TICKET_LIST_LIMIT * 2
            );
            $tickets = array_values(array_filter($candidates, function ($ticket) use ($projectId, $userId): bool {
                return (int)$ticket->getProjectId() === $projectId
                    && $this->permissionService->isRequesterScopedTicket($ticket, $userId);
            }));
            if (count($tickets) > self::PORTAL_TICKET_LIST_LIMIT) {
                $tickets = array_slice($tickets, 0, self::PORTAL_TICKET_LIST_LIMIT);
            }
        } else {
            $userEmail = (string)($this->permissionService->getCurrentUserEmail() ?? '');
            $allUserTickets = $this->ticketMapper->findByCustomerEmail($userEmail, self::PORTAL_TICKET_LIST_LIMIT);
            $tickets = array_values(array_filter($allUserTickets, static function ($ticket) use ($projectId) {
                return (int)$ticket->getProjectId() === $projectId;
            }));
        }

        // Canonical status summary for this project (sidebar `open` = not done).
        $stats = $this->buildPortalStatusStats($tickets);

        $filterBaseUrl = $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.projectTickets', ['projectId' => $projectId]);
        $listParams = $this->buildPortalTicketListTemplateParams($tickets, $projectId, $filterBaseUrl);

        return $this->renderPortalPage(
            'portal/my-tickets',
            'portal-tickets',
            array_merge($listParams, [
                'project' => $project,
                'projectId' => $projectId,
                'stats' => $stats,
            ]),
            scopeContext: [
                'projectName' => (string)($project['name'] ?? ''),
            ],
        );
    }

    /**
     * Show create ticket form
     *
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function createTicket(): TemplateResponse|RedirectResponse
    {
        // Staff reaching the guest-only portal create form get sent to the
        // staff create-ticket view instead of a guest template dead end.
        // Requester-group members (incl. dual-role staff per D-R22) use the
        // portal create path for their own requests.
        if (!$this->canUsePortalCreate()) {
            return new RedirectResponse(
                $this->urlGenerator->linkToRoute('ticketcheck.ticket.create')
            );
        }
        // Check rate limit (same unified ceiling as create/reply/attach POSTs)
        $userId = (string)($this->permissionService->getCurrentUserId() ?? '');
        $since = new \DateTime('-1 day');
        $recentCount = $this->ticketService->countRecentPortalActionsByUser($userId, $since);

        if (!$this->permissionService->checkRateLimit($recentCount)) {
            $l = $this->portalL10n();
            return $this->renderPortalPage(
                'portal/rate-limit',
                'rate-limit',
                ['limit' => 50],
                $l->t('please_slow_down'),
                $l->t('too_many_requests'),
            );
        }

        $accessibleProjectIds = $this->permissionService->getAccessibleProjectIds();
        $hasAccessibleProjects = $accessibleProjectIds !== null && $accessibleProjectIds !== [];

        $isGuestActor = $this->permissionService->isGuest();
        try {
            if ($isGuestActor) {
                $projects = $this->navigationContext->getActiveAccessibleProjectsForGuest();
            } else {
                // Internal requesters (and dual-role staff, D-R22): projects
                // they may submit into — intake-enabled ∪ NH-05 grants.
                $projects = [];
                foreach ($this->permissionService->getRequesterSubmittableProjectIds($userId) as $submittableId) {
                    $submittableProject = $this->projectService->getProject((int)$submittableId);
                    if ($submittableProject !== null
                        && (int)($submittableProject['active'] ?? 0) === 1) {
                        $projects[] = $submittableProject;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to load accessible projects for portal create-ticket', [
                'exception' => $e,
            ]);
            $projects = [];
        }

        $hasActiveProjects = $projects !== [];
        // FM-22 (#22): requester-scope creates require a project only when
        // the admin toggle is on; toggle off keeps D-R09/D-03 byte-identical
        // (general-request option stays legal). The guest gate is unchanged.
        $requesterRequireProject = !$isGuestActor && $this->permissionService->requesterProjectRequired();
        $canCreateTicket = $isGuestActor
            ? ($this->navigationContext->canGuestCreateTicket() && $hasActiveProjects)
            : (!$requesterRequireProject || $hasActiveProjects);
        $l = $this->portalL10n();

        // Request templates (FM-06): delivered ONLY for the exact
        // projects already in the picker above (guest-granted ∪
        // intake-submittable, active only). Mode `none` (no projects)
        // yields an empty payload — NN-02 exposure rule.
        $requestTemplatesByProject = [];
        if ($this->requestTemplates !== null && $projects !== []) {
            try {
                $templateProjectIds = [];
                foreach ($projects as $templateProject) {
                    if ((int)($templateProject['active'] ?? 0) === 1) {
                        $templateProjectIds[] = (int)$templateProject['id'];
                    }
                }
                $requestTemplatesByProject = $this->requestTemplates->listForSubmittableProjects($templateProjectIds);
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to load request templates for portal create', ['exception' => $e]);
                $requestTemplatesByProject = [];
            }
        }

        $defaultProjectId = null;
        $activeProjectRows = array_values(array_filter($projects, static function (array $project): bool {
            return !isset($project['active']) || (int)$project['active'] !== 0;
        }));
        if (count($activeProjectRows) === 1) {
            $defaultProjectId = (int)$activeProjectRows[0]['id'];
        }

        return $this->renderPortalPage(
            'portal/create-ticket',
            'portal-create',
            [
                'priorities' => Ticket::getPriorities(),
                ...$this->categoryTemplateParams(),
                'projects' => $projects,
                'defaultProjectId' => $defaultProjectId,
                'isGuestActor' => $isGuestActor,
                'requesterRequireProject' => $requesterRequireProject,
                'hasAccessibleProjects' => $hasAccessibleProjects,
                'hasActiveProjects' => $hasActiveProjects,
                'canCreateTicket' => $canCreateTicket,
                'canAttachFromFiles' => $canCreateTicket && $this->filesAttachments !== null && $this->permissionService->canUsePortalFilesPicker(),
                'requestTemplatesByProject' => $requestTemplatesByProject,
            ],
            $l->t('create_new_ticket'),
            $l->t('portal_create_lead'),
        );
    }

    /**
     * Store new ticket
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function storeTicket(): JSONResponse
    {
        try {
            $l = $this->portalL10n();
            $userId = (string)($this->permissionService->getCurrentUserId() ?? '');

            // The portal create endpoint is portal-scope only: a staff POST
            // previously fell through to a generic 400 after ticket validation
            // rejected the missing customer identity — a dead end with no next
            // step. Requester-group members (incl. dual-role staff, D-R22)
            // create through this path with server-set identity fields.
            if (!$this->canUsePortalCreate()) {
                return new JSONResponse([
                    'error' => $l->t('portal_create_guest_accounts_only'),
                ], 403);
            }

            // @phpstan-ignore-next-line — guest-only by the gate above; kept explicit for readability.
            if ($this->permissionService->isGuest() && !$this->navigationContext->canGuestCreateTicket()) {
                return new JSONResponse([
                    'error' => $l->t('guest_no_active_projects_message'),
                ], 403);
            }

            try {
                $attachmentFileIds = $this->filesAttachments !== null
                    ? $this->filesAttachments->parseFileIdsJson($this->request->getParam('attachment_file_ids'))
                    : [];
            } catch (\InvalidArgumentException $e) {
                return new JSONResponse([
                    'error' => $l->t('invalid_parameters'),
                    'error_code' => $e->getMessage() === 'upload_limit_exceeded' ? 'upload_limit_exceeded' : 'invalid_attachment_file_ids',
                    'fields' => ['attachment_file_ids' => $l->t('invalid_parameters')],
                ], 422);
            }
            if ($attachmentFileIds !== []) {
                if (!$this->permissionService->canUsePortalFilesPicker()) {
                    return new JSONResponse([
                        'error' => $l->t('files_attach_requires_account'),
                        'error_code' => 'files_attach_requires_account',
                    ], 403);
                }
                if ($this->filesAttachments === null) {
                    return new JSONResponse([
                        'error' => $l->t('an_error_occurred'),
                        'error_code' => 'files_attach_unavailable',
                    ], 503);
                }
            }

            $title = $this->request->getParam('title');
            $description = $this->request->getParam('description');
            $priority = $this->request->getParam('priority', 'normal');
            $category = $this->request->getParam('category');
            // Explicit boundary check for a clean error — the service
            // enforces the same rule as last line of defense.
            if ($category !== null && $category !== ''
                && $this->ticketCategories !== null
                && !$this->ticketCategories->isEnabledKey(strtolower(trim((string)$category)))) {
                return new JSONResponse([
                    'error' => $l->t('category_invalid'),
                ], 400);
            }
            $projectId = $this->normalizeOptionalPositiveInt($this->request->getParam('project_id'));

            // Validate required fields
            if (empty($title) || trim($title) === '') {
                return new JSONResponse([
                    'error' => $l->t('title_is_required')
                ], 400);
            }

            if (empty($description) || trim($description) === '') {
                return new JSONResponse([
                    'error' => $l->t('description_is_required')
                ], 400);
            }

            if ($projectId === false) {
                return new JSONResponse([
                    'error' => $l->t('invalid_project_id')
                ], 400);
            }

            // When guest has accessible projects, project selection is required (no ticket without a project)
            // @phpstan-ignore-next-line — guest-only by the gate above; kept explicit for readability.
            if ($this->permissionService->isGuest()) {
                $accessibleProjectIds = $this->permissionService->getAccessibleProjectIds();
                if ($accessibleProjectIds !== null && !empty($accessibleProjectIds)) {
                    $normalizedAccessibleProjectIds = array_values(array_filter(array_map(function ($id) {
                        $normalized = $this->normalizeOptionalPositiveInt($id);
                        return $normalized === false || $normalized === null ? null : $normalized;
                    }, $accessibleProjectIds)));
                    $projectIdInt = $projectId;
                    if ($projectIdInt === null || $projectIdInt === 0) {
                        return new JSONResponse([
                            'error' => $l->t('project_required_for_ticket')
                        ], 400);
                    }
                    if (!in_array($projectIdInt, $normalizedAccessibleProjectIds, true)) {
                        return new JSONResponse([
                            'error' => $l->t('no_project_access')
                        ], 403);
                    }
                }
            }

            // Validate project access if project is specified. Actor-split
            // (requester-intake FM-05): guests keep canAccessProject; uid
            // actors must match the active intake/grant submittable set.
            // Evaluated before the inactive-project 409 so closed, inactive
            // and nonexistent projects collapse to the same 403 (no oracle).
            if ($projectId !== null) {
                if ($this->permissionService->isGuest()) {
                    if (!$this->permissionService->canAccessProject($projectId)) {
                        return new JSONResponse([
                            'error' => $l->t('no_project_access')
                        ], 403);
                    }
                } elseif (!in_array($projectId, $this->permissionService->getRequesterSubmittableProjectIds($userId), true)) {
                    return new JSONResponse([
                        'error' => $l->t('no_project_access')
                    ], 403);
                }
            }

            // Block creation for inactive projects
            if ($projectId !== null) {
                try {
                    $project = $this->projectService->getProject($projectId);
                    if ($project && isset($project['active']) && (int)$project['active'] === 0) {
                        return new JSONResponse([
                            'error' => $l->t('project_inactive_no_tickets')
                        ], 409);
                    }
                } catch (\Throwable $e) {
                    // ignore project fetch errors
                }
            }

            // Requester-scope creates may carry a project only when it is in
            // the submittable set (requester-intake FM-05). No project stays
            // the general request (unchanged D-R09). Guests unchanged.
            if (!$this->permissionService->isGuest()) {
                if ($projectId !== null && $projectId > 0) {
                    if (!in_array($projectId, $this->permissionService->getRequesterSubmittableProjectIds($userId), true)) {
                        return new JSONResponse([
                            'error' => $l->t('no_project_access')
                        ], 403);
                    }
                } else {
                    // FM-22 (#22): toggle on — requester-scope creates must
                    // carry a project (same 400 string/shape as the guest
                    // branch). Toggle off: general request as today (D-R09).
                    if ($this->permissionService->requesterProjectRequired()) {
                        return new JSONResponse([
                            'error' => $l->t('project_required_for_ticket')
                        ], 400);
                    }
                    $projectId = null;
                }
            }

            // Create ticket
            $ticketData = [
                'title' => $title,
                'description' => $description,
                'priority' => $priority,
                'category' => $category,
                'project_id' => $projectId,
                'customer_name' => $this->permissionService->getCurrentUserDisplayName(),
                'customer_email' => (string)($this->permissionService->getCurrentUserEmail() ?? ''),
                'created_by_guest' => $this->canUsePortalCreate(),
                // E-15: a requester without an NC e-mail may still file —
                // created_by=<uid> scopes the ticket; empty address = no
                // notifications. Guests keep the strict requirement.
                'allow_missing_customer_email' => !$this->permissionService->isGuest(),
            ];

            $attachmentValidationError = $this->validatePendingAttachmentUploads();
            if ($attachmentValidationError !== null) {
                return $attachmentValidationError;
            }
            $uploadStats = $this->pendingAttachmentUploadStats();
            $pendingAttachmentCount = (int)$uploadStats['count'];
            $stagedFiles = [];
            if ($attachmentFileIds !== []) {
                try {
                    $stagedFiles = $this->filesAttachments->copyBatchToTemp(
                        $userId,
                        $attachmentFileIds,
                        $pendingAttachmentCount,
                        (int)$uploadStats['totalSize']
                    );
                } catch (\InvalidArgumentException $e) {
                    $code = match ($e->getMessage()) {
                        'files_attach_invalid_file_id' => 'invalid_file_id',
                        'files_attach_not_found' => 'file_not_found',
                        'file_too_large' => 'attachment_too_large',
                        'upload_limit_exceeded' => 'upload_limit_exceeded',
                        default => 'invalid_attachment',
                    };
                    return new JSONResponse([
                        'error' => $l->t('invalid_parameters'),
                        'error_code' => $code,
                    ], $code === 'file_not_found' ? 404 : 422);
                }
            }

            // Rate check + create (+ bundled uploads) under one exclusive gate so
            // parallel POSTs cannot exceed the daily ceiling via attachment fan-out.
            $rateLimited = false;
            $uploadedFiles = [];
            $projectDenied = false;
            $projectInactive = false;
            try {
                try {
                    $ticket = $this->ticketService->withGuestActivityGate($userId, function () use ($userId, &$rateLimited, &$projectDenied, &$projectInactive, $ticketData, $pendingAttachmentCount, $stagedFiles, $attachmentFileIds, &$uploadedFiles) {
                    $since = new \DateTime('-24 hours');
                    $recentCount = $this->ticketService->countRecentPortalActionsByUser($userId, $since);
                    $slotsNeeded = 1 + $pendingAttachmentCount + count($attachmentFileIds);
                    if (!$this->permissionService->checkRateLimit($recentCount + $slotsNeeded - 1)) {
                        $rateLimited = true;
                        return null;
                    }

                    // Re-check project access + active under the exclusive gate
                    // (membership revoke / deactivate between outer check and create).
                    $gateProjectId = $ticketData['project_id'] ?? null;
                    if ($gateProjectId !== null && $gateProjectId !== 0) {
                        $gateProjectId = (int) $gateProjectId;
                        if ($this->permissionService->isGuest()) {
                            $accessibleProjectIds = $this->permissionService->getAccessibleProjectIds();
                            if ($accessibleProjectIds !== null && $accessibleProjectIds !== []) {
                                $normalized = [];
                                foreach ($accessibleProjectIds as $id) {
                                    $n = $this->normalizeOptionalPositiveInt($id);
                                    if ($n !== false && $n !== null) {
                                        $normalized[] = $n;
                                    }
                                }
                                if (!in_array($gateProjectId, $normalized, true)) {
                                    $projectDenied = true;
                                    return null;
                                }
                            }
                        }
                        if ($this->permissionService->isGuest()) {
                            if (!$this->permissionService->canAccessProject($gateProjectId)) {
                                $projectDenied = true;
                                return null;
                            }
                        } elseif (!in_array($gateProjectId, $this->permissionService->getRequesterSubmittableProjectIds($userId), true)) {
                            // Authoritative uid re-check under the lock: the
                            // submittable set is active-only, so a mode flip
                            // to closed or a deactivation between GET/POST
                            // denies here (FM-05 point 3).
                            $projectDenied = true;
                            return null;
                        }
                        try {
                            $project = $this->projectService->getProject($gateProjectId);
                            if ($project && isset($project['active']) && (int) $project['active'] === 0) {
                                $projectInactive = true;
                                return null;
                            }
                        } catch (\Throwable $e) {
                            // ignore project fetch errors; createTicket will fail loudly if needed
                        }
                    }

                    // notifyCustomer=false: the created-mail is deferred
                    // until the attachment batch below succeeds — a failed
                    // batch compensation-deletes the ticket and a
                    // confirmation for a deleted row must never escape.
                    $created = $this->ticketService->createTicket($ticketData, false);
                    if ($pendingAttachmentCount > 0 || $stagedFiles !== []) {
                        try {
                            if ($pendingAttachmentCount > 0) {
                                $uploadedFiles = $this->handleMultipleFileUploads(
                                    (int) $created->getId(),
                                    $pendingAttachmentCount
                                );
                            }
                            if ($stagedFiles !== []) {
                                $filesAttachments = $this->filesAttachments->attachBatchToTicket(
                                    (int)$created->getId(),
                                    $stagedFiles,
                                    null,
                                    $this->buildPortalTicketAuthzAssert(),
                                    false,
                                    true
                                );
                                foreach ($filesAttachments as $filesAttachment) {
                                    $uploadedFiles[] = [
                                        'id' => (int)$filesAttachment->getId(),
                                        'fileName' => (string)$filesAttachment->getFileName(),
                                        'fileSize' => (int)$filesAttachment->getFileSize(),
                                    ];
                                }
                            }
                        } catch (\Throwable $e) {
                            // Compensate: never leave an orphan ticket after a failed attach batch
                            // (covers InvalidArgument, ticket_not_found, and Error).
                            $this->compensateUploadedAttachments((int)$created->getId(), $uploadedFiles);
                            try {
                                $this->ticketService->deleteTicket((int) $created->getId());
                            } catch (\Throwable $cleanup) {
                                $this->logger->error('Portal create attach failed; ticket compensation delete failed', [
                                    'ticket_id' => $created->getId(),
                                    'exception' => $cleanup,
                                ]);
                            }
                            throw $e;
                        }
                    }
                        return $created;
                    });
                } finally {
                    $this->cleanupFilesAttachmentStaging($stagedFiles);
                }
            } catch (\InvalidArgumentException $e) {
                if ($e->getMessage() === 'file_upload_failed_try_again') {
                    return new JSONResponse([
                        'error' => $l->t('file_upload_failed_try_again'),
                        'message' => $l->t('file_upload_failed_try_again'),
                    ], 400);
                }
                // Workflow-lock contention is the only InvalidArgumentException
                // that may become 429. Validation/authorization failures raised
                // by the create or attachment action must not be misreported as
                // rate limiting.
                if (!TicketWorkflowLock::isContention($e)) {
                    throw $e;
                }
                return new JSONResponse([
                    'error' => $l->t('too_many_requests'),
                ], 429);
            }

            if ($projectDenied) {
                return new JSONResponse([
                    'error' => $l->t('no_project_access')
                ], 403);
            }
            if ($projectInactive) {
                return new JSONResponse([
                    'error' => $l->t('project_inactive_no_tickets')
                ], 409);
            }

            if ($rateLimited || $ticket === null) {
                return new JSONResponse([
                    'error' => $l->t('rate_limit_50_per_day')
                ], 429);
            }

            // Customer mail fans out service-side through the shared
            // dispatcher — soft-fail by contract (MH-10/US-07 parity).
            try {
                $this->notificationDispatcher?->ticketCreatedFromCurrentActor($ticket);
            } catch (\Throwable $e) {
                $this->logger->warning('Portal ticket created mail dispatch failed', ['exception' => $e]);
            }

            return new JSONResponse([
                'success' => true,
                'ticket' => $ticket,
                'uploaded_files' => $uploadedFiles,
                'redirect' => $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.viewTicket', ['id' => $ticket->getId()])
            ]);
        } catch (\Throwable $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'error' => $this->portalL10n()->t('too_many_requests'),
                    'message' => $this->portalL10n()->t('too_many_requests'),
                ], 429);
            }
            $this->logger->error('Portal store ticket failed', ['exception' => $e]);
            if ($this->isUniformTicketNotFound($e)) {
                return new JSONResponse([
                    'error' => $this->portalL10n()->t('ticket_not_found'),
                    'message' => $this->portalL10n()->t('ticket_not_found'),
                ], 404);
            }
            return new JSONResponse([
                'error' => $this->portalL10n()->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Handle multiple file uploads during ticket creation.
     * Fails closed when any pending file does not persist.
     * Partial successes in this request are compensated before the exception
     * propagates (defense in depth alongside create-ticket delete compensation).
     *
     * @param int $expectedCount
     * @return list<array{id: int, fileName: string, fileSize: int}>
     */
    private function handleMultipleFileUploads(int $ticketId, int $expectedCount): array
    {
        $uploadedFiles = [];
        $files = $_FILES['attachments'];

        if (!is_array($files['name'] ?? null)) {
            throw new \InvalidArgumentException('file_upload_failed_try_again');
        }

        try {
            $fileCount = count($files['name']);
            for ($i = 0; $i < $fileCount; $i++) {
                if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                try {
                    $fileData = [
                        'name' => $files['name'][$i],
                        'type' => $files['type'][$i],
                        'tmp_name' => $files['tmp_name'][$i],
                        'error' => $files['error'][$i],
                        'size' => $files['size'][$i]
                    ];

                    $result = $this->processSingleFileUpload($ticketId, $fileData);
                    if (($result['success'] ?? false) !== true || !isset($result['attachment'])) {
                        throw new \InvalidArgumentException('file_upload_failed_try_again');
                    }
                    $uploadedFiles[] = $result['attachment'];
                } catch (\InvalidArgumentException $e) {
                    throw $e;
                } catch (\Exception $e) {
                    if ($this->isUniformTicketNotFound($e)) {
                        throw $e;
                    }
                    $this->logger->warning('Portal file upload failed', [
                        'file' => $files['name'][$i] ?? 'unknown',
                        'exception' => $e
                    ]);
                    throw new \InvalidArgumentException('file_upload_failed_try_again', 0, $e);
                }
            }

            if (count($uploadedFiles) < $expectedCount) {
                throw new \InvalidArgumentException('file_upload_failed_try_again');
            }

            return $uploadedFiles;
        } catch (\Throwable $e) {
            $this->compensateUploadedAttachments($ticketId, $uploadedFiles);
            throw $e;
        }
    }

    /**
     * Best-effort delete of attachments created in the current request batch.
     *
     * @param list<array{id?: int, fileName?: string, fileSize?: int|string}> $uploadedFiles
     */
    private function compensateUploadedAttachments(int $ticketId, array $uploadedFiles): void
    {
        foreach ($uploadedFiles as $file) {
            $attachmentId = (int) ($file['id'] ?? 0);
            if ($attachmentId <= 0) {
                continue;
            }
            try {
                // Merge-safe: row may already live on the survivor.
                $this->ticketService->deleteAttachmentWherever($attachmentId);
            } catch (\Throwable $cleanup) {
                $this->logger->error('Portal attachment batch compensation delete failed', [
                    'ticket_id' => $ticketId,
                    'attachment_id' => $attachmentId,
                    'exception' => $cleanup,
                ]);
            }
        }
    }

    private function validatePendingAttachmentUploads(): ?JSONResponse
    {
        if (!isset($_FILES['attachments']) || !is_array($_FILES['attachments']['name'] ?? null)) {
            return null;
        }

        $validation = $this->attachmentUploadService->validateUploadedFilesBatch($_FILES['attachments']);
        if ($validation['success'] === true) {
            return null;
        }

        $message = (string)($validation['message'] ?? $this->portalL10n()->t('upload_limit_exceeded'));
        return new JSONResponse([
            'success' => false,
            'error' => $message,
            'message' => $message,
        ], 400);
    }

    /**
     * Count files already validated for this request (0 when none / invalid batch rejected earlier).
     */
    private function countPendingAttachmentUploads(): int
    {
        if (!isset($_FILES['attachments']) || !is_array($_FILES['attachments']['name'] ?? null)) {
            return 0;
        }

        $validation = $this->attachmentUploadService->validateUploadedFilesBatch($_FILES['attachments']);
        if (($validation['success'] ?? false) !== true) {
            return 0;
        }

        return max(0, (int) ($validation['fileCount'] ?? 0));
    }


    /**
     * Count + byte total for the already validated device-upload batch.
     *
     * @return array{count:int,totalSize:int}
     */
    private function pendingAttachmentUploadStats(): array
    {
        if (!isset($_FILES['attachments']) || !is_array($_FILES['attachments']['name'] ?? null)) {
            return ['count' => 0, 'totalSize' => 0];
        }
        $validation = $this->attachmentUploadService->validateUploadedFilesBatch($_FILES['attachments']);
        if (($validation['success'] ?? false) !== true) {
            return ['count' => 0, 'totalSize' => 0];
        }
        return [
            'count' => max(0, (int)($validation['fileCount'] ?? 0)),
            'totalSize' => max(0, (int)($validation['totalSize'] ?? 0)),
        ];
    }

    /** @param list<array{tmpPath:string}> $staged */
    private function cleanupFilesAttachmentStaging(array $staged): void
    {
        foreach ($staged as $item) {
            $tmp = (string)($item['tmpPath'] ?? '');
            if ($tmp !== '' && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Process a single file upload (extracted from uploadAttachment method)
     *
     * @param int $ticketId
     * @param array $fileData
     * @return array
     */
    /**
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $fileData
     * @return array{success: bool, message?: string, attachment?: array{id: int, fileName: string, fileSize: int}}
     */
    private function processSingleFileUpload(int $ticketId, array $fileData): array
    {
        $l = $this->portalL10n();
        try {
            $validation = $this->validateGuestUploadedFile($fileData);
            if ($validation['success'] !== true) {
                return $validation;
            }
            $mimeType = (string)($validation['mimeType'] ?? '');
            $originalName = (string)($validation['originalName'] ?? '');
            if ($mimeType === '' || $originalName === '') {
                return ['success' => false, 'message' => $l->t('file_validation_failed')];
            }

            $attachment = $this->ticketService->addAttachmentFromUploadedFile(
                $ticketId,
                (string)$fileData['tmp_name'],
                $originalName,
                (int)$fileData['size'],
                $mimeType,
                null,
                true,
                $this->buildPortalTicketAuthzAssert(),
                true
            );

            return [
                'success' => true,
                'attachment' => [
                    'id' => $attachment->getId(),
                    'fileName' => $attachment->getFileName(),
                    'fileSize' => $attachment->getFileSize(),
                ]
            ];
        } catch (\Exception $e) {
            if ($this->isUniformTicketNotFound($e)) {
                throw $e;
            }
            if (TicketWorkflowLock::isContention($e)) {
                return [
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ];
            }
            return [
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ];
        }
    }

    /**
     * View ticket
     *
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function viewTicket(int $id): TemplateResponse|RedirectResponse
    {
        try {
            $ticket = $this->ticketMapper->find($id);

            // SECURITY: Do NOT disclose ticket existence to unauthorised
            // guests. `ticket_not_found` is returned both for missing rows
            // (catch below) and for rows the caller cannot see, so an
            // attacker cannot enumerate ticket ids.
            if (!$this->permissionService->canPortalViewTicket($ticket)) {
                $l = $this->portalL10n();
                $denied = $this->renderPortalPage(
                    'portal/error',
                    'error',
                    ['message' => $l->t('ticket_not_found')],
                );
                // Anti-enumeration stays: identical status+body to a missing row.
                $denied->setStatus(Http::STATUS_NOT_FOUND);
                return $denied;
            }

            // After merge, conversation lives on the survivor — follow it when allowed.
            if ($ticket->getMergedIntoId() !== null) {
                try {
                    $survivor = $this->ticketService->getActiveTicket($id);
                } catch (\Throwable $e) {
                    $this->logger->error('Portal merged ticket survivor lookup failed', [
                        'ticket_id' => $id,
                        'exception' => $e,
                    ]);
                    $l = $this->portalL10n();
                    return $this->renderPortalPage(
                        'portal/error',
                        'error',
                        ['message' => $l->t('an_error_occurred')],
                    );
                }
                $survivorId = (int) $survivor->getId();
                if ($survivorId !== $id
                    && $this->permissionService->canPortalViewTicket($survivor)) {
                    return new RedirectResponse(
                        $this->urlGenerator->linkToRoute(
                            'ticketcheck.customerPortal.viewTicket',
                            ['id' => $survivorId]
                        )
                    );
                }
            }

            // Get comments (excluding internal notes for guests)
            $comments = $this->ticketService->getComments($id, false);

            // Get ticket-level attachments (not linked to specific comments)
            $ticketAttachments = $this->attachmentMapper->findByTicketId($id);
            $attachments = array_filter($ticketAttachments, function ($attachment) {
                return $attachment->getCommentId() === null;
            });

            // Get comment-level attachments for each comment
            $commentsWithAttachments = [];
            foreach ($comments as $comment) {
                $commentAttachments = $this->attachmentMapper->findByCommentId($comment->getId());
                $commentsWithAttachments[] = [
                    'comment' => $comment,
                    'attachments' => $commentAttachments,
                    'authorName' => $this->resolveCommentAuthorDisplayName($comment),
                ];
            }

            // Get assigned user display name if assigned
            $assignedUserName = null;
            if ($ticket->getAssignedTo()) {
                $assignedUser = $this->userManager->get($ticket->getAssignedTo());
                if ($assignedUser) {
                    $assignedUserName = $assignedUser->getDisplayName();
                    // Fallback to UID if display name is empty
                    if (empty($assignedUserName) || trim($assignedUserName) === '') {
                        $assignedUserName = $ticket->getAssignedTo();
                    }
                }
            }

            // Get creator name
            $creatorName = '';
            if ($ticket->getCreatedByGuest()) {
                // Guest created: use customer name
                $creatorName = $ticket->getCustomerName();
            } else {
                // Staff or registered user: resolve display name from user id
                $creatorId = $ticket->getCreatedBy();
                if ($creatorId) {
                    $user = $this->userManager->get($creatorId);
                    if ($user) {
                        $creatorName = $user->getDisplayName();
                        // Fallback to UID if display name is empty
                        if (empty($creatorName) || trim($creatorName) === '') {
                            $creatorName = $creatorId;
                        }
                    } else {
                        $creatorName = $creatorId;
                    }
                } else {
                    // Fallback to customer name if no creator id present
                    $creatorName = $ticket->getCustomerName();
                }
            }
            if (empty($creatorName) || trim($creatorName) === '') {
                $creatorName = 'Unknown';
            }

            $survey = $this->surveyService->getSurveyByTicket($id);
            $showSurveyForm = $ticket->getStatus() === Ticket::STATUS_DONE && $survey === null;
            $showReplyForm = $ticket->isOpen();
            $links = $this->ticketLinkService->getLinksForTicket($id);

            // Project for display (template expects projects array)
            $projects = [];
            if ($ticket->getProjectId()) {
                $project = $this->projectService->getProject($ticket->getProjectId());
                if ($project) {
                    $projects[] = $project;
                }
            }

            $l = $this->portalL10n();
            $projectName = '';
            if ($projects !== []) {
                $projectName = (string)($projects[0]['name'] ?? '');
            }
            $scopeContext = [
                'scopeTicketRef' => $l->t('ticket_number', [$ticket->getTicketNumber()]),
            ];
            if ($projectName !== '') {
                $scopeContext['projectName'] = $projectName;
            }

            return $this->renderPortalPage(
                'portal/ticket-detail',
                'portal-ticket-detail',
                [
                    'ticket' => $ticket,
                    ...$this->categoryTemplateParams(true),
                    'survey' => $survey,
                    'links' => $links,
                    'showSurveyForm' => $showSurveyForm,
                    'showReplyForm' => $showReplyForm,
                    'canAttachFromFiles' => $showReplyForm && $this->filesAttachments !== null && $this->permissionService->canUsePortalFilesPicker(),
                    'comments' => $comments,
                    'commentsWithAttachments' => $commentsWithAttachments,
                    'attachments' => $attachments,
                    'assignedUserName' => $assignedUserName,
                    'creatorName' => $creatorName,
                    'projects' => $projects,
                    'projectName' => $projectName,
                ],
                $ticket->getTitle(),
                '',
                scopeContext: $scopeContext,
            );
        } catch (\Exception $e) {
            $l = $this->portalL10n();
            $this->logger->warning('Portal viewTicket failed', ['exception' => $e]);
            $notFound = $this->renderPortalPage(
                'portal/error',
                'error',
                ['message' => $l->t('ticket_not_found')],
            );
            $notFound->setStatus(Http::STATUS_NOT_FOUND);
            return $notFound;
        }
    }

    /**
     * Submit satisfaction survey for a ticket
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function submitSurvey(int $id): JSONResponse
    {
        $l = $this->portalL10n();
        try {
            $ticket = $this->ticketMapper->find($id);

            // SECURITY: authorise FIRST so we can return a uniform 404 for
            // "missing or inaccessible" tickets. Otherwise the difference
            // between 400 (wrong status) and 403 (no permission) would let
            // an attacker enumerate ticket ids belonging to other guests.
            // CSAT is portal-only: staff must not pollute ratings. Internal
            // requesters rate like customers (spec E-24); dual-role staff may
            // rate only their own requester-scoped tickets (D-R10).
            if (!$this->isCustomerSideSurveyActor($ticket)
                || !$this->permissionService->canPortalViewTicket($ticket)) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }

            // Surveys must land on the survivor (same hop as replies).
            try {
                $active = $this->ticketService->getActiveTicket($id);
            } catch (\Throwable $e) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            if (!$this->permissionService->canPortalViewTicket($active)) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            $ticket = $active;
            $activeId = (int) $ticket->getId();

            if ($ticket->getStatus() !== Ticket::STATUS_DONE) {
                return new JSONResponse([
                    'error' => $l->t('satisfaction_survey_only_when_done'),
                ], 400);
            }

            $rating = (int) $this->request->getParam('rating', 0);
            $comment = trim((string) ($this->request->getParam('comment') ?? ''));

            $this->surveyService->submitSurvey(
                $activeId,
                $rating,
                $comment === '' ? null : $comment,
                function (\OCA\Ticketcheck\Db\Ticket $fresh): void {
                    // Uniform 404 for missing/inaccessible (no enumeration via 403).
                    if (!$this->isCustomerSideSurveyActor($fresh)
                        || !$this->permissionService->canPortalViewTicket($fresh)) {
                        throw new \InvalidArgumentException('ticket_not_found');
                    }
                }
            );

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('satisfaction_survey_thanks'),
            ]);
        } catch (\InvalidArgumentException $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'error' => $l->t('too_many_requests'),
                ], 429);
            }
            $key = $e->getMessage();
            if ($key === 'ticket_not_found') {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            return new JSONResponse([
                'error' => $this->translateSurveyExceptionKey($l, $key),
            ], 400);
        } catch (DoesNotExistException $e) {
            return new JSONResponse([
                'error' => $l->t('ticket_not_found'),
            ], 404);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'error' => $l->t('too_many_requests'),
                ], 429);
            }
            $this->logger->error('Portal submit survey failed', ['exception' => $e]);
            return new JSONResponse([
                'error' => $l->t('an_error_occurred'),
            ], 400);
        }
    }

    /**
     * Map SurveyService InvalidArgumentException keys to translated strings.
     */
    private function translateSurveyExceptionKey(\OCP\IL10N $l, string $message): string
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $message) === 1) {
            return $l->t($message);
        }

        return $l->t('an_error_occurred');
    }

    /**
     * Get ticket links for portal (guests can view linked tickets they have access to)
     */
    #[PublicPage]
    #[NoAdminRequired]
    public function getTicketLinks(int $id): JSONResponse
    {
        $l = $this->portalL10n();
        try {
            $ticket = $this->ticketMapper->find($id);
            // SECURITY: collapse "missing" and "inaccessible" into a single
            // 404 to prevent ticket-id enumeration by unauthorised guests.
            if (!$this->permissionService->canPortalViewTicket($ticket)) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            try {
                $active = $this->ticketService->getActiveTicket($id);
            } catch (\Throwable $e) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            if (!$this->permissionService->canPortalViewTicket($active)) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            $links = $this->ticketLinkService->getLinksForTicket((int) $active->getId());
            return new JSONResponse(['links' => $links]);
        } catch (DoesNotExistException $e) {
            return new JSONResponse([
                'error' => $l->t('ticket_not_found'),
            ], 404);
        } catch (\Exception $e) {
            $this->logger->error('Get ticket links failed', ['exception' => $e]);
            return new JSONResponse([
                'error' => $l->t('an_error_occurred'),
            ], 400);
        }
    }

    /**
     * Add reply to ticket (guest portal — sole comment endpoint; route: POST /portal/tickets/{id}/reply).
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function addReply(int $id): JSONResponse
    {
        $l = $this->portalL10n();
        try {
            $comment = $this->request->getParam('comment');

            // Validate comment is not empty
            if (empty($comment) || trim($comment) === '') {
                return new JSONResponse([
                    'error' => $l->t('comment_required')
                ], 400);
            }

            $ticket = $this->ticketMapper->find($id);

            // SECURITY: uniform 404 so missing vs forbidden ticket ids look
            // identical to unauthorised callers and cannot be enumerated.
            if (!$this->permissionService->canPortalViewTicket($ticket)) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found')
                ], 404);
            }

            // Replies must land on the survivor after authz on that ticket.
            try {
                $active = $this->ticketService->getActiveTicket($id);
            } catch (\Throwable $e) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            if (!$this->permissionService->canPortalViewTicket($active)) {
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            $ticket = $active;
            $activeId = (int) $ticket->getId();

            $attachmentFileIds = [];
            try {
                $attachmentFileIds = $this->filesAttachments !== null
                    ? $this->filesAttachments->parseFileIdsJson($this->request->getParam('attachment_file_ids'))
                    : [];
            } catch (\InvalidArgumentException $e) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('invalid_parameters'),
                    'error_code' => $e->getMessage() === 'upload_limit_exceeded' ? 'upload_limit_exceeded' : 'invalid_attachment_file_ids',
                    'fields' => ['attachment_file_ids' => $l->t('invalid_parameters')],
                ], 422);
            }
            if ($attachmentFileIds !== []) {
                // Never silently ignore the field and never perform a Files lookup
                // for passwordless identities, contained guests, or non-requesters.
                if (!$this->permissionService->canUsePortalFilesPicker()) {
                    return new JSONResponse([
                        'success' => false,
                        'error' => $l->t('files_attach_requires_account'),
                        'error_code' => 'files_attach_requires_account',
                    ], 403);
                }
                if ($this->filesAttachments === null) {
                    return new JSONResponse([
                        'success' => false,
                        'error' => $l->t('an_error_occurred'),
                        'error_code' => 'files_attach_unavailable',
                    ], 503);
                }
            }

            if (!$this->ticketService->isTicketOpenForWorkflow($ticket)) {
                return new JSONResponse([
                    'error' => $l->t('portal_ticket_closed_no_reply'),
                ], 403);
            }

            $attachmentValidationError = $this->validatePendingAttachmentUploads();
            if ($attachmentValidationError !== null) {
                return $attachmentValidationError;
            }
            $uploadStats = $this->pendingAttachmentUploadStats();
            $pendingAttachmentCount = (int)$uploadStats['count'];

            $stagedFiles = [];
            if ($attachmentFileIds !== []) {
                $uid = (string)($this->userSession->getUser()?->getUID() ?? '');
                try {
                    $stagedFiles = $this->filesAttachments->copyBatchToTemp(
                        $uid,
                        $attachmentFileIds,
                        $pendingAttachmentCount,
                        (int)$uploadStats['totalSize']
                    );
                } catch (\InvalidArgumentException $e) {
                    $code = match ($e->getMessage()) {
                        'files_attach_invalid_file_id' => 'invalid_file_id',
                        'files_attach_not_found' => 'file_not_found',
                        'file_too_large' => 'attachment_too_large',
                        'upload_limit_exceeded' => 'upload_limit_exceeded',
                        default => 'invalid_attachment',
                    };
                    return new JSONResponse([
                        'success' => false,
                        'error' => $l->t('invalid_parameters'),
                        'error_code' => $code,
                    ], $code === 'file_not_found' ? 404 : 422);
                }
            }

            $uploadedFiles = [];
            try {
                $commentOrLimit = $this->runGuestPortalActionWithRateLimit(
                    $l,
                    function () use ($activeId, $comment, $pendingAttachmentCount, $stagedFiles, &$uploadedFiles) {
                        $commentObj = $this->ticketService->addComment(
                            $activeId,
                            trim($comment),
                            false, // Not an internal note
                            true,  // Guests cannot reply to closed tickets (re-check under lock)
                            $this->buildPortalTicketAuthzAssert(),
                            true,  // Portal replies are customer-side comments (incl. requesters — MH-10)
                            $pendingAttachmentCount > 0 || $stagedFiles !== []
                        );
                        try {
                            if ($pendingAttachmentCount > 0) {
                                $uploadedFiles = $this->handleMultipleReplyFileUploads(
                                    $activeId,
                                    (int) $commentObj->getId(),
                                    $pendingAttachmentCount
                                );
                            }
                            if ($stagedFiles !== []) {
                                $filesAttachments = $this->filesAttachments->attachBatchToTicket(
                                    $activeId,
                                    $stagedFiles,
                                    (int)$commentObj->getId(),
                                    $this->buildPortalTicketAuthzAssert(),
                                    true,
                                    true
                                );
                                foreach ($filesAttachments as $filesAttachment) {
                                    $uploadedFiles[] = [
                                        'id' => (int)$filesAttachment->getId(),
                                        'fileName' => (string)$filesAttachment->getFileName(),
                                        'fileSize' => (int)$filesAttachment->getFileSize(),
                                    ];
                                }
                            }
                        } catch (\Throwable $e) {
                            // Compensate every attachment row created by this request
                            // before removing the orphan reply itself.
                            $this->compensateUploadedAttachments($activeId, $uploadedFiles);
                            try {
                                $this->ticketService->deleteComment(
                                    $activeId,
                                    (int) $commentObj->getId()
                                );
                            } catch (\Throwable $cleanup) {
                                $this->logger->error('Portal reply attach failed; comment compensation delete failed', [
                                    'ticket_id' => $activeId,
                                    'comment_id' => $commentObj->getId(),
                                    'exception' => $cleanup,
                                ]);
                            }
                            throw $e;
                        }
                        return $commentObj;
                    },
                    $pendingAttachmentCount + count($attachmentFileIds)
                );
            } finally {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
            }
            if ($commentOrLimit instanceof JSONResponse) {
                return $commentOrLimit;
            }
            $commentObj = $commentOrLimit;

            // Customer mail normally fans out inside TicketService::addComment;
            // attachment-bearing replies defer it until compensation can no
            // longer remove the comment. Internal notes never trigger mail.
            $attachmentReport = null;
            if ($pendingAttachmentCount > 0 || $stagedFiles !== []) {
                $this->notificationDispatcher?->commentAddedFromCurrentActor(
                    $ticket,
                    (string)$commentObj->getAuthorName(),
                    trim($comment),
                    true,
                    (int)$commentObj->getId(),
                    $attachmentReport
                );
            }

            $payload = [
                'success' => true,
                'comment' => $commentObj,
                'uploaded_files' => $uploadedFiles
            ];
            if ($attachmentReport !== null) {
                $payload['mail_attachments'] = $attachmentReport;
            }

            return new JSONResponse($payload);
        } catch (\InvalidArgumentException $e) {
            if ($e->getMessage() === 'file_upload_failed_try_again') {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('file_upload_failed_try_again'),
                    'message' => $l->t('file_upload_failed_try_again'),
                ], 400);
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($this->isUniformTicketNotFound($e)) {
                // Identical payload as the early foreign-ticket return above —
                // same status AND same body so ids cannot be enumerated.
                return new JSONResponse([
                    'error' => $l->t('ticket_not_found'),
                ], 404);
            }
            if ($e->getMessage() === 'portal_ticket_closed_no_reply') {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('portal_ticket_closed_no_reply'),
                ], 403);
            }
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('too_many_requests'),
                    'message' => $l->t('too_many_requests'),
                ], 429);
            }
            $this->logger->error('Error adding reply', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Handle multiple attachment uploads linked to a specific reply comment.
     * Fails closed: every pending OK upload must persist (no silent success).
     *
     * @param int $expectedCount Number of UPLOAD_ERR_OK files already batch-validated
     * @return list<array{id: int, fileName: string, fileSize: int}>
     */
    private function handleMultipleReplyFileUploads(int $ticketId, int $commentId, int $expectedCount): array
    {
        // FM-06: shared with the staff reply — one persist implementation.
        if ($this->commentAttachmentUploads === null) {
            throw new \InvalidArgumentException('file_upload_failed_try_again');
        }
        return $this->commentAttachmentUploads->persistPendingCommentUploads(
            $ticketId,
            $commentId,
            $_FILES['attachments'] ?? [],
            $expectedCount,
            true,
            $this->buildPortalTicketAuthzAssert(),
            true,
            [$this, 'isUniformTicketNotFound']
        );
    }

    /**
     * Upload attachment to ticket (guest portal)
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function uploadAttachment(int $id): JSONResponse
    {
        $l = $this->portalL10n();
        try {
            $ticket = $this->ticketMapper->find($id);

            // SECURITY: uniform 404 so missing vs forbidden ticket ids look
            // identical to unauthorised callers and cannot be enumerated.
            if (!$this->permissionService->canPortalViewTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('ticket_not_found')
                ], 404);
            }

            // Attachments must land on the survivor after authz on that ticket.
            try {
                $active = $this->ticketService->getActiveTicket($id);
            } catch (\Throwable $e) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('ticket_not_found'),
                ], 404);
            }
            if (!$this->permissionService->canPortalViewTicket($active)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('ticket_not_found'),
                ], 404);
            }
            $ticket = $active;
            $activeId = (int) $ticket->getId();

            if (!$this->ticketService->isTicketOpenForWorkflow($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('portal_ticket_closed_no_reply'),
                ], 403);
            }

            // Check if file was uploaded
            if (!isset($_FILES['file'])) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('no_file_uploaded')
                ], 400);
            }

            $file = $_FILES['file'];

            // Validate file
            if ($file['error'] !== UPLOAD_ERR_OK) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('file_upload_failed_try_again')
                ], 400);
            }
            $validation = $this->validateGuestUploadedFile($file);
            if ($validation['success'] !== true) {
                return new JSONResponse($validation, 400);
            }
            $mimeType = (string)($validation['mimeType'] ?? '');
            $originalName = (string)($validation['originalName'] ?? '');
            if ($mimeType === '' || $originalName === '') {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('file_validation_failed')
                ], 400);
            }

            // Get comment ID if provided (for linking attachments to specific comments)
            $commentId = $this->normalizeOptionalPositiveInt($this->request->getParam('comment_id'));
            if ($commentId === false) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_parameters')
                ], 400);
            }
            if ($commentId !== null && !$this->commentBelongsToTicket($activeId, $commentId)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_parameters')
                ], 400);
            }

            $attachmentOrLimit = $this->runGuestPortalActionWithRateLimit($l, function () use ($activeId, $file, $originalName, $mimeType, $commentId) {
                return $this->ticketService->addAttachmentFromUploadedFile(
                    $activeId,
                    (string)$file['tmp_name'],
                    $originalName,
                    (int)$file['size'],
                    $mimeType,
                    $commentId,
                    true,
                    $this->buildPortalTicketAuthzAssert(),
                    true
                );
            });
            if ($attachmentOrLimit instanceof JSONResponse) {
                return $attachmentOrLimit;
            }
            $attachment = $attachmentOrLimit;

            // Standalone (comment-less) uploads notify as a ticket update —
            // comment-bound files ride the comment notification instead.
            if ($commentId === null) {
                try {
                    $this->notificationDispatcher?->ticketUpdatedFromCurrentActor(
                        $ticket,
                        sprintf('Attachment added: %s', $originalName)
                    );
                } catch (\Throwable $e) {
                    $this->logger->warning('Portal attachment mail dispatch failed', ['exception' => $e]);
                }
            }

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('file_uploaded'),
                'attachment' => [
                    'id' => $attachment->getId(),
                    'fileName' => $attachment->getFileName(),
                    'fileSize' => $attachment->getFileSize(),
                ]
            ]);
        } catch (\Throwable $e) {
            if ($this->isUniformTicketNotFound($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('ticket_not_found'),
                ], 404);
            }
            if ($e->getMessage() === 'portal_ticket_closed_no_reply') {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('portal_ticket_closed_no_reply'),
                ], 403);
            }
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('too_many_requests'),
                    'message' => $l->t('too_many_requests'),
                ], 429);
            }
            $this->logger->error('Portal upload attachment failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Attach one actor-readable Nextcloud Files copy to a visible portal ticket.
     * This mirrors the standalone device-upload surface only; reply/create
     * comment binding is compensated inside those mutations, never here.
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function attachFileFromFiles(int $id): JSONResponse
    {
        $l = $this->portalL10n();
        try {
            $ticket = $this->ticketMapper->find($id);
            if (!$this->permissionService->canPortalViewTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('ticket_not_found'),
                    'error_code' => 'ticket_not_found',
                ], 404);
            }

            try {
                $active = $this->ticketService->getActiveTicket($id);
            } catch (\Throwable) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('ticket_not_found'),
                    'error_code' => 'ticket_not_found',
                ], 404);
            }
            if (!$this->permissionService->canPortalViewTicket($active)) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('ticket_not_found'),
                    'error_code' => 'ticket_not_found',
                ], 404);
            }
            $ticket = $active;
            $activeId = (int)$ticket->getId();

            // Eligibility is checked after ticket visibility but before any
            // Files lookup, so file-id existence/readability cannot become an oracle.
            if (!$this->permissionService->canUsePortalFilesPicker()) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('files_attach_requires_account'),
                    'error_code' => 'files_attach_requires_account',
                ], 403);
            }
            if ($this->filesAttachments === null) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('an_error_occurred'),
                    'error_code' => 'files_attach_unavailable',
                ], 503);
            }
            if (!$this->ticketService->isTicketOpenForWorkflow($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('portal_ticket_closed_no_reply'),
                    'error_code' => 'portal_ticket_closed_no_reply',
                ], 403);
            }

            if ($this->request->getParam('comment_id') !== null) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('invalid_parameters'),
                    'error_code' => 'invalid_parameters',
                ], 422);
            }
            $rawFileId = $this->request->getParam('fileId');
            if (!((is_int($rawFileId) || (is_string($rawFileId) && ctype_digit($rawFileId))) && (int)$rawFileId > 0)) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('invalid_parameters'),
                    'error_code' => 'invalid_file_id',
                ], 422);
            }
            $fileId = (int)$rawFileId;
            $uid = (string)($this->userSession->getUser()?->getUID() ?? '');
            if ($uid === '') {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('files_attach_requires_account'),
                    'error_code' => 'files_attach_requires_account',
                ], 403);
            }

            $attachmentOrLimit = $this->runGuestPortalActionWithRateLimit($l, function () use ($activeId, $uid, $fileId) {
                return $this->filesAttachments->attachFileToTicket(
                    $activeId,
                    $uid,
                    $fileId,
                    null,
                    $this->buildPortalTicketAuthzAssert(),
                    true,
                    true
                );
            });
            if ($attachmentOrLimit instanceof JSONResponse) {
                return $attachmentOrLimit;
            }
            $attachment = $attachmentOrLimit;

            try {
                $this->notificationDispatcher?->ticketUpdatedFromCurrentActor(
                    $ticket,
                    sprintf('Attachment added: %s', (string)$attachment->getFileName())
                );
            } catch (\Throwable $e) {
                $this->logger->warning('Portal Files attachment mail dispatch failed', ['exception' => $e]);
            }

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('file_uploaded'),
                'attachment' => [
                    'id' => (int)$attachment->getId(),
                    'fileName' => (string)$attachment->getFileName(),
                    'fileSize' => (int)$attachment->getFileSize(),
                ],
            ], 201);
        } catch (\InvalidArgumentException $e) {
            $code = match ($e->getMessage()) {
                'files_attach_invalid_file_id' => 'invalid_file_id',
                'files_attach_not_found' => 'file_not_found',
                'file_too_large' => 'attachment_too_large',
                'invalid_attachment' => 'invalid_attachment',
                default => 'invalid_attachment',
            };
            $status = $code === 'file_not_found' ? 404 : 422;
            return new JSONResponse([
                'success' => false,
                'error' => $l->t($code === 'file_not_found' ? 'file_not_found' : 'invalid_parameters'),
                'error_code' => $code,
            ], $status);
        } catch (\Throwable $e) {
            if ($this->isUniformTicketNotFound($e)) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('ticket_not_found'),
                    'error_code' => 'ticket_not_found',
                ], 404);
            }
            if ($e->getMessage() === 'portal_ticket_closed_no_reply') {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('portal_ticket_closed_no_reply'),
                    'error_code' => 'portal_ticket_closed_no_reply',
                ], 403);
            }
            $this->logger->error('Portal Files attachment failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('an_error_occurred'),
                'error_code' => 'internal_error',
            ], 400);
        }
    }

    /**
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file
     * @return array{success: bool, message?: string, mimeType?: string, originalName?: string}
     */
    private function validateGuestUploadedFile(array $file): array
    {
        return $this->attachmentUploadService->validateUploadedFile($file);
    }

    /**
     * Re-check portal ticket access under the workflow lock (uniform not-found).
     *
     * @return callable(\OCA\Ticketcheck\Db\Ticket):void
     */
    private function buildPortalTicketAuthzAssert(): callable
    {
        return function (Ticket $fresh): void {
            if (!$this->permissionService->canPortalViewTicket($fresh)) {
                throw new \Exception('ticket_not_found');
            }
        };
    }

    /**
     * Uniform portal oracle: authz/missing must surface as ticket_not_found (never upload failure).
     * Accepts both the portal key and TicketService's legacy English message.
     *
     * Crucially also collapses mapper-level misses: ticketMapper->find() throws
     * DoesNotExistException (message "Did expect one result ..."), which must NOT
     * leak through as a generic 400 — that would let guests enumerate ticket ids
     * by diffing 400-vs-404 across missing vs foreign ids.
     */
    private function isUniformTicketNotFound(\Throwable $e): bool
    {
        if ($e instanceof DoesNotExistException || $e instanceof MultipleObjectsReturnedException) {
            return true;
        }
        $message = $e->getMessage();
        return $message === 'ticket_not_found' || $message === 'Ticket not found';
    }

    /**
     * Ensure a provided comment belongs to the same ticket.
     * Prevents cross-ticket attachment linkage when comment_id is supplied.
     */
    private function commentBelongsToTicket(int $ticketId, int $commentId): bool
    {
        try {
            $comments = $this->ticketService->getComments($ticketId, false);
            foreach ($comments as $comment) {
                if ($comment->getId() === $commentId) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to validate comment ownership for attachment upload', [
                'ticket_id' => $ticketId,
                'comment_id' => $commentId,
                'exception' => $e,
            ]);
        }

        return false;
    }

    /**
     * Whether the guest may still create/reply/upload (no exact counters — avoids quota probing).
     */
    #[PublicPage]
    #[NoAdminRequired]
    public function checkRateLimitStatus(): JSONResponse
    {
        $l = $this->portalL10n();
        if (!$this->canUsePortalCreate()) {
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('access_denied'),
            ], 403);
        }

        try {
            $userId = (string)($this->permissionService->getCurrentUserId() ?? '');
            $since = new \DateTime('-24 hours');
            $recentCount = $this->ticketService->countRecentPortalActionsByUser($userId, $since);
            $allowed = $this->permissionService->checkRateLimit($recentCount);

            return new JSONResponse([
                'success' => true,
                'allowed' => $allowed,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Portal check rate limit failed', ['exception' => $e]);
            $l = $this->portalL10n();
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('an_error_occurred')
            ], 500);
        }
    }

    /**
     * View knowledge base (with integrated search)
     *
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function knowledgeBase(): TemplateResponse
    {
        if (!$this->permissionService->isKnowledgeBasePortalContentEnabled()) {
            return $this->renderPortalPage(
                'portal/error',
                'error',
                ['message' => $this->portalL10n()->t('knowledge_base_disabled_message')],
            );
        }
        try {
            $query = KbSearchTextHelper::normalizeQuery((string)$this->request->getParam('q', ''));
            $categoryFilter = trim((string)$this->request->getParam('category', ''));
            $allPublished = $this->kbArticleMapper->findPublished();
            $searchActive = $query !== '';

            $articles = $searchActive
                ? $this->kbArticleMapper->search($query, true)
                : $allPublished;

            $categorySource = $searchActive ? $articles : $allPublished;
            $categories = [];
            foreach ($categorySource as $article) {
                $cat = $article->getCategory() ?: 'General';
                $categories[$cat] = ($categories[$cat] ?? 0) + 1;
            }
            if ($categoryFilter !== '' && !isset($categories[$categoryFilter])) {
                $categories[$categoryFilter] = 0;
            }

            if ($categoryFilter !== '') {
                $articles = array_values(array_filter($articles, static function ($article) use ($categoryFilter) {
                    $articleCategory = $article->getCategory() ?: 'General';
                    return $articleCategory === $categoryFilter;
                }));
            }

            return $this->renderPortalPage(
                'portal/kb',
                'portal-kb',
                [
                    'query' => $query,
                    'articles' => $articles,
                    'categories' => $categories,
                    'categoryFilter' => $categoryFilter,
                    'searchActive' => $searchActive,
                ],
            );
        } catch (\Exception $e) {
            return $this->renderPortalPage(
                'portal/error',
                'error',
                ['message' => $this->portalL10n()->t('failed_to_load_knowledge_base')],
            );
        }
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function kpKnowledgeBase(): TemplateResponse
    {
        return $this->knowledgeBase();
    }


    /**
     * View knowledge base article
     *
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function kbArticle(int $id): TemplateResponse
    {
        if (!$this->permissionService->isKnowledgeBasePortalContentEnabled()) {
            return $this->renderPortalPage(
                'portal/error',
                'error',
                ['message' => $this->portalL10n()->t('knowledge_base_disabled_message')],
            );
        }
        try {
            $article = $this->kbArticleMapper->find($id);

            // Only show published articles to guests
            if (!$article->isPublished()) {
                return $this->renderPortalPage(
                    'portal/error',
                    'error',
                    ['message' => $this->portalL10n()->t('article_not_found')],
                );
            }

            // Atomic increment avoids lost updates under concurrent portal reads.
            $this->kbArticleMapper->incrementViewsAtomic($id);
            $article = $this->kbArticleMapper->find($id);

            return $this->renderPortalPage(
                'portal/kb-article',
                'portal-kb-article',
                [
                    'article' => $article,
                    'kbFeedbackEnabled' => $this->permissionService->isKnowledgeBaseFeedbackEnabled(),
                    'kbCommentsEnabled' => $this->permissionService->isKnowledgeBaseCommentsEnabled(),
                    'sanitizer' => $this->htmlSanitizerService,
                ],
            );
        } catch (\Exception $e) {
            return $this->renderPortalPage(
                'portal/error',
                'error',
                ['message' => $this->portalL10n()->t('article_not_found')],
            );
        }
    }

    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function kpArticle(int $id): TemplateResponse
    {
        return $this->kbArticle($id);
    }

    /**
     * Show password change page
     *
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function changePassword(): TemplateResponse|RedirectResponse
    {
        // All NC-managed portal users (requesters AND dual-role staff) have an
        // NC-managed account, not an app-managed one (NN-07): the portal
        // password page is meaningless to them.
        if ($this->permissionService->isNcManagedPortalUser()) {
            return new RedirectResponse($this->urlGenerator->linkToRoute('ticketcheck.customerPortal.index'));
        }
        // Passwordless identities have no password — D-T13 routes them to the
        // sign-in/sessions page; the old page stays for NC-era guests only.
        if (\OCA\Ticketcheck\Service\PortalActorResolver::isIdentityActor($this->permissionService->getCurrentUserId())) {
            return new RedirectResponse($this->urlGenerator->linkToRoute('ticketcheck.portalAuth.signIn'));
        }
        return $this->renderPortalPage(
            'portal/change-password',
            'portal-password',
        );
    }

    /**
     * Email preferences page for guests (portal)
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function emailPreferences(): TemplateResponse
    {
        $actor = (string)($this->permissionService->getCurrentUserId() ?? '');
        $prefs = $actor !== '' ? $this->emailPreferences->getUserPreferences($actor, true) : [];

        return $this->renderPortalPage(
            'portal/email-preferences',
            'portal-email-prefs',
            [
                'preferences' => $prefs,
                // #25: the portal surface renders the 4 guest keys — disabled
                // state for admin-off types comes from the same read model
                // the send layer enforces.
                'prefGlobalEnabled' => $this->emailPreferences->globalEnabledMap(
                    EmailPreferencesService::getGuestValidKeys()
                ),
                'saveUrl' => $this->urlGenerator->linkToRoute('ticketcheck.userPreferences.saveEmailPreferences'),
                // Account deletion applies to app-managed guest accounts only —
                // hidden for requesters/staff (the endpoint denies them anyway).
                'accountDeletionUrl' => $this->permissionService->isGuest()
                    ? $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.requestAccountDeletion')
                    : '',
            ],
        );
    }

    /**
     * Update password
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function updatePassword(): JSONResponse
    {
        $l = $this->portalL10n();
        if (!$this->permissionService->isGuest()
            || \OCA\Ticketcheck\Service\PortalActorResolver::isIdentityActor($this->permissionService->getCurrentUserId())) {
            return new JSONResponse(['success' => false, 'error' => $l->t('permission_denied')], 403);
        }
        try {
            $user = $this->userSession->getUser();
            if (!$user) {
                return new JSONResponse(['success' => false, 'error' => $l->t('not_logged_in')], 401);
            }

            $currentPassword = $this->request->getParam('current_password');
            $newPassword = $this->request->getParam('new_password');

            // SECURITY: Require current password to prevent session hijack account takeover
            if (empty($currentPassword) || trim($currentPassword) === '') {
                $l = $this->portalL10n();
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('current_password_required')
                ], 400);
            }

            // SECURITY: Rate limit failed password attempts (5 per 15 min per user),
            // serialized so parallel wrong-password POSTs cannot exceed the ceiling.
            $userId = $user->getUID();
            $windowSeconds = 900; // 15 min
            try {
                $authGate = $this->ticketService->withGuestPasswordFailGate($userId, function () use ($userId, $currentPassword, $windowSeconds) {
                    $failCount = (int) $this->config->getUserValue($userId, 'ticketcheck', 'pw_fail_count', 0);
                    $failTime = (int) $this->config->getUserValue($userId, 'ticketcheck', 'pw_fail_time', 0);
                    if ($failCount >= 5 && (time() - $failTime) < $windowSeconds) {
                        return 'limited';
                    }
                    if ($failCount >= 5 && (time() - $failTime) >= $windowSeconds) {
                        $this->config->deleteUserValue($userId, 'ticketcheck', 'pw_fail_count');
                        $this->config->deleteUserValue($userId, 'ticketcheck', 'pw_fail_time');
                        $failCount = 0;
                    }

                    $verifiedUser = $this->userManager->checkPassword($userId, (string) $currentPassword);
                    if ($verifiedUser === false) {
                        $failCount++;
                        $this->config->setUserValue($userId, 'ticketcheck', 'pw_fail_count', (string) $failCount);
                        if ($failCount === 1) {
                            $this->config->setUserValue($userId, 'ticketcheck', 'pw_fail_time', (string) time());
                        }
                        return 'bad';
                    }

                    $this->config->deleteUserValue($userId, 'ticketcheck', 'pw_fail_count');
                    $this->config->deleteUserValue($userId, 'ticketcheck', 'pw_fail_time');
                    return 'ok';
                });
            } catch (\InvalidArgumentException $e) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t(TicketWorkflowLock::isContention($e) ? 'too_many_requests' : 'too_many_failed_attempts'),
                ], 429);
            }

            if ($authGate === 'limited') {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('too_many_failed_attempts'),
                ], 429);
            }
            if ($authGate === 'bad') {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('incorrect_current_password'),
                ], 400);
            }

            $policyCheck = $this->guestPasswordPolicy->validateNewPassword((string) $newPassword);
            if (!$policyCheck['valid']) {
                $errorKey = $policyCheck['errorKey'] ?? 'password_requirements';
                return new JSONResponse(['success' => false, 'error' => $l->t($errorKey)], 400);
            }

            if ($this->guestPasswordPolicy->isSameAsCurrent((string) $newPassword, (string) $currentPassword)) {
                return new JSONResponse(['success' => false, 'error' => $l->t('password_same_as_current')], 400);
            }

            // SECURITY: Log password change for audit trail
            $logger = $this->logger;
            $logger->info('Guest user password change', [
                'user_id' => $user->getUID(),
                'email' => $user->getEMailAddress(),
                'ip' => $this->request->getRemoteAddress(),
                'user_agent' => $this->request->getHeader('User-Agent'),
                'timestamp' => date('Y-m-d H:i:s')
            ]);

            // Serialize with admin reset so last-write races cannot clobber.
            try {
                $this->ticketService->withGuestPasswordFailGate($userId, function () use ($user, $newPassword): void {
                    $user->setPassword($newPassword);
                });
            } catch (\InvalidArgumentException) {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('an_error_occurred'),
                ], 409);
            }

            // Session token refresh is handled by core auth/session flow.

            $l = $this->portalL10n();
            return new JSONResponse([
                'success' => true,
                'message' => $l->t('password_changed_successfully')
            ]);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['success' => false, 'error' => $l->t('too_many_requests')], 429);
            }
            $this->logger->error('Portal change password failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Request account deletion (for guest users)
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function requestAccountDeletion(): JSONResponse
    {
        $l = $this->portalL10n();
        try {
            $user = $this->userSession->getUser();
            $identity = null;
            if (!$user) {
                $actor = (string)($this->permissionService->getCurrentUserId() ?? '');
                $identityId = \OCA\Ticketcheck\Service\PortalActorResolver::identityIdForActor($actor);
                if ($identityId !== null && $this->guestIdentities !== null) {
                    $identity = $this->guestIdentities->find($identityId);
                }
                if ($identity === null) {
                    return new JSONResponse(['success' => false, 'error' => $l->t('not_logged_in')], 401);
                }
            }

            $userId = $user !== null ? $user->getUID()
                : \OCA\Ticketcheck\Service\PortalActorResolver::actorForIdentity((int)$identity->getId());
            $displayName = $user !== null ? $user->getDisplayName() : (string)$identity->getDisplayName();
            $email = $user !== null ? $user->getEMailAddress() : (string)$identity->getEmail();

            // Verify actor is a guest (NC group or portal identity)
            if ($user !== null && !$this->groupManager->isInGroup($userId, 'helpdesk_customers')) {
                return new JSONResponse(['success' => false, 'error' => $l->t('only_guest_users_can_request_account_deletion')], 403);
            }

            // SECURITY: Log deletion request for audit trail
            $logger = $this->logger;
            $logger->warning('Guest user account deletion requested', [
                'user_id' => $userId,
                'display_name' => $displayName,
                'email' => $email,
                'ip' => $this->request->getRemoteAddress(),
                'user_agent' => $this->request->getHeader('User-Agent'),
                'timestamp' => date('Y-m-d H:i:s')
            ]);

            // Try to send email to all helpdesk admins
            $adminGroup = $this->groupManager->get('helpdesk_admins');
            $admins = $adminGroup ? $adminGroup->getUsers() : [];

            if (empty($admins)) {
                // Fallback to system admins
                $adminGroup = $this->groupManager->get('admin');
                $admins = $adminGroup ? $adminGroup->getUsers() : [];
            }

            // Email is optional - deletion request is logged regardless
            $emailSent = false;

            if (!empty($admins)) {
                if ($this->outboundMailBudget === null) {
                    $logger->warning('Account deletion request mail suppressed: durable outbound mail guard unavailable', [
                        'user_id' => $userId,
                    ]);
                } else {
                    try {
                        $deleteUrl = $this->urlGenerator->getAbsoluteURL(
                            $this->urlGenerator->linkToRoute('ticketcheck.guestUser.index')
                        );
                        $safeUserId = htmlspecialchars((string)$userId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $safeDisplayName = htmlspecialchars((string)$displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $safeEmail = htmlspecialchars((string)$email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $safeDeleteUrl = htmlspecialchars((string)$deleteUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $safeRequestDate = htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                        $subject = $l->t('account_deletion_request_email_subject', [$displayName]);

                        $htmlBody = "
                            <h2>Account Deletion Request</h2>
                            <p>A guest user has requested account deletion.</p>

                            <h3>User Details:</h3>
                            <ul>
                                <li><strong>Username:</strong> {$safeUserId}</li>
                                <li><strong>Display Name:</strong> {$safeDisplayName}</li>
                                <li><strong>Email:</strong> {$safeEmail}</li>
                                <li><strong>Request Date:</strong> {$safeRequestDate}</li>
                            </ul>

                            <p><strong>Action Required:</strong></p>
                            <p>Please review this request and delete the account if appropriate.</p>

                            <p><a href=\"{$safeDeleteUrl}\" style=\"display: inline-block; padding: 12px 24px; background: #e74c3c; color: white; text-decoration: none; border-radius: 6px; font-weight: bold;\">
                                Manage Guest Users
                            </a></p>

                            <hr style=\"margin: 2rem 0; border: none; border-top: 1px solid #ddd;\">
                            <p style=\"color: #666; font-size: 0.9rem;\">
                                This is an automated message from the Helpdesk system.
                            </p>
                        ";
                        $textBody = "Account deletion request\n\n"
                            . "Username: " . (string)$userId . "\n"
                            . "Display name: " . (string)$displayName . "\n"
                            . "Email: " . (string)$email . "\n"
                            . "Please review this request in the guest-user administration: " . (string)$deleteUrl . "\n";

                        $config = $this->config;
                        $fromName = $config->getAppValue('ticketcheck', 'email_from_name', 'Helpdesk');
                        $fromAddress = $config->getSystemValue('mail_from_address', 'ticketcheck');
                        $fromDomain = $config->getSystemValue('mail_domain', 'localhost');
                        $transport = new InstanceMailerTransport($this->mailer, $this->outboundMailBudget);
                        $actorKey = 'actor:' . trim((string)$userId);
                        $dedupeKey = hash('sha256', "account_deletion_request\x1f" . (string)$userId);
                        $identityId = $identity !== null ? (int)$identity->getId() : null;

                        // Send to all admins as separate recipient-edge envelopes; no
                        // admin address is disclosed to another admin, and every edge is
                        // reserved/released by the same durable abuse boundary as ticket mail.
                        foreach ($admins as $admin) {
                            $adminEmail = trim((string)$admin->getEMailAddress());
                            if ($adminEmail === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                                continue;
                            }
                            try {
                                $mail = new TicketMail(
                                    [$adminEmail => $admin->getDisplayName() ?: $admin->getUID()],
                                    [],
                                    $subject,
                                    $textBody,
                                    $htmlBody,
                                    [],
                                    [
                                        'autoSubmitted' => 'auto-generated',
                                        'xAutoResponseSuppress' => 'All',
                                    ],
                                    $fromAddress . '@' . $fromDomain,
                                    $fromName,
                                    [
                                        'kind' => 'account_deletion_request',
                                        'actor' => $actorKey,
                                        'dedupeKey' => $dedupeKey,
                                        'entityType' => 'guest_identity',
                                        'entityId' => $identityId,
                                    ],
                                );
                                if ($transport->send($mail)) {
                                    $emailSent = true;
                                }
                            } catch (\Exception $e) {
                                // Log but continue to try other admins
                                $logger->error('Failed to send deletion request email', [
                                    'admin_email' => $adminEmail,
                                    'exception' => $e
                                ]);
                            }
                        }
                    } catch (\Exception $e) {
                        // Email sending failed, but that's okay - request is logged
                        $logger->error('Failed to send any deletion request emails', ['exception' => $e]);
                    }
                }
            }

            // SUCCESS - the request is logged and email sent to admins
            $successMessage = $l->t('account_deletion_request_submitted_successfully') . ' ';

            if ($emailSent) {
                $successMessage .= $l->t('administrator_notified_review_request');
            } else {
                $successMessage .= $l->t('administrator_will_be_notified_review_request');
            }

            return new JSONResponse([
                'success' => true,
                'message' => $successMessage
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Portal request account deletion failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Persist portal privacy notice acknowledgement (guest API; same storage as staff route).
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function dismissPortalPrivacyNotice(): JSONResponse
    {
        $l = $this->portalL10n();
        $portalToken = $this->request->getCookie(\OCA\Ticketcheck\Service\PortalSessionService::COOKIE);
        if (is_string($portalToken) && $portalToken !== '' && $this->portalSessions !== null && $this->guestIdentityService !== null) {
            $portalSession = $this->portalSessions->resolve($portalToken);
            if ($portalSession !== null) {
                $this->guestIdentityService->setPref((int)$portalSession->getIdentityId(), 'gdpr_portal_ack', true);
                return new JSONResponse(['success' => true]);
            }
        }

        $user = $this->userSession->getUser();
        if ($user === null) {
            return new JSONResponse(['success' => false, 'error' => $l->t('not_authenticated')], 401);
        }

        $this->config->setUserValue(
            $user->getUID(),
            $this->appName,
            GuestLayoutParamsProvider::USER_CONFIG_GDPR_PORTAL_ACK,
            (string)time(),
        );

        return new JSONResponse(['success' => true]);
    }

    /**
     * IL10N for portal responses: external/contained guests get their
     * persisted switcher language; Nextcloud-managed portal users keep the
     * core-resolved instance (#23). Falls back to the default instance when
     * LocaleFormatService is not wired (manual construction in tests).
     */
    private function portalL10n(): \OCP\IL10N
    {
        if ($this->localeFormat !== null && !$this->permissionService->isNcManagedPortalUser()) {
            $guestLang = $this->localeFormat->guestPreferredLocale();
            if ($guestLang !== null) {
                return $this->l10nFactory->get($this->appName, $guestLang);
            }
        }
        return $this->l10nFactory->get($this->appName /* core default */);
    }

    /**
     * Canonical shipped-locale code for a guest language value, or null.
     * Delegates to LocaleFormatService; when it is not wired (manual
     * construction in tests), derives the shipped set from l10n/*.json the
     * same way — the EN/DE hardcode this replaces is gone either way.
     */
    private function normalizeGuestLanguage(string $raw): ?string
    {
        if ($this->localeFormat !== null) {
            return $this->localeFormat->normalizeGuestLocale($raw);
        }
        try {
            $service = \OCP\Server::get(\OCA\Ticketcheck\Service\LocaleFormatService::class);
            if ($service instanceof \OCA\Ticketcheck\Service\LocaleFormatService) {
                return $service->normalizeGuestLocale($raw);
            }
        } catch (\Throwable) {
            // No booted container (unit tests) — filesystem fallback below.
        }
        $normalized = str_replace('-', '_', trim($raw));
        if ($normalized === '') {
            return null;
        }
        $dir = dirname(__DIR__, 2) . '/l10n';
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $code = basename($file, '.json');
            if (preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $code) === 1 && strcasecmp($code, $normalized) === 0) {
                return $code;
            }
        }
        return null;
    }

    /**
     * Set guest user language preference
     *
     * @UseSession
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function setLanguage(): JSONResponse
    {
        $l = $this->portalL10n();
        try {
            // #23: Nextcloud-managed portal users (internal requesters and
            // dual-role staff) have their locale owned by their Nextcloud
            // profile — the switcher is hidden for them, and the endpoint
            // refuses to overwrite core 'lang' behind their back.
            if ($this->permissionService->isNcManagedPortalUser()) {
                return new JSONResponse(['success' => false, 'error' => $l->t('access_denied')], 403);
            }

            $language = $this->normalizeGuestLanguage((string)$this->request->getParam('language', 'en'));

            // Validate against the locales the app actually ships (#23) —
            // never a hardcoded EN/DE pair.
            if ($language === null) {
                return new JSONResponse(['success' => false, 'error' => $l->t('invalid_language_code')], 400);
            }

            // Store in session for guest users
            $this->session->set('guest_language', $language);

            // Also try to set it in user config if user is logged in
            $user = $this->userSession->getUser();
            if ($user) {
                $config = $this->config;
                $config->setUserValue($user->getUID(), 'core', 'lang', $language);
            }

            // Identity sessions: the language lives on the identity row
            // (US-T09 — per identity, not per browser).
            $identityId = \OCA\Ticketcheck\Service\PortalActorResolver::identityIdForActor($this->permissionService->getCurrentUserId());
            if ($identityId !== null && $this->guestIdentities !== null) {
                $identity = $this->guestIdentities->find($identityId);
                if ($identity !== null) {
                    $identity->setLocale($language);
                    $identity->setUpdatedAt(new \DateTime());
                    $this->guestIdentities->update($identity);
                }
            }

            return new JSONResponse(['success' => true]);
        } catch (\OCP\DB\Exception $e) {
            if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return new JSONResponse(['success' => false, 'error' => $l->t('an_error_occurred')], 409);
            }
            $this->logger->error('Portal save preferences failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error' => $l->t('an_error_occurred')], 500);
        } catch (\Exception $e) {
            $this->logger->error('Portal save preferences failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Download attachment (portal) – guests use this so the request stays under /portal/
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function downloadAttachment(int $id, int $attachmentId): \OCP\AppFramework\Http\Response
    {
        $l = $this->portalL10n();
        try {
            $ticket = $this->ticketMapper->find($id);
            // SECURITY: do not disclose ticket existence to unauthorised
            // guests — same 404 as for missing ticket ids prevents
            // enumeration through the attachment download endpoint.
            if (!$this->permissionService->canPortalViewTicket($ticket)) {
                return new JSONResponse(['error' => $l->t('ticket_not_found')], 404);
            }

            // After merge, bytes live on the survivor — follow when the guest may view it.
            try {
                $activeTicket = $this->ticketService->getActiveTicket($id);
            } catch (\Throwable $e) {
                return new JSONResponse(['error' => $l->t('ticket_not_found')], 404);
            }
            $activeId = (int) $activeTicket->getId();
            if ($activeId !== $id
                && !$this->permissionService->canPortalViewTicket($activeTicket)) {
                return new JSONResponse(['error' => $l->t('ticket_not_found')], 404);
            }

            $attachment = $this->findAttachmentForTicket($activeId, $attachmentId);
            if ($attachment === null) {
                return new JSONResponse(['error' => $l->t('attachment_not_found')], 404);
            }

            if (!$this->ticketService->canViewerAccessAttachment(
                $attachment,
                $this->permissionService->canViewInternalNotes($activeTicket)
            )) {
                return new JSONResponse(['error' => $l->t('attachment_not_found')], 404);
            }

            $requestInline = $this->request->getParam(AttachmentDisplayHelper::INLINE_QUERY_PARAM) === '1';
            $result = $this->attachmentDelivery->buildStreamResponse($attachment, $activeId, $requestInline);
            if (!$result['ok']) {
                return new JSONResponse(['error' => $l->t($result['error'])], $result['status']);
            }

            return $result['response'];
        } catch (DoesNotExistException $e) {
            // Uniform with foreign-project deny — no missing-vs-forbidden body oracle.
            return new JSONResponse(['error' => $l->t('ticket_not_found')], 404);
        } catch (\Exception $e) {
            return new JSONResponse(['error' => $l->t('an_error_occurred')], 400);
        }
    }

    private function findAttachmentForTicket(int $ticketId, int $attachmentId): ?\OCA\Ticketcheck\Db\Attachment
    {
        foreach ($this->ticketService->getAttachments($ticketId) as $att) {
            if ($att->getId() === $attachmentId) {
                return $att;
            }
        }

        return null;
    }

    /**
     * Guest portal logout (POST only — CSRF token is required and verified by the framework)
     * Logs out the user and redirects to the Nextcloud login page.
     *
     * @UseSession
     */
    #[PublicPage]
    #[NoAdminRequired]
    #[NoCSRFRequired]
        public function logout(): \OCP\AppFramework\Http\RedirectResponse
    {
        // Portal logout ends an app/portal session — every NC-managed portal
        // user's session is their NC session (NN-07): no-op back to the
        // portal home. Covers requesters and dual-role staff.
        if ($this->permissionService->isNcManagedPortalUser()) {
            return new \OCP\AppFramework\Http\RedirectResponse(
                $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.index')
            );
        }

        // Log the guest user logout
        $logger = $this->logger;
        $user = $this->userSession->getUser();

        if ($user) {
            $logger->info('Guest user logging out', [
                'user_id' => $user->getUID(),
                'email' => $user->getEMailAddress()
            ]);
        }

        // Revoke the app-owned portal session + clear both portal cookies
        // (US-T02 AC-5). NC session logout stays as before.
        $portalToken = $this->request->getCookie(\OCA\Ticketcheck\Service\PortalSessionService::COOKIE);
        if (is_string($portalToken) && $portalToken !== '' && $this->portalSessions !== null) {
            $this->portalSessions->revoke($portalToken);
        }

        // Log the user out
        $this->userSession->logout();

        // Redirect to the portal login page (identity era) or NC login
        $isIdentityActor = \OCA\Ticketcheck\Service\PortalActorResolver::isIdentityActor($this->permissionService->getCurrentUserId());
        $response = new \OCP\AppFramework\Http\RedirectResponse(
            $isIdentityActor || $portalToken
                ? $this->urlGenerator->linkToRoute('ticketcheck.portalAuth.login')
                : $this->urlGenerator->linkToRouteAbsolute('core.login.showLoginForm', ['clear' => true])
        );
        if (is_string($portalToken) && $portalToken !== '') {
            $response->addCookie(\OCA\Ticketcheck\Service\PortalSessionService::COOKIE, '', new \DateTime('-1 hour'), 'lax');
            $response->addCookie(\OCA\Ticketcheck\Service\PortalSessionService::CSRF_COOKIE, '', new \DateTime('-1 hour'), 'lax');
        }

        return $response;
    }

    /**
     * Tickets a guest may see in the portal.
     *
     * Loads candidates from accessible projects (plus the guest's own
     * no-project tickets), then keeps only rows that pass
     * canPortalViewTicket. That matches detail/reply authz so the
     * list never leaks titles/metadata for tickets the guest cannot open
     * (e.g. another customer's ticket in a shared project).
     *
     * @return list<Ticket>
     */
    /**
     * Portal-scope actors: contained guests + internal requesters on an NC
     * session. Read/list scoping for both runs through the guest-derived
     * requester scope in PermissionService (spec D-R05).
     */
    private function isPortalScopedActor(): bool
    {
        return $this->permissionService->isGuest() || $this->permissionService->isRequester();
    }

    /**
     * Customer-side survey scope: guests and requesters rate what their
     * portal scope can see; dual-role staff may rate only their own
     * requester-scoped tickets — never other customers' (spec E-24/D-R10).
     *
     * @param \OCA\Ticketcheck\Db\Ticket $ticket
     */
    private function isCustomerSideSurveyActor($ticket): bool
    {
        if ($this->isPortalScopedActor()) {
            return true;
        }
        $userId = (string)($this->permissionService->getCurrentUserId() ?? '');
        return $userId !== ''
            && $this->permissionService->isRequesterGroupMember($userId)
            && $this->permissionService->isRequesterScopedTicket($ticket, $userId);
    }

    /**
     * Portal create/write scope: guests plus requester-group members —
     * including dual-role staff, whose self-requests always go through the
     * portal create path (spec D-R22).
     */
    private function canUsePortalCreate(): bool
    {
        if ($this->permissionService->isGuest()) {
            return true;
        }
        $userId = (string)($this->permissionService->getCurrentUserId() ?? '');
        return $userId !== '' && $this->permissionService->isRequesterGroupMember($userId);
    }

    private function loadGuestVisibleTickets(): array
    {
        if ($this->permissionService->isRequester()) {
            return $this->loadRequesterVisibleTickets();
        }

        $accessibleProjectIds = $this->normalizeProjectIdList($this->permissionService->getAccessibleProjectIds());
        // Over-fetch slightly so permission filtering still fills the portal page.
        $fetchLimit = self::PORTAL_TICKET_LIST_LIMIT * 2;
        $ticketsByProject = $accessibleProjectIds === []
            ? []
            : $this->ticketMapper->findByProjects($accessibleProjectIds, $fetchLimit);

        $userEmail = (string)($this->permissionService->getCurrentUserEmail() ?? '');
        $myTicketsNoProject = [];
        if ($userEmail !== '') {
            $myTickets = $this->ticketMapper->findByCustomerEmail($userEmail, self::PORTAL_TICKET_LIST_LIMIT);
            $existingIds = array_map(static function ($t) {
                return $t->getId();
            }, $ticketsByProject);
            foreach ($myTickets as $t) {
                if ($t->getProjectId() === null && !in_array($t->getId(), $existingIds, true)) {
                    $myTicketsNoProject[] = $t;
                    $existingIds[] = $t->getId();
                }
            }
        }

        $tickets = array_merge($ticketsByProject, $myTicketsNoProject);
        $tickets = array_values(array_filter(
            $tickets,
            function ($ticket): bool {
                return $this->permissionService->canPortalViewTicket($ticket);
            }
        ));

        usort($tickets, static function ($a, $b) {
            // created_at is NOT NULL in schema; compare newest-first.
            return $b->getCreatedAt() <=> $a->getCreatedAt();
        });

        if (count($tickets) > self::PORTAL_TICKET_LIST_LIMIT) {
            return array_slice($tickets, 0, self::PORTAL_TICKET_LIST_LIMIT);
        }

        return $tickets;
    }

    /**
     * Requester ticket list (spec D-R05): created_by OR customer_email
     * candidates, post-filtered through canPortalViewTicket so the
     * restricted e-mail leg (D-R15) applies here exactly as on detail/authz.
     * The created_by leg keeps own tickets listed when the requester has no
     * NC e-mail (E-15) or their e-mail changed since filing (E-05).
     *
     * @return array<int, Ticket>
     */
    private function loadRequesterVisibleTickets(): array
    {
        $userId = (string)($this->permissionService->getCurrentUserId() ?? '');
        if ($userId === '') {
            return [];
        }
        $email = (string)($this->permissionService->getCurrentUserEmail() ?? '');
        $candidates = $this->ticketMapper->findByCreatorOrEmail(
            $userId,
            $email,
            self::PORTAL_TICKET_LIST_LIMIT * 2
        );
        $tickets = array_values(array_filter(
            $candidates,
            function ($ticket): bool {
                return $this->permissionService->canPortalViewTicket($ticket);
            }
        ));
        if (count($tickets) > self::PORTAL_TICKET_LIST_LIMIT) {
            return array_slice($tickets, 0, self::PORTAL_TICKET_LIST_LIMIT);
        }
        return $tickets;
    }

    /**
     * Status summary for portal KPIs + the sidebar stats card.
     *
     * Keys are canonical statuses ({@see Ticket::getStatuses()}) plus `total`
     * and `open` — `open` always means "not done" so the sidebar shows the
     * same value on every portal page.
     *
     * @param array<Ticket> $tickets
     * @return array{total:int,open:int,new:int,in_progress:int,waiting:int,done:int}
     */
    private function buildPortalStatusStats(array $tickets): array
    {
        return PortalTicketDisplay::statusSummary(array_map(
            static function (Ticket $ticket): string {
                return $ticket->getStatus();
            },
            $tickets
        ));
    }

    /**
     * @param array<int, Ticket> $tickets
     * @return array<string, mixed>
     */
    private function buildPortalTicketListTemplateParams(array $tickets, ?int $scopedProjectId, string $filterBaseUrl): array
    {
        // #31: portal-scoped actors (guests/requesters) filter over projects
        // they can submit/see; every other NC-managed actor filters over the
        // projects present in the shown own-ticket set — a filter that can
        // only produce empty results is a dead control.
        $portalProjects = $this->isPortalScopedActor()
            ? $this->buildAccessiblePortalProjects()
            : $this->projectsForTickets($tickets);
        $allowedProjectIds = [];
        $portalProjectNames = [];
        foreach ($portalProjects as $project) {
            $id = (int)($project['id'] ?? 0);
            if ($id > 0) {
                $allowedProjectIds[] = $id;
                $portalProjectNames[$id] = (string)($project['name'] ?? '');
            }
        }

        $resolved = $this->portalTicketListFilter->resolveFromRequest(
            $this->request,
            $scopedProjectId,
            $allowedProjectIds,
        );
        $tickets = $this->portalTicketListFilter->apply($tickets, $resolved);

        return [
            'tickets' => $tickets,
            'currentFilters' => $resolved['currentFilters'],
            'statuses' => Ticket::getStatuses(),
            'priorities' => Ticket::getPriorities(),
            ...$this->categoryTemplateParams(true),
            'portalProjects' => $portalProjects,
            'portalProjectNames' => $portalProjectNames,
            'portalShowProjectColumn' => $scopedProjectId === null && count($portalProjects) > 1,
            'scopedProjectId' => $scopedProjectId,
            'ticketsListHasActiveFilters' => $this->portalTicketListFilter->hasActiveFilters($resolved['currentFilters']),
            'filterBaseUrl' => $filterBaseUrl,
        ];
    }

    /**
     * Projects referenced by a shown ticket set (#31) — the honest option
     * pool for the portal project filter/name map for non-portal-scoped
     * actors: options can only come from tickets the list actually renders.
     *
     * @param array<int, Ticket> $tickets
     * @return list<array<string, mixed>>
     */
    private function projectsForTickets(array $tickets): array
    {
        $projects = [];
        $seen = [];
        foreach ($tickets as $ticket) {
            $raw = $ticket->getProjectId();
            $projectId = ($raw === null || $raw === '') ? null : (int) $raw;
            if ($projectId === null || $projectId <= 0 || isset($seen[$projectId])) {
                continue;
            }
            $seen[$projectId] = true;
            $project = $this->projectService->getProject($projectId);
            if (is_array($project)) {
                $projects[] = $project;
            }
        }
        return $projects;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildAccessiblePortalProjects(): array
    {
        $accessibleProjectIds = $this->permissionService->getAccessibleProjectIds();
        if ($accessibleProjectIds === null || $accessibleProjectIds === []) {
            return [];
        }

        $projects = [];
        foreach ($accessibleProjectIds as $projectId) {
            $id = $this->normalizeOptionalPositiveInt($projectId);
            if ($id === false || $id === null) {
                continue;
            }
            $project = $this->projectService->getProject($id);
            if ($project !== null && (!isset($project['active']) || (int)$project['active'] === 1)) {
                $projects[] = $project;
            }
        }

        return $projects;
    }

    /**
     * @return int|null|false int for valid positive IDs, null when empty, false when invalid
     */
    private function normalizeOptionalPositiveInt(mixed $value): int|null|false
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value > 0 ? $value : false;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            if (!ctype_digit($trimmed)) {
                return false;
            }
            $parsed = (int)$trimmed;
            return $parsed > 0 ? $parsed : false;
        }

        return false;
    }

    /**
     * @param mixed $projectIds
     * @return list<int>
     */
    private function normalizeProjectIdList(mixed $projectIds): array
    {
        if (!is_array($projectIds)) {
            return [];
        }

        $normalized = [];
        foreach ($projectIds as $projectId) {
            $id = $this->normalizeOptionalPositiveInt($projectId);
            if ($id !== null && $id !== false) {
                $normalized[] = $id;
            }
        }
        return $normalized;
    }

    /**
     * Resolve comment author label for portal templates (ARCH-21: no IUserManager in views).
     */
    private function resolveCommentAuthorDisplayName(\OCA\Ticketcheck\Db\Comment $comment): string
    {
        $authorName = (string)($comment->getAuthorName() ?? '');
        if (trim($authorName) !== '') {
            return $authorName;
        }

        $userId = $comment->getUserId();
        if ($userId) {
            // portal:<id> actors resolve via the identity table — never leak
            // the raw actor string into the UI (spec §9.3 display model).
            if (\OCA\Ticketcheck\Service\PortalActorResolver::isIdentityActor($userId)
                && $this->guestIdentities !== null) {
                $identityId = \OCA\Ticketcheck\Service\PortalActorResolver::identityIdForActor($userId);
                $identity = $identityId !== null ? $this->guestIdentities->find($identityId) : null;
                if ($identity !== null) {
                    return (string)$identity->getDisplayName();
                }
            }
            $user = $this->userManager->get($userId);
            if ($user !== null) {
                $display = (string)($user->getDisplayName() ?? '');
                if (trim($display) !== '') {
                    return $display;
                }

                return $userId;
            }
        }

        return $this->portalL10n()->t('unknown');
    }

    /**
     * Enforce the same daily activity ceiling as ticket creation (tickets + replies).
     * Callers that mutate under withGuestActivityGate should re-check inside the gate;
     * this helper is a fast-fail for early returns before acquiring the gate.
     */
    /**
     * Re-check the portal activity ceiling under the exclusive guest gate, then run $action.
     *
     * $extraSlots reserves capacity for bundled side-effects (e.g. attachments on the
     * same request) so create/reply + N files cannot exceed the daily ceiling.
     *
     * @template T
     * @param callable(): T $action
     * @return T|JSONResponse
     */
    private function runGuestPortalActionWithRateLimit(\OCP\IL10N $l, callable $action, int $extraSlots = 0): mixed
    {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return $action();
        }

        $userId = $user->getUID();
        $rateLimited = false;
        $extraSlots = max(0, $extraSlots);
        try {
            $result = $this->ticketService->withGuestActivityGate($userId, function () use ($userId, &$rateLimited, $action, $extraSlots) {
                $since = new \DateTime('-24 hours');
                $recentCount = $this->ticketService->countRecentPortalActionsByUser($userId, $since);
                $slotsNeeded = 1 + $extraSlots;
                if (!$this->permissionService->checkRateLimit($recentCount + $slotsNeeded - 1)) {
                    $rateLimited = true;
                    return null;
                }
                return $action();
            });
        } catch (\InvalidArgumentException $e) {
            // Upload batch failure keeps its legacy 400; workflow-lock contention
            // is the only InvalidArgumentException that may become 429. Validation
            // errors from the action itself must propagate unchanged.
            if ($e->getMessage() === 'file_upload_failed_try_again') {
                return new JSONResponse([
                    'success' => false,
                    'error' => $l->t('file_upload_failed_try_again'),
                    'message' => $l->t('file_upload_failed_try_again'),
                ], 400);
            }
            if (!TicketWorkflowLock::isContention($e)) {
                throw $e;
            }
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('too_many_requests'),
                'message' => $l->t('too_many_requests'),
            ], 429);
        }

        if ($rateLimited) {
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('too_many_requests'),
                'message' => $l->t('too_many_requests'),
            ], 429);
        }

        if ($result === null) {
            // The gate closure's only null path is the rate-limit branch above —
            // anything else means the action produced no response; fail loudly
            // instead of leaking a null where a response is contractually due.
            return new JSONResponse([
                'success' => false,
                'error' => $l->t('an_error_occurred'),
                'message' => $l->t('an_error_occurred'),
            ], 500);
        }

        return $result;
    }

}
