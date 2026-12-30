<?php

declare(strict_types=1);

/**
 * Ticket controller for helpdesk app
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Controller;

use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\TicketCategoryService;
use OCA\Ticketcheck\Service\TicketResourceService;
use OCA\Ticketcheck\Exception\IllegalStatusTransitionException;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\TicketNotificationDispatcher;
use OCA\Ticketcheck\Service\MergeService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\DeletionService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCA\Ticketcheck\Service\TicketAssigneeService;
use OCA\Ticketcheck\Service\TicketLinkService;
use OCA\Ticketcheck\Service\TicketWatcherService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCA\Ticketcheck\Service\SplitService;
use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\CommentLifecycleService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentDisplayHelper;
use OCA\Ticketcheck\Service\ProjectCheckIntegrationService;
use OCA\Ticketcheck\Service\Export\ExportQueryHelper;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Exception\AppAccessDeniedException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

/**
 * Controller for ticket operations
 *
 * unique-conflict:ok — the ->update()/->store() tokens the write-path gate
 * flags here are controller-action delegates ($this->update($id) calls the
 * action method below), not DB write executions. Ticket row writes live in
 * TicketService/the mappers under TicketWorkflowLock + REASON_UNIQUE catches.
 */
class TicketController extends Controller
{
    use CSPTrait;
    use PageRenderTrait;
    private TicketService $ticketService;
    private PermissionService $permissionService;
    private MergeService $mergeService;
    private ProjectService $projectService;
    private DeletionService $deletionService;
    private TicketMapper $ticketMapper;
    private AttachmentMapper $attachmentMapper;
    private IURLGenerator $urlGenerator;
    private IUserSession $userSession;
    private SafeFilenameService $safeFilenameService;
    private IFactory $l10nFactory;
    private IConfig $config;
    private IGroupManager $groupManager;
    private IUserManager $userManager;
    private LoggerInterface $logger;
    private TicketLinkService $ticketLinkService;
    private TicketWatcherService $ticketWatcherService;
    private SplitService $splitService;
    private ActivityEventService $activityEventService;
    private AttachmentUploadService $attachmentUploadService;
    private LocaleFormatService $localeFormat;
    private NavigationContextService $navigationContext;
    private FrontEndAssetService $frontEndAssets;
    private AttachmentDeliveryService $attachmentDelivery;
    private ?CommentLifecycleService $commentLifecycle;
    private ?\OCA\Ticketcheck\Db\CommentMoveMapper $commentMoveMapper;
    private ?TicketCategoryService $ticketCategories;
    private ?TicketResourceService $ticketResources;
    private ?TicketNotificationDispatcher $notificationDispatcher;
    private ?\OCA\Ticketcheck\Service\GuestIdentityService $guestIdentities = null;
    private ?\OCA\Ticketcheck\Service\GuestInviteService $guestInvite = null;

    public function __construct(
        string $appName,
        IRequest $request,
        TicketService $ticketService,
        PermissionService $permissionService,
        MergeService $mergeService,
        ProjectService $projectService,
        DeletionService $deletionService,
        TicketMapper $ticketMapper,
        AttachmentMapper $attachmentMapper,
        IURLGenerator $urlGenerator,
        IUserSession $userSession,
        SafeFilenameService $safeFilenameService,
        IFactory $l10nFactory,
        IConfig $config,
        IGroupManager $groupManager,
        IUserManager $userManager,
        LoggerInterface $logger,
        TicketLinkService $ticketLinkService,
        TicketWatcherService $ticketWatcherService,
        SplitService $splitService,
        ActivityEventService $activityEventService,
        AttachmentUploadService $attachmentUploadService,
        LocaleFormatService $localeFormat,
        NavigationContextService $navigationContext,
        FrontEndAssetService $frontEndAssets,
        AttachmentDeliveryService $attachmentDelivery,
        ?CommentLifecycleService $commentLifecycle = null,
        ?\OCA\Ticketcheck\Db\CommentMoveMapper $commentMoveMapper = null,
        ?TicketCategoryService $ticketCategories = null,
        ?TicketResourceService $ticketResources = null,
        ?TicketNotificationDispatcher $notificationDispatcher = null,
        ?\OCA\Ticketcheck\Service\GuestIdentityService $guestIdentities = null,
        ?\OCA\Ticketcheck\Service\GuestInviteService $guestInvite = null,
        private readonly ?TicketAssigneeService $assigneeService = null,
        private readonly ?\OCA\Ticketcheck\Service\TicketStatusService $ticketStatuses = null,
        private readonly ?\OCA\Ticketcheck\Service\TicketFilesAttachmentService $filesAttachments = null,
        private readonly ?ProjectCheckIntegrationService $projectCheckIntegration = null,
        private readonly ?\OCA\Ticketcheck\Service\CommentAttachmentUploadService $commentAttachmentUploads = null,
    ) {
        $this->guestIdentities = $guestIdentities;
        $this->guestInvite = $guestInvite;
        parent::__construct($appName, $request);
        $this->ticketService = $ticketService;
        $this->permissionService = $permissionService;
        $this->mergeService = $mergeService;
        $this->projectService = $projectService;
        $this->deletionService = $deletionService;
        $this->ticketMapper = $ticketMapper;
        $this->attachmentMapper = $attachmentMapper;
        $this->urlGenerator = $urlGenerator;
        $this->userSession = $userSession;
        $this->safeFilenameService = $safeFilenameService;
        $this->l10nFactory = $l10nFactory;
        $this->config = $config;
        $this->groupManager = $groupManager;
        $this->userManager = $userManager;
        $this->logger = $logger;
        $this->ticketLinkService = $ticketLinkService;
        $this->ticketWatcherService = $ticketWatcherService;
        $this->splitService = $splitService;
        $this->activityEventService = $activityEventService;
        $this->attachmentUploadService = $attachmentUploadService;
        $this->localeFormat = $localeFormat;
        $this->navigationContext = $navigationContext;
        $this->frontEndAssets = $frontEndAssets;
        $this->attachmentDelivery = $attachmentDelivery;
        $this->commentLifecycle = $commentLifecycle;
        $this->commentMoveMapper = $commentMoveMapper;
        $this->ticketCategories = $ticketCategories;
        $this->ticketResources = $ticketResources;
        $this->notificationDispatcher = $notificationDispatcher;
    }

    /**
     * @return array{statuses:list<string>, statusCatalog:list<array<string,mixed>>, statusOptions:list<array<string,mixed>>, statusLabelMap:array<string,string>}
     */
    private function ticketStatusTemplateContext(bool $includeDisabled = true): array
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->ticketStatuses !== null) {
            try {
                $catalog = $this->ticketStatuses->listDtos($this->currentLocale());
            } catch (\Throwable) {
                $catalog = [];
            }
            if (!is_array($catalog)) { $catalog = []; }
            $catalog = array_values(array_filter($catalog, static fn(mixed $s): bool => is_array($s) && isset($s['key'])));
            $options = $includeDisabled ? $catalog : array_values(array_filter($catalog, static fn(array $s): bool => !empty($s['enabled'])));
            $labelMap = [];
            foreach ($catalog as $s) {
                $k = (string)($s['key'] ?? '');
                if ($k !== '') { $labelMap[$k] = (string)($s['label'] ?? $k); }
            }
            foreach (['open' => 'new', 'working' => 'in_progress', 'inprogress' => 'in_progress', 'waiting_customer' => 'waiting', 'resolved' => 'done', 'closed' => 'done'] as $alias => $target) {
                if (!isset($labelMap[$alias]) && isset($labelMap[$target])) { $labelMap[$alias] = $labelMap[$target]; }
            }
            if ($catalog !== []) {
                return [
                    'statuses' => array_values(array_map(static fn(array $s): string => (string)$s['key'], $options)),
                    'statusCatalog' => $catalog,
                    'statusOptions' => $options,
                    'statusLabelMap' => $labelMap,
                ];
            }
        }
        $legacy = ['new','in_progress','waiting','done'];
        $labels = ['new'=>$l->t('new'),'in_progress'=>$l->t('in_progress'),'waiting'=>$l->t('waiting'),'done'=>$l->t('status_done')];
        $catalog = [];
        foreach ($legacy as $i => $k) { $catalog[] = ['key'=>$k,'label'=>$labels[$k] ?? $k,'stateClass'=>($k==='done'?'closed':($k==='waiting'?'waiting':'open')),'enabled'=>true,'builtin'=>true,'position'=>$i,'ticketCount'=>0]; }
        return ['statuses'=>$legacy,'statusCatalog'=>$catalog,'statusOptions'=>$catalog,'statusLabelMap'=>$labels];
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

    /**
     * Dynamic ticket-category payload for templates.
     *
     * - `categories`: `[{key,label}]` option pairs — enabled-only for
     *   ticket forms, including disabled ones for filters so historic
     *   tickets stay filterable.
     * - `categoryLabelMap`: key → resolved display label for rendering a
     *   ticket's stored category (kanban, rows, detail).
     *
     * Falls back to the legacy static enum when the registry service is
     * not wired (unit tests constructing the controller manually).
     *
     * @return array{categories: list<array{key:string,label:string}>, categoryLabelMap: array<string,string>}
     */
    private function categoryTemplateParams(bool $includeDisabled = false): array
    {
        if ($this->ticketCategories !== null) {
            return [
                'categories' => $this->ticketCategories->options(null, $includeDisabled),
                'categoryLabelMap' => $this->ticketCategories->labelMap(),
            ];
        }
        $l = $this->l10nFactory->get($this->appName);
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

    protected function getPageL10n(): \OCP\IL10N
    {
        return $this->l10nFactory->get($this->appName);
    }

    protected function getNavigationContextService(): NavigationContextService
    {
        return $this->navigationContext;
    }

    /**
     * @return array{
     *   dbFilters: array<string, mixed>,
     *   currentFilters: array{
     *     status: string,
     *     priority: string,
     *     category: string,
     *     assigned_to: string,
     *     project_id: string,
     *     customer_id: string,
     *     search: string,
     *     hide_done: string
     *   },
     *   status: string,
     *   search: string
     * }
     */
    private function resolveTicketListFiltersFromRequest(): array
    {
        $status = (string) $this->request->getParam('status', '');
        $priority = (string) $this->request->getParam('priority', '');
        $category = (string) $this->request->getParam('category', '');
        $resource = (string) $this->request->getParam('resource', '');
        $assignedTo = (string) $this->request->getParam('assigned_to', '');
        $projectId = (string) $this->request->getParam('project_id', '');
        $customerId = (string) $this->request->getParam('customer_id', '');
        $search = (string) $this->request->getParam('search', '');
        $hideDone = (string) $this->request->getParam('hide_done', '1');
        $team = (string) $this->request->getParam('team', '');

        $filters = [];
        if ($status !== '') {
            if (strpos($status, ',') !== false) {
                $statusArray = array_map('trim', explode(',', $status));
                $normalizedStatuses = [];
                $map = [
                    'open' => 'new',
                    'in_progress' => 'in_progress',
                    'inprogress' => 'in_progress',
                    'working' => 'in_progress',
                    'waiting_customer' => 'waiting',
                    'resolved' => 'done',
                    'closed' => 'done',
                ];
                foreach ($statusArray as $s) {
                    $normalizedStatuses[] = $map[$s] ?? $s;
                }
                $filters['status_in'] = $normalizedStatuses;
            } elseif ($status === 'open') {
                $filters['status_in'] = ['new', 'in_progress', 'waiting'];
            } else {
                $map = [
                    'open' => 'new',
                    'in_progress' => 'in_progress',
                    'inprogress' => 'in_progress',
                    'working' => 'in_progress',
                    'waiting_customer' => 'waiting',
                    'resolved' => 'done',
                    'closed' => 'done',
                ];
                $filters['status'] = $map[$status] ?? $status;
            }
        }
        if ($priority !== '') {
            $filters['priority'] = $priority;
        }
        if ($category !== '') {
            $filters['category'] = $category;
        }
        if ($resource !== '') {
            $rk = strtolower(trim($resource));
            if ($rk !== '' && $this->ticketResources !== null) {
                // Filter resolves to an id set — includes disabled/deleted
                // keys' historic tickets via the map table itself.
                $filters['ticket_ids_in'] = $this->ticketResources->ticketIdsUsing($rk);
            }
        }
        if ($assignedTo !== '') {
            $filters['assigned_to'] = $assignedTo;
        }
        if ($projectId !== '') {
            $filters['project_id'] = $projectId;
        }
        if ($customerId !== '') {
            $filters['customer_id'] = $customerId;
        }
        if ($team === 'mine' && $this->assigneeService !== null) {
            // "My team tickets": tickets queued on a group the actor belongs
            // to. Resolves to an id set — fail-closed empty (no groups → no
            // rows, never an unfiltered list).
            $actorUser = $this->userSession->getUser();
            $gids = $actorUser !== null ? $this->groupManager->getUserGroupIds($actorUser) : [];
            $teamIds = $gids !== [] ? $this->assigneeService->getTeamTicketIdsForGroups($gids) : [];
            $filters['ticket_ids_in'] = isset($filters['ticket_ids_in'])
                ? array_values(array_intersect($filters['ticket_ids_in'], $teamIds))
                : $teamIds;
        }

        // #42: "hide done" must exclude every closed-state key, not only the
        // canonical "done": legacy rows may carry resolved/closed and custom
        // closed statuses exist in the registry. Otherwise those tickets leak
        // into the Kanban Done column and the collapsed rail never appears.
        $closedKeys = $this->hideDoneClosedStatusKeys();
        $explicitStatusKeys = [];
        if (isset($filters['status'])) {
            $explicitStatusKeys[] = (string) $filters['status'];
        }
        if (isset($filters['status_in'])) {
            foreach ($filters['status_in'] as $explicit) {
                $explicitStatusKeys[] = (string) $explicit;
            }
        }
        $isFilteringByClosed = array_intersect($explicitStatusKeys, $closedKeys) !== [];

        if ($hideDone === '1' && !$isFilteringByClosed) {
            if (isset($filters['status_in'])) {
                $filters['status_in'] = array_values(array_diff($filters['status_in'], $closedKeys));
                if ($filters['status_in'] === []) {
                    unset($filters['status_in']);
                }
            }
            if (!isset($filters['status_in'])) {
                $filters['status_not_in'] = $closedKeys;
            }
        }

        return [
            'dbFilters' => $filters,
            'currentFilters' => [
                'status' => $status,
                'priority' => $priority,
                'category' => $category,
                'resource' => $resource,
                'assigned_to' => $assignedTo,
                'project_id' => $projectId,
                'customer_id' => $customerId,
                'search' => $search,
                'hide_done' => $hideDone,
                'team' => $team,
            ],
            'status' => $status,
            'search' => $search,
        ];
    }

    /**
     * Status keys that represent a closed/done ticket for the hide-done
     * filter: the registry's closed-state keys (which includes the canonical
     * done and any custom closed status) plus the legacy resolved/closed
     * aliases. Falls back to the known static set if the registry is absent
     * or unreadable.
     *
     * @return list<string>
     */
    private function hideDoneClosedStatusKeys(): array
    {
        $fallback = ['done', 'resolved', 'closed'];
        if ($this->ticketStatuses === null) {
            return $fallback;
        }
        try {
            $keys = $this->ticketStatuses->closedKeys(true);
            $keys = array_values(array_unique(array_map('strval', $keys)));
            return $keys !== [] ? $keys : $fallback;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }

    /**
     * Staff ticket-list scope (#18): null = unrestricted (global overview),
     * [] = denied, list = project-only staff confined to their effective
     * projects. Single resolver so HTML list, kanban, apiIndex and the
     * filter-option search can never drift apart.
     *
     * @return list<int>|null
     */
    private function staffTicketListScope(): ?array
    {
        $uid = (string) ($this->permissionService->getCurrentUserId() ?? '');
        if ($uid === '' || $this->permissionService->isGuest()) {
            return [];
        }
        if ($this->permissionService->canViewHelpdeskOverview($uid)) {
            return null;
        }
        if (!$this->permissionService->canViewStaffTicketList($uid)) {
            return [];
        }
        return $this->permissionService->getStaffTicketListProjectIds($uid) ?? [];
    }

    private function canAccessStaffTicketList(): bool
    {
        $uid = (string) ($this->permissionService->getCurrentUserId() ?? '');
        if ($uid === '' || $this->permissionService->isGuest()) {
            return false;
        }
        // Global-overview users qualify directly; project-only staff (#18)
        // qualify via effective project membership and are confined by
        // staffTicketListScope(). Checking overview first keeps existing
        // overview-gated callers/tests on the exact same path.
        return $this->permissionService->canViewHelpdeskOverview($uid)
            || $this->permissionService->canViewStaffTicketList($uid);
    }

    private function isStaffTicketListDenied(): bool
    {
        // Denied = neither global overview nor scoped staff-list access.
        // A project-only member of zero projects also lands here via
        // canViewStaffTicketList()=false, so [] is the deny signal at the
        // gate; the list itself then simply renders empty.
        return !$this->canAccessStaffTicketList();
    }

    /**
     * Intersect requested filters with the staff-list project scope (#18).
     * A requested project outside the scope collapses to the empty set —
     * never an unfiltered list, never that project's rows.
     *
     * @param array<string, mixed> $dbFilters
     * @return array<string, mixed>
     */
    private function applyStaffTicketScopeToFilters(array $dbFilters): array
    {
        $scopeIds = $this->staffTicketListScope();
        if ($scopeIds === null) {
            return $dbFilters;
        }
        if (isset($dbFilters['project_id']) && $dbFilters['project_id'] !== '') {
            $requested = (int)$dbFilters['project_id'];
            $dbFilters['project_ids'] = in_array($requested, $scopeIds, true) ? [$requested] : [];
            return $dbFilters;
        }
        $dbFilters['project_ids'] = $scopeIds;
        return $dbFilters;
    }

    /**
     * Defense-in-depth row filter for scoped lists (#18): even if a mapper
     * path ignored the scope filter, rows outside the member projects (and
     * no-project rows, which canViewTicket denies project members anyway)
     * never reach the template.
     *
     * @param array<int, Ticket> $tickets
     * @param list<int>|null $scopeIds
     * @return array<int, Ticket>
     */
    private function filterTicketsToStaffScope(array $tickets, ?array $scopeIds): array
    {
        if ($scopeIds === null) {
            return $tickets;
        }
        return array_values(array_filter($tickets, static function (Ticket $ticket) use ($scopeIds): bool {
            $pid = $ticket->getProjectId();
            return $pid !== null && $pid !== '' && in_array((int)$pid, $scopeIds, true);
        }));
    }

    /**
     * @param array<string, mixed> $dbFilters
     * @return array<int, Ticket>
     */
    private function fetchTicketsForListFilters(array $dbFilters, string $search, int $limit = 500): array
    {
        $scopeIds = $this->staffTicketListScope();
        $dbFilters = $this->applyStaffTicketScopeToFilters($dbFilters);

        if ($search !== '') {
            $tickets = $this->ticketMapper->search($search, $dbFilters);
        } elseif ($dbFilters !== []) {
            $tickets = $this->ticketMapper->search('', $dbFilters);
        } else {
            $tickets = $this->ticketMapper->findAll($limit);
        }

        return $this->filterTicketsToStaffScope($tickets, $scopeIds);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTicketListTemplateParams(string $ticketsFilterRoute, int $ticketLimit = 100): array
    {
        $resolved = $this->resolveTicketListFiltersFromRequest();
        $tickets = $this->fetchTicketsForListFilters($resolved['dbFilters'], $resolved['search'], $ticketLimit);
        $projectsAndCustomers = $this->resolveEditableProjectsAndCustomers();

        $statusCtx = $this->ticketStatusTemplateContext();
        $params = [
            'tickets' => $tickets,
            'ticketResourceMap' => $this->ticketResources !== null
                ? $this->ticketResources->pairsMapForTickets(array_values(array_map(static fn (\OCA\Ticketcheck\Db\Ticket $t) => (int)$t->getId(), $tickets)))
                : [],
            // +N co-assignee badges (TC-MULTI-ASSIGN): uid → display name, per ticket.
            'coAssigneeMap' => $this->assigneeService?->getCoAssigneesWithDisplayForTickets(
                array_values(array_map(static fn (\OCA\Ticketcheck\Db\Ticket $t) => (int)$t->getId(), $tickets))
            ) ?? [],
            // Primary assignee labels (#35): uid → display name — raw UIDs are
            // opaque on OIDC/LDAP backends; fall back to the uid for ghosts.
            'assigneeNameMap' => $this->assigneeNameMap($tickets),
            'statuses' => $statusCtx['statuses'],
            'statusCatalog' => $statusCtx['statusCatalog'],
            'statusOptions' => $statusCtx['statusOptions'],
            'statusLabelMap' => $statusCtx['statusLabelMap'],
            'priorities' => Ticket::getPriorities(),
            // Filters include disabled categories — historic tickets stay filterable.
            ...$this->categoryTemplateParams(true),
                    ...$this->resourceTemplateParams(null),
            'projects' => $projectsAndCustomers['projects'],
            'customers' => $projectsAndCustomers['customers'],
            'currentUser' => $this->userSession->getUser(),
            'isAdmin' => $this->permissionService->canManageSettings(),
            // Staff create form stays global-overview-only (#18): scoped
            // project members must not be offered a dead create path.
            'canCreateTicket' => $this->permissionService->canViewHelpdeskOverview(
                (string) ($this->permissionService->getCurrentUserId() ?? '')
            ),
            'canBulkDelete' => $this->permissionService->canBulkDeleteTickets(),
            'currentFilters' => $resolved['currentFilters'],
            'assignedToFilterOption' => $this->assignedToFilterOption($resolved['currentFilters']['assigned_to'] ?? ''),
            'ticketsFilterRoute' => $ticketsFilterRoute,
        ];

        return array_merge($params, $this->buildTicketExportUrls($resolved['currentFilters']));
    }

    /**
     * Selected-assignee option for the list/kanban filter combobox when the
     * applied `assigned_to` value is an arbitrary user id. The template already
     * renders the fixed options (anyone / unassigned / current user); this
     * resolves any other uid to its display name so the applied filter stays
     * visible. Unknown or deleted users keep the raw id as label — the filter
     * remains honest and removable rather than silently dropping to "anyone".
     *
     * @return array{value: string, label: string}|null
     */
    private function assignedToFilterOption(string $assignedTo): ?array
    {
        if ($assignedTo === '' || $assignedTo === TicketMapper::ASSIGNED_TO_UNASSIGNED) {
            return null;
        }
        $currentUid = $this->userSession->getUser()?->getUID();
        if ($currentUid !== null && $assignedTo === $currentUid) {
            return null;
        }
        $user = $this->userManager->get($assignedTo);
        return [
            'value' => $assignedTo,
            'label' => $user !== null ? $user->getDisplayName() : $assignedTo,
        ];
    }

    /**
     * @param array<string,mixed> $currentFilters
     * @return array<string,mixed>
     */
    private function buildTicketExportUrls(array $currentFilters): array
    {
        if (!$this->permissionService->canExportData()) {
            return [];
        }

        $helper = new ExportQueryHelper();
        $exportIndex = $this->urlGenerator->linkToRoute('ticketcheck.export.index');

        return [
            'exportIndexUrl' => $exportIndex,
            'exportAllTicketsUrl' => $exportIndex . '?entity=tickets&scope=all',
            'exportFilteredTicketsUrl' => $exportIndex . $helper->buildExportIndexQuery(
                $helper->ticketListFiltersToExportParams($currentFilters)
            ),
        ];
    }

    /**
     * List all tickets
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse
    {
        if ($this->permissionService->isGuest()) {
            return new TemplateResponse($this->appName, 'redirect', [
                'url' => $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.index'),
                'l' => $this->l10nFactory->get('ticketcheck'),
            ]);
        }
        if ($this->isStaffTicketListDenied()) {
            $l = $this->l10nFactory->get('ticketcheck');
            $denied = new TemplateResponse($this->appName, 'error', [
                'message' => $l->t('access_denied_agent_admin_required'),
                'error' => $l->t('access_denied'),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
            ]);
            $denied->setStatus(Http::STATUS_FORBIDDEN);
            return $denied;
        }

        $l = $this->l10nFactory->get('ticketcheck');
        $scopeLine = $this->staffTicketListScope() === null
            ? $l->t('scope_all_projects')
            : $l->t('scope_my_projects');

        $response = $this->renderAppPage(
            'tickets',
            $this->buildTicketListTemplateParams('ticketcheck.ticket.index', 100),
            'tickets',
            $l->t('all_tickets'),
            $l->t('view_and_manage_requests'),
            'tickets',
            'staff',
            ['contextLine' => $scopeLine],
        );

        return $this->configureCSPWithNonce($response, 'main');
    }

    /**
     * Show Kanban board view
     *
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function kanban(): TemplateResponse
    {
        if ($this->permissionService->isGuest()) {
            return new TemplateResponse($this->appName, 'redirect', [
                'url' => $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.index'),
                'l' => $this->l10nFactory->get('ticketcheck'),
            ]);
        }
        if ($this->isStaffTicketListDenied()) {
            $l = $this->l10nFactory->get('ticketcheck');
            $denied = new TemplateResponse($this->appName, 'error', [
                'message' => $l->t('access_denied_kanban_agent_required'),
                'error' => $l->t('access_denied'),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
            ]);
            $denied->setStatus(Http::STATUS_FORBIDDEN);
            return $denied;
        }

        $l = $this->getPageL10n();
        $scopeLine = $this->staffTicketListScope() === null
            ? $l->t('scope_all_projects')
            : $l->t('scope_my_projects');

        $response = $this->renderAppPage(
            'tickets-kanban',
            $this->buildTicketListTemplateParams('ticketcheck.ticket.kanban', 500),
            'tickets-kanban',
            $l->t('kanban_board'),
            $l->t('view_and_manage_requests'),
            'tickets-kanban',
            'staff',
            ['contextLine' => $scopeLine],
        );

        return $this->configureCSPWithNonce($response, 'main');
    }

    /**
     * Ticket-detail time-capture visibility (#21): the admin toggle is the
     * single source of truth. When the integration service is not wired
     * (unit tests), fall back to the same strict app-value check it uses —
     * anything other than '1' hides the panel server-side, so no markup,
     * dialogs, or API refresh ship to the browser when disabled.
     */
    private function isTimeCaptureEnabledForTicketDetail(): bool
    {
        if ($this->projectCheckIntegration !== null) {
            return $this->projectCheckIntegration->isTimeCaptureEnabled();
        }
        try {
            $service = \OCP\Server::get(ProjectCheckIntegrationService::class);
            if ($service instanceof ProjectCheckIntegrationService) {
                return $service->isTimeCaptureEnabled();
            }
        } catch (\Throwable) {
            // DI unavailable outside a booted Nextcloud — config fallback below.
        }
        return (string)$this->config->getAppValue('ticketcheck', 'timecapture_enabled', '1') === '1';
    }

    /**
     * Show ticket detail
     *
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(int $id): TemplateResponse|RedirectResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $ticket = $this->ticketMapper->find($id);
        } catch (\OCP\AppFramework\Db\DoesNotExistException|\OCP\AppFramework\Db\MultipleObjectsReturnedException) {
            $notFound = new TemplateResponse($this->appName, 'error', [
                'message' => $l->t('ticket_not_found'),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
                'isAdmin' => $this->permissionService->canManageSettings(),
            ]);
            $notFound->setStatus(Http::STATUS_NOT_FOUND);
            return $notFound;
        } catch (\Throwable $e) {
            $this->logger->error('Ticket detail lookup failed', ['ticket_id' => $id, 'exception' => $e]);
            $error = new TemplateResponse($this->appName, 'error', [
                'message' => $l->t('an_error_occurred'),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
                'isAdmin' => $this->permissionService->canManageSettings(),
            ]);
            $error->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
            return $error;
        }

        try {
            // Check permissions (project-aware for agents with limited project access)
            if (!$this->permissionService->canViewTicketWithProjectAccess($ticket)) {
                $denied = new TemplateResponse($this->appName, 'error', [
                    'message' => $l->t('access_denied'),
                    'l' => $l,
                    'urlGenerator' => $this->urlGenerator,
                    'isAdmin' => $this->permissionService->canManageSettings(),
                ]);
                $denied->setStatus(Http::STATUS_FORBIDDEN);
                return $denied;
            }

            // Comments/attachments live on the survivor after merge — send the user there.
            if ($ticket->getMergedIntoId() !== null) {
                try {
                    $survivor = $this->ticketService->getActiveTicket($id);
                } catch (\Throwable $e) {
                    $this->logger->error('Merged ticket survivor lookup failed', [
                        'ticket_id' => $id,
                        'exception' => $e,
                    ]);
                    $error = new TemplateResponse($this->appName, 'error', [
                        'message' => $l->t('an_error_occurred'),
                        'l' => $l,
                        'urlGenerator' => $this->urlGenerator,
                        'isAdmin' => $this->permissionService->canManageSettings(),
                    ]);
                    $error->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
                    return $error;
                }
                $survivorId = (int) $survivor->getId();
                if ($survivorId !== $id
                    && $this->permissionService->canViewTicketWithProjectAccess($survivor)) {
                    return new RedirectResponse(
                        $this->urlGenerator->linkToRoute('ticketcheck.ticket.show', ['id' => $survivorId])
                    );
                }
            }

            // Get comments — staff thread includes tombstones for context
            // (US-A04 AC-2); non-staff surfaces use the default filtered list.
            $includeInternal = $this->permissionService->canViewInternalNotes($ticket);
            $comments = $this->ticketService->getComments($id, $includeInternal, true);

            // Get ticket-level attachments (not linked to specific comments)
            $ticketAttachments = $this->ticketService->getAttachments($id);
            $attachments = array_filter($ticketAttachments, function ($attachment) {
                return $attachment->getCommentId() === null;
            });

            // Get comment-level attachments for each comment + lifecycle caps
            $commentsWithAttachments = [];
            $threadItems = [];
            foreach ($comments as $comment) {
                $isDeleted = $comment->getDeletedAt() !== null;
                $commentAttachments = $isDeleted
                    ? []
                    : $this->attachmentMapper->findByCommentId($comment->getId());
                $commentData = [
                    'comment' => $comment,
                    'attachments' => $commentAttachments,
                    'deleted' => $isDeleted,
                    'deletedByName' => $isDeleted ? $this->displayNameForUid($comment->getDeletedBy()) : null,
                    'editedAt' => $comment->getEditedAt(),
                    'editedByName' => $comment->getEditedBy() !== null
                        ? $this->displayNameForUid($comment->getEditedBy()) : null,
                    'movedFrom' => $this->movedFromBadge($comment),
                    'canEdit' => !$isDeleted && $this->permissionService->canEditComment($comment, $ticket),
                    'canDelete' => !$isDeleted && $this->permissionService->canDeleteComment($comment, $ticket),
                    'toggleTarget' => !$isDeleted
                        ? $this->commentToggleTarget($comment, $ticket) : null,
                    'canPurge' => $isDeleted && $this->permissionService->isHelpdeskAdmin(),
                ];
                $commentsWithAttachments[] = $commentData;
                $threadItems[] = [
                    'type' => 'comment',
                    'time' => $comment->getCreatedAt(),
                    'data' => $commentData,
                ];
            }
            foreach ($this->moveSystemLines($id) as $line) {
                $threadItems[] = $line;
            }
            usort($threadItems, static function (array $a, array $b): int {
                return $a['time'] <=> $b['time'];
            });

            // Get project info if linked
            $project = null;
            if ($ticket->getProjectId()) {
                try {
                    $project = $this->projectService->getProject($ticket->getProjectId());
                } catch (\Throwable $e) {
                    // Do not break ticket detail rendering if related project record is missing.
                    $this->logger->warning('Ticket detail project lookup failed', [
                        'ticket_id' => $id,
                        'project_id' => $ticket->getProjectId(),
                        'exception' => $e,
                    ]);
                    $project = null;
                }
            }

            // Get available agents for assignment
            $availableAgents = [];
            $groupManager = $this->groupManager;
            $userManager = $this->userManager;

                // First: Get project team members (if ticket has a project)
                if ($ticket->getProjectId()) {
                    try {
                        $projectMembers = $this->projectService->getEffectiveProjectMembers($ticket->getProjectId());
                        foreach ($projectMembers as $member) {
                            $availableAgents[$member['user_id']] = [
                                'user_id' => $member['user_id'],
                                'user_name' => $member['user_name'] . ' (Project Team)',
                                'is_project_member' => true,
                            ];
                        }
                    } catch (\Exception $e) {
                        // Project not found or no members
                    }
                }

                // Second: Add all helpdesk admins and agents
                $helpdeskGroups = ['helpdesk_admins', 'helpdesk_agents'];
                foreach ($helpdeskGroups as $groupName) {
                    $group = $groupManager->get($groupName);
                    if ($group) {
                        $groupUsers = $group->getUsers();
                        if (!is_iterable($groupUsers)) {
                            continue;
                        }
                        foreach ($groupUsers as $user) {
                            $userId = $user->getUID();
                            if (!isset($availableAgents[$userId])) {
                                $availableAgents[$userId] = [
                                    'user_id' => $userId,
                                    'user_name' => $user->getDisplayName(),
                                    'is_project_member' => false,
                                ];
                            }
                        }
                    }
                }

                // Fail closed: never fall back to searching all Nextcloud users.
                // Assignees must be helpdesk staff or project members (API allowlist).

                // Sort: Project members first, then others alphabetically
            $availableAgents = array_values($availableAgents);
            usort($availableAgents, function ($a, $b) {
                if ($a['is_project_member'] && !$b['is_project_member']) return -1;
                if (!$a['is_project_member'] && $b['is_project_member']) return 1;
                return strcmp($a['user_name'], $b['user_name']);
            });

            $links = $this->ticketLinkService->getLinksForTicket($id);
            $watchers = $this->ticketWatcherService->getWatchersWithDisplay($id);

            $scopeContext = [
                'projectName' => is_array($project) ? (string)($project['name'] ?? '') : '',
                'scopeTicketRef' => $l->t('ticket_number', [(string)($ticket->getTicketNumber() ?? '')]),
            ];

            $invoicingCheckReceivablesUrl = null;
            $pcCustomerId = 0;
            if (is_array($project) && !empty($project['customer_id'])) {
                $pcCustomerId = (int) $project['customer_id'];
            } elseif ($ticket->getCustomerId()) {
                $pcCustomerId = (int) $ticket->getCustomerId();
            }
            if ($pcCustomerId > 0) {
                try {
                    $appManager = \OCP\Server::get(\OCP\App\IAppManager::class);
                    if ($appManager->isEnabledForUser('invoicecheck')) {
                        $invoicingCheckReceivablesUrl = $this->urlGenerator->linkToRoute(
                            'invoicecheck.page.receivables',
                            ['customerId' => $pcCustomerId],
                        );
                    }
                } catch (\Throwable) {
                    $invoicingCheckReceivablesUrl = null;
                }
            }

            // Geo block + defectcheck backlink (geo-maps spec 2026-12):
            // coords are a stored pair or absent entirely — never half-set.
            $geoLat = $ticket->getGeoLat();
            $geoLng = $ticket->getGeoLng();
            $ticketHasGeo = $geoLat !== null && $geoLng !== null;

            $statusCtx = $this->ticketStatusTemplateContext(true);
            $response = $this->renderAppPage(
                'ticket-detail',
                [
                    'ticket' => $ticket,
                    'timeCaptureEnabled' => $this->isTimeCaptureEnabledForTicketDetail(),
                    'priorities' => Ticket::getPriorities(),
                    'statuses' => $statusCtx['statuses'],
                    'statusCatalog' => $statusCtx['statusCatalog'],
                    'statusOptions' => $statusCtx['statusOptions'],
                    'statusLabelMap' => $statusCtx['statusLabelMap'],
                    ...$this->categoryTemplateParams(true),
                    ...$this->resourceTemplateParams($ticket ?? null),
                    'comments' => $comments,
                    'commentsWithAttachments' => $commentsWithAttachments,
                    'threadItems' => $threadItems,
                    'canMoveItems' => $this->permissionService->canEditTicket($ticket),
                    'maxCommentChars' => 10000,
                    'attachments' => $attachments,
                    'project' => $project,
                    'availableAgents' => $availableAgents,
                    'links' => $links,
                    'watchers' => $watchers,
                    // TC-MULTI-ASSIGN: server-rendered roster state (mirrors
                    // watchers) — without these the template falls back to a
                    // permanent "none yet" empty state on every paint.
                    'coAssignees' => $this->assigneeService?->getCoAssigneesWithDisplay((int)$ticket->getId()) ?? [],
                    'teamRows' => $this->teamRowsForTemplate((int)$ticket->getId()),
                    'claimableTeams' => $this->assigneeService?->getClaimableGroupIds(
                        (int)$ticket->getId(),
                        (string)($this->userSession->getUser()?->getUID() ?? '')
                    ) ?? [],
                    'canEdit' => $this->permissionService->canEditTicket($ticket),
                    'canDelete' => $this->permissionService->canDeleteTicket($ticket),
                    'canComment' => $this->permissionService->canCommentOnTicket($ticket),
                    'filesAttachmentsAvailable' => $this->filesAttachments !== null,
                    'canViewInternal' => $this->permissionService->canViewInternalNotes($ticket),
                    'canCreateInternal' => $this->permissionService->canCreateInternalNotes($ticket),
                    'currentUser' => $this->userSession->getUser(),
                    'invoicingCheckReceivablesUrl' => $invoicingCheckReceivablesUrl,
                    'customerCanInvite' => $this->customerCanInvite($ticket),
                    // Merge redirect flash: count of related records (watchers,
                    // links, surveys) that could not be transferred to this
                    // survivor ticket. Strict digit-parse — anything else is 0.
                    'mergeDropped' => (function (): int {
                        $raw = (string) $this->request->getParam('merge_dropped', '');
                        return ($raw !== '' && ctype_digit($raw)) ? (int) $raw : 0;
                    })(),
                    'ticketHasGeo' => $ticketHasGeo,
                    'geoLat' => $geoLat,
                    'geoLng' => $geoLng,
                    'geoOsmUrl' => $ticketHasGeo
                        ? 'https://www.openstreetmap.org/?mlat='
                            . number_format((float)$geoLat, 6, '.', '')
                            . '&mlon=' . number_format((float)$geoLng, 6, '.', '')
                            . '#map=18/' . number_format((float)$geoLat, 6, '.', '')
                            . '/' . number_format((float)$geoLng, 6, '.', '')
                        : null,
                    'defectReportUrl' => $this->defectReportUrlFor($ticket),
                ],
                'ticket-detail',
                (string)($ticket->getTitle() ?? ''),
                '',
                'ticket-detail',
                'staff',
                $scopeContext,
            );

            // Apply CSP policy for main app context (required for file uploads
            // and inline styles) — geo pages also need the OSM tile origin in
            // img-src (fixed single-host template, no wildcard).
            return $this->configureCSPWithNonce(
                $response,
                'main',
                $ticketHasGeo ? ['https://tile.openstreetmap.org'] : []
            );
        } catch (\Throwable $e) {
            $this->logger->error('Ticket detail render failed', ['ticket_id' => $id, 'exception' => $e]);
            $error = new TemplateResponse($this->appName, 'error', [
                'message' => $l->t('an_error_occurred'),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
                'isAdmin' => $this->permissionService->canManageSettings(),
            ]);
            $error->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
            return $error;
        }
    }

    /**
     * Show create ticket form
     *
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function create(): TemplateResponse
    {
        // Redirect guests to portal
        if ($this->permissionService->isGuest()) {
            return new TemplateResponse($this->appName, 'redirect', [
                'url' => $this->urlGenerator->linkToRoute('ticketcheck.customerPortal.createTicket'),
                'l' => $this->l10nFactory->get('ticketcheck'),
            ]);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            $l = $this->l10nFactory->get('ticketcheck');
            $denied = new TemplateResponse($this->appName, 'error', [
                'message' => $l->t('access_denied_agent_admin_required'),
                'error' => $l->t('access_denied'),
                'l' => $l,
                'urlGenerator' => $this->urlGenerator,
            ]);
            $denied->setStatus(Http::STATUS_FORBIDDEN);
            return $denied;
        }

        // Get projects and customers with pagination to avoid loading too many
        $projectsAndCustomers = $this->resolveEditableProjectsAndCustomers();
        $projects = $projectsAndCustomers['projects'];
        $customers = $projectsAndCustomers['customers'];

        // Users will be loaded dynamically based on selected project
        $availableAgents = [];

        $l = $this->l10nFactory->get('ticketcheck');

        $response = $this->renderAppPage(
            'ticket-form',
            [
                'ticket' => null,
                'projects' => $projects,
                'customers' => $customers,
                'priorities' => Ticket::getPriorities(),
                ...$this->categoryTemplateParams(),
                    ...$this->resourceTemplateParams(null),
                'availableAgents' => $availableAgents,
                'isEdit' => false,
            ],
            'ticket-form',
            $l->t('create_ticket'),
            '',
            'ticket-form',
            'staff',
            ['contextLine' => $l->t('scope_all_projects')],
        );

        // Apply CSP policy for main app context
        return $this->configureCSPWithNonce($response, 'main');
    }

    /**
     * Show edit ticket form
     *
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function edit(int $id): TemplateResponse|RedirectResponse
    {
        // Redirect guests to portal
        if ($this->permissionService->isGuest()) {
            return new RedirectResponse($this->urlGenerator->linkToRoute('ticketcheck.customerPortal.index'));
        }

        try {
            $ticket = $this->ticketMapper->find($id);
            $l = $this->l10nFactory->get('ticketcheck');

            if (!$this->permissionService->canViewTicketWithProjectAccess($ticket)) {
                $denied = new TemplateResponse($this->appName, 'error', [
                    'message' => $l->t('access_denied'),
                    'l' => $l,
                    'urlGenerator' => $this->urlGenerator,
                ]);
                $denied->setStatus(Http::STATUS_FORBIDDEN);
                return $denied;
            }
            if (!$this->permissionService->canEditTicket($ticket)) {
                $denied = new TemplateResponse($this->appName, 'error', [
                    'message' => $l->t('access_denied'),
                    'l' => $l,
                    'urlGenerator' => $this->urlGenerator,
                ]);
                $denied->setStatus(Http::STATUS_FORBIDDEN);
                return $denied;
            }

            // Edit the survivor after merge — editing a merged shell would save nowhere useful.
            if ($ticket->getMergedIntoId() !== null) {
                try {
                    $survivor = $this->ticketService->getActiveTicket($id);
                } catch (\Throwable $e) {
                    $this->logger->error('Merged ticket survivor lookup failed on edit', [
                        'ticket_id' => $id,
                        'exception' => $e,
                    ]);
                    $error = new TemplateResponse($this->appName, 'error', [
                        'message' => $l->t('an_error_occurred'),
                        'l' => $l,
                        'urlGenerator' => $this->urlGenerator,
                    ]);
                    $error->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
                    return $error;
                }
                $survivorId = (int) $survivor->getId();
                if ($survivorId !== $id && $this->permissionService->canEditTicket($survivor)) {
                    return new RedirectResponse(
                        $this->urlGenerator->linkToRoute('ticketcheck.ticket.edit', ['id' => $survivorId])
                    );
                }
            }

            $projectsAndCustomers = $this->resolveEditableProjectsAndCustomers();
            $projects = $projectsAndCustomers['projects'];
            $customers = $projectsAndCustomers['customers'];

            $projectForScope = null;
            if ($ticket->getProjectId()) {
                try {
                    $projectForScope = $this->projectService->getProject($ticket->getProjectId());
                } catch (\Throwable $e) {
                    $this->logger->warning('Ticket form project lookup failed', [
                        'ticket_id' => $id,
                        'project_id' => $ticket->getProjectId(),
                        'exception' => $e,
                    ]);
                    $projectForScope = null;
                }
            }
            // Build available agents list similar to show()
            $availableAgents = [];
            $groupManager = $this->groupManager;
            $userManager = $this->userManager;

                if ($ticket->getProjectId()) {
                    try {
                        $projectMembers = $this->projectService->getEffectiveProjectMembers($ticket->getProjectId());
                        foreach ($projectMembers as $member) {
                            $availableAgents[$member['user_id']] = [
                                'user_id' => $member['user_id'],
                                'user_name' => $member['user_name'] . ' (Project Team)',
                                'is_project_member' => true,
                            ];
                        }
                    } catch (\Exception $e) {
                        // ignore
                    }
                }

                $helpdeskGroups = ['helpdesk_admins', 'helpdesk_agents'];
                foreach ($helpdeskGroups as $groupName) {
                    $group = $groupManager->get($groupName);
                    if ($group) {
                        $groupUsers = $group->getUsers();
                        if (!is_iterable($groupUsers)) {
                            continue;
                        }
                        foreach ($groupUsers as $user) {
                            $userId = $user->getUID();
                            if (!isset($availableAgents[$userId])) {
                                $availableAgents[$userId] = [
                                    'user_id' => $userId,
                                    'user_name' => $user->getDisplayName(),
                                    'is_project_member' => false,
                                ];
                            }
                        }
                    }
                }

                // Fail closed: never fall back to searching all Nextcloud users.
                $availableAgents = array_values($availableAgents);
                usort($availableAgents, function ($a, $b) {
                    if ($a['is_project_member'] && !$b['is_project_member']) return -1;
                    if (!$a['is_project_member'] && $b['is_project_member']) return 1;
                    return strcmp($a['user_name'], $b['user_name']);
                });
            // Get existing attachments
            $attachments = $this->ticketService->getAttachments($id);
            // Filter out comment attachments, keep only ticket-level attachments
            $ticketAttachments = array_filter($attachments, function ($attachment) {
                return $attachment->getCommentId() === null;
            });

            $scopeContext = [
                'projectName' => is_array($projectForScope) ? (string)($projectForScope['name'] ?? '') : '',
                'scopeTicketRef' => $l->t('ticket_number', [(string)($ticket->getTicketNumber() ?? '')]),
            ];

            $response = $this->renderAppPage(
                'ticket-form',
                [
                    'ticket' => $ticket,
                    'coAssignees' => $this->assigneeService?->getCoAssigneesWithDisplay((int)$ticket->getId()) ?? [],
                    'projects' => $projects,
                    'customers' => $customers,
                    'priorities' => Ticket::getPriorities(),
                    ...$this->categoryTemplateParams(),
                    ...$this->resourceTemplateParams($ticket ?? null),
                    'availableAgents' => $availableAgents,
                    'attachments' => $ticketAttachments,
                    'isEdit' => true,
                ],
                'ticket-form',
                (string)($ticket->getTitle() ?? ''),
                '',
                'ticket-form',
                'staff',
                $scopeContext,
            );

            // Apply CSP policy for main app context (required for file uploads)
            return $this->configureCSPWithNonce($response, 'main');
        } catch (\Exception $e) {
            $notFound = new TemplateResponse($this->appName, 'error', [
                'message' => $this->l10nFactory->get('ticketcheck')->t('ticket_not_found'),
                'l' => $this->l10nFactory->get('ticketcheck'),
                'urlGenerator' => $this->urlGenerator,
            ]);
            $notFound->setStatus(Http::STATUS_NOT_FOUND);
            return $notFound;
        }
    }

    /**
     * Legacy alias for store() (unrouted). Kept so any external caller cannot
     * drift from the live create path's compensation / soft-fail contract.
     */
    #[NoAdminRequired]
    public function createWithAttachments(): JSONResponse
    {
        return $this->store();
    }

    /**
     * Handle multiple file uploads during ticket create/update.
     * Fails closed when any pending file does not persist.
     * Partial successes in this request are compensated (row + bytes deleted)
     * before the exception propagates — no orphan attaches from a failed batch.
     *
     * @return list<array{id: int, fileName: string, fileSize: int|string}>
     */
    private function handleMultipleFileUploads(int $ticketId, int $expectedCount): array
    {
        $uploadedFiles = [];
        $files = $_FILES['attachments'] ?? null;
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
                } catch (AppAccessDeniedException $e) {
                    throw $e;
                } catch (\Exception $e) {
                    $this->logger->warning('File upload failed during ticket create/update', [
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
            // Match portal: compensate on any failure mode (Error included), not only
            // InvalidArgumentException / AppAccessDeniedException.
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
                $this->logger->error('Attachment batch compensation delete failed', [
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

        return new JSONResponse([
            'success' => false,
            'message' => $validation['message'] ?? $this->l10nFactory->get('ticketcheck')->t('upload_limit_exceeded'),
        ], 400);
    }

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
     * Parse + prevalidate/copy form-level Files selections before mutation.
     *
     * @return array{fileIds:list<int>,staged:list<array{fileId:int,tmpPath:string,originalName:string,size:int,mimeType:string}>}|JSONResponse
     */
    private function prepareFilesAttachmentBatch(string $uid, int $existingCount, int $existingBytes): array|JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->filesAttachments === null) {
            $raw = $this->request->getParam('attachment_file_ids');
            if ($raw === null || $raw === '') {
                return ['fileIds' => [], 'staged' => []];
            }
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred'),
                'error_code' => 'files_attach_unavailable',
            ], 503);
        }
        try {
            $fileIds = $this->filesAttachments->parseFileIdsJson($this->request->getParam('attachment_file_ids'));
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('invalid_parameters'),
                'error_code' => $e->getMessage() === 'upload_limit_exceeded' ? 'upload_limit_exceeded' : 'invalid_attachment_file_ids',
                'fields' => ['attachment_file_ids' => $l->t('invalid_parameters')],
            ], 422);
        }
        if ($fileIds === []) {
            return ['fileIds' => [], 'staged' => []];
        }
        try {
            return [
                'fileIds' => $fileIds,
                'staged' => $this->filesAttachments->copyBatchToTemp($uid, $fileIds, $existingCount, $existingBytes),
            ];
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
                'message' => $l->t('invalid_parameters'),
                'error_code' => $code,
            ], $code === 'file_not_found' ? 404 : 422);
        }
    }

    /**
     * Process a single file upload
     * (Copied from CustomerPortalController for consistency)
     *
     * @param int $ticketId
     * @param array $fileData
     * @return array
     */
    /**
     * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $fileData
     * @return array{success: bool, message?: string, attachment?: array{id: int, fileName: string, fileSize: int|string}}
     */
    private function processSingleFileUpload(int $ticketId, array $fileData): array
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $validation = $this->attachmentUploadService->validateUploadedFile($fileData);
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
                false,
                $this->buildTicketCommentAuthzAssert(),
                false
            );

            return [
                'success' => true,
                'attachment' => [
                    'id' => $attachment->getId(),
                    'fileName' => $attachment->getFileName(),
                    'fileSize' => $attachment->getFileSize(),
                ]
            ];
        } catch (AppAccessDeniedException $e) {
            throw $e;
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return ['success' => false, 'message' => $l->t('workflow_busy_try_again')];
            }
            $this->logger->error('Ticket upload single file failed', ['exception' => $e]);
            return ['success' => false, 'message' => $this->l10nFactory->get('ticketcheck')->t('an_error_occurred')];
        }
    }

    /**
     * Store new ticket (handles both JSON and multipart/form-data with files)
     */
    #[NoAdminRequired]
    public function store(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied_use_customer_portal')], 403);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
        }
        try {
            // If a project is specified, block creation when inactive
            $projectId = $this->normalizeOptionalPositiveInt($this->request->getParam('project_id'));
            if ($projectId === false) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_project_id')
                ], 400);
            }
            if ($projectId !== null) {
                try {
                    $project = $this->projectService->getProject($projectId);
                    if ($project && isset($project['active']) && (int)$project['active'] === 0) {
                        return new JSONResponse([
                            'success' => false,
                            'message' => $l->t('project_inactive_ticket_creation_disabled')
                        ], 409);
                    }
                } catch (\Throwable $e) {
                    // If project fetch fails, fall through to normal validation
                }
            }
            $title = $this->request->getParam('title');
            $description = $this->request->getParam('description');

            $missingFields = [];
            if (empty($title) || trim($title) === '') {
                $missingFields[] = 'title';
            }
            if (empty($description) || trim($description) === '') {
                $missingFields[] = 'description';
            }
            if (!empty($missingFields)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('please_check_required_fields'),
                    'missing_fields' => $missingFields
                ], 400);
            }

            $data = [
                'title' => trim($title),
                'description' => trim($description),
                'customer_id' => $this->request->getParam('customer_id'),
                'customer_email' => $this->request->getParam('customer_email'),
                'customer_name' => $this->request->getParam('customer_name'),
                'project_id' => $projectId,
                'category' => $this->request->getParam('category', Ticket::CATEGORY_GENERAL),
                'priority' => $this->request->getParam('priority', Ticket::PRIORITY_NORMAL),
                'assigned_to' => $this->request->getParam('assigned_to'),
                'status' => $this->request->getParam('status', 'new'),
                'created_by_guest' => $this->permissionService->isGuest(),
            ];
            // TC-MULTI-ASSIGN: only forward when the field was posted —
            // absent = untouched, '' = clear (replace-set semantics).
            $coAssigneesParam = $this->request->getParam('co_assignees');
            if ($coAssigneesParam !== null) {
                $data['co_assignees'] = $coAssigneesParam;
            }

            // If project_id is provided, get customer info from project
            if (!empty($data['project_id'])) {
                try {
                    $project = $this->projectService->getProject((int)$data['project_id']);
                    if ($project && !empty($project['customer_id'])) {
                        $data['customer_id'] = $project['customer_id'];
                        // Get customer details
                        $customer = $this->projectService->getCustomer($project['customer_id']);
                        if ($customer) {
                            $data['customer_name'] = $customer['name'];
                            $data['customer_email'] = $customer['email'] ?? '';
                        }
                    }
                } catch (\Exception $e) {
                    // If project not found or no customer, continue with provided data
                }
            }

            // Auto-fill customer info if still not provided
            if (empty($data['customer_email'])) {
                $email = trim((string) $this->permissionService->getCurrentUserEmail());
                // Companion parity: agents without a profile email must still be
                // able to file tickets — synthesize the same placeholder.
                $uid = (string) ($this->permissionService->getCurrentUserId() ?? '');
                $data['customer_email'] = $email !== '' ? $email : ($uid . '@ticketcheck.invalid');
            }
            if (empty($data['customer_name'])) {
                $data['customer_name'] = $this->permissionService->getCurrentUserDisplayName();
            }

            $attachmentValidationError = $this->validatePendingAttachmentUploads();
            if ($attachmentValidationError !== null) {
                return $attachmentValidationError;
            }
            $uploadStats = $this->pendingAttachmentUploadStats();
            $pendingAttachmentCount = (int)$uploadStats['count'];
            $filesPrep = $this->prepareFilesAttachmentBatch(
                (string)($this->permissionService->getCurrentUserId() ?? ''),
                $pendingAttachmentCount,
                (int)$uploadStats['totalSize']
            );
            if ($filesPrep instanceof JSONResponse) {
                return $filesPrep;
            }
            $stagedFiles = $filesPrep['staged'];

            $resourceKeys = $this->resolveResourceParam();
            if ($resourceKeys instanceof JSONResponse) {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
                return $resourceKeys;
            }
            // Customer mail is deferred (notifyCustomer=false) until the
            // attachment batch lands — a failed attach compensation-deletes
            // the ticket, and a confirmation for a deleted row must never
            // escape. Dispatch runs service-side via the shared dispatcher.
            $uploadedFiles = [];
            try {
                $ticket = $this->ticketService->createTicket($data, false);
                $this->assignTicketResources((int)$ticket->getId(), $resourceKeys);

                if ($pendingAttachmentCount > 0 || $stagedFiles !== []) {
                    try {
                        if ($pendingAttachmentCount > 0) {
                            $uploadedFiles = $this->handleMultipleFileUploads(
                                (int) $ticket->getId(),
                                $pendingAttachmentCount
                            );
                        }
                        if ($stagedFiles !== []) {
                            $filesAttachments = $this->filesAttachments->attachBatchToTicket(
                                (int)$ticket->getId(),
                                $stagedFiles,
                                null,
                                $this->buildTicketCommentAuthzAssert(),
                                false,
                                false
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
                        $this->compensateUploadedAttachments((int)$ticket->getId(), $uploadedFiles);
                        try {
                            $this->ticketService->deleteTicket((int) $ticket->getId());
                        } catch (\Throwable $cleanup) {
                            $this->logger->error('Staff store attach failed; ticket compensation delete failed', [
                                'ticket_id' => $ticket->getId(),
                                'exception' => $cleanup,
                            ]);
                        }
                        if ($e instanceof AppAccessDeniedException) {
                            return new JSONResponse([
                                'success' => false,
                                'message' => $l->t('access_denied'),
                            ], 403);
                        }
                        if (TicketWorkflowLock::isContention($e)) {
                            return new JSONResponse([
                                'success' => false,
                                'message' => $l->t('workflow_busy_try_again'),
                            ], 409);
                        }
                        if ($e instanceof \InvalidArgumentException) {
                            return new JSONResponse([
                                'success' => false,
                                'message' => $l->t('file_upload_failed_try_again'),
                            ], 400);
                        }
                        $this->logger->error('Staff store attach failed with unexpected error', [
                            'ticket_id' => $ticket->getId(),
                            'exception' => $e,
                        ]);
                        return new JSONResponse([
                            'success' => false,
                            'message' => $l->t('server_error_try_again_later'),
                        ], 400);
                    }
                }
            } finally {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
            }

            // Soft-fail notifications (same contract as createWithAttachments).
            try {
                $this->notificationDispatcher?->ticketCreatedFromCurrentActor($ticket);
            } catch (\Throwable $e) {
                $this->logger->warning('Ticket created mail dispatch failed', ['exception' => $e]);
            }

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('ticket_created'),
                'ticket' => [
                    'id' => $ticket->getId(),
                    'ticket_number' => $ticket->getTicketNumber(),
                ],
                'uploaded_files' => $uploadedFiles,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Ticket store failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('server_error_try_again_later')
            ], 400);
        }
    }

    /**
     * Update ticket (PUT request - without file uploads)
     */
    #[NoAdminRequired]
    public function update(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            if (!$this->permissionService->canEditTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();
            $projectId = $this->normalizeOptionalPositiveInt($this->request->getParam('project_id'));
            if ($projectId === false) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_project_id')
                ], 400);
            }

            $projectChange = $this->prepareTicketProjectChange($ticket, $projectId);
            if ($projectChange['error'] !== null) {
                return $projectChange['error'];
            }

            $data = [
                'title' => $this->request->getParam('title'),
                'description' => $this->request->getParam('description'),
                'category' => $this->request->getParam('category'),
                'priority' => $this->request->getParam('priority'),
                'project_id' => $projectId,
            ];
            $data = array_merge($data, $projectChange['fields']);

            // Optional fields
            $status = $this->request->getParam('status');
            if ($status !== null && $status !== '') {
                $map = [
                    'open' => 'new',
                    'in_progress' => 'in_progress',
                    'inprogress' => 'in_progress',
                    'working' => 'in_progress',
                    'waiting_customer' => 'waiting',
                    'resolved' => 'done',
                    'closed' => 'done',
                ];
                $data['status'] = $map[$status] ?? $status;
            }

            $assignedTo = $this->request->getParam('assigned_to');
            // Allow empty string to unassign
            if ($assignedTo !== null) {
                $data['assigned_to'] = $assignedTo === '' ? null : $assignedTo;
            }

            $coAssigneesParam = $this->request->getParam('co_assignees');
            if ($coAssigneesParam !== null) {
                $data['co_assignees'] = $coAssigneesParam;
            }

            $attachmentValidationError = $this->validatePendingAttachmentUploads();
            if ($attachmentValidationError !== null) {
                return $attachmentValidationError;
            }

            $updatedTicket = $this->ticketService->updateTicket(
                $activeId,
                $data,
                $this->buildTicketUpdateAuthzAssert($projectId)
            );
            $updKeys = $this->resolveResourceParam();
            if ($updKeys instanceof JSONResponse) {
                return $updKeys;
            }
            $this->assignTicketResources($activeId ?? $id, $updKeys);

            // Customer mail fans out inside TicketService::updateTicket (MH-10 parity).
            $currentUser = $this->userSession->getUser();
            if ($currentUser !== null) {
                try {
                    $this->activityEventService->logTicketUpdated($currentUser->getUID(), $updatedTicket);
                } catch (\Throwable $e) {
                    $this->logger->warning('Ticket updated activity failed', ['exception' => $e]);
                }
            }

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('ticket_updated'),
                'ticket_id' => $updatedTicket->getId(),
            ]);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (IllegalStatusTransitionException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('status_transition_not_allowed')
            ], 422);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ], 409);
            }
            $this->logger->error('Ticket update failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('server_error_try_again_later')
            ], 400);
        }
    }

    /**
     * Update ticket with file uploads (POST request for multipart/form-data)
     */
    #[NoAdminRequired]
    public function updatePost(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            if (!$this->permissionService->canEditTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();
            $projectId = $this->normalizeOptionalPositiveInt($this->request->getParam('project_id'));
            if ($projectId === false) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_project_id')
                ], 400);
            }

            $projectChange = $this->prepareTicketProjectChange($ticket, $projectId);
            if ($projectChange['error'] !== null) {
                return $projectChange['error'];
            }

            $data = [
                'title' => $this->request->getParam('title'),
                'description' => $this->request->getParam('description'),
                'category' => $this->request->getParam('category'),
                'priority' => $this->request->getParam('priority'),
                'project_id' => $projectId,
            ];
            $data = array_merge($data, $projectChange['fields']);

            // Optional fields
            $status = $this->request->getParam('status');
            if ($status !== null && $status !== '') {
                $map = [
                    'open' => 'new',
                    'in_progress' => 'in_progress',
                    'inprogress' => 'in_progress',
                    'working' => 'in_progress',
                    'waiting_customer' => 'waiting',
                    'resolved' => 'done',
                    'closed' => 'done',
                ];
                $data['status'] = $map[$status] ?? $status;
            }

            $assignedTo = $this->request->getParam('assigned_to');
            // Allow empty string to unassign
            if ($assignedTo !== null) {
                $data['assigned_to'] = $assignedTo === '' ? null : $assignedTo;
            }

            $coAssigneesParam = $this->request->getParam('co_assignees');
            if ($coAssigneesParam !== null) {
                $data['co_assignees'] = $coAssigneesParam;
            }

            $attachmentValidationError = $this->validatePendingAttachmentUploads();
            if ($attachmentValidationError !== null) {
                return $attachmentValidationError;
            }
            $uploadStats = $this->pendingAttachmentUploadStats();
            $pendingAttachmentCount = (int)$uploadStats['count'];
            $filesPrep = $this->prepareFilesAttachmentBatch(
                (string)($this->permissionService->getCurrentUserId() ?? ''),
                $pendingAttachmentCount,
                (int)$uploadStats['totalSize']
            );
            if ($filesPrep instanceof JSONResponse) {
                return $filesPrep;
            }
            $stagedFiles = $filesPrep['staged'];

            $updKeys = $this->resolveResourceParam();
            if ($updKeys instanceof JSONResponse) {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
                return $updKeys;
            }

            // Attach-first when this request includes files: never mutate ticket
            // fields if the attach batch fails (create-style all-or-nothing UX).
            // Partial attaches are compensated inside handleMultipleFileUploads.
            // If field update fails after a successful batch, compensate those
            // new attachment ids so the ticket is left unchanged.
            $uploadedFiles = [];
            try {
                if ($pendingAttachmentCount > 0) {
                    $uploadedFiles = $this->handleMultipleFileUploads(
                        $activeId,
                        $pendingAttachmentCount
                    );
                }
                if ($stagedFiles !== []) {
                    $filesAttachments = $this->filesAttachments->attachBatchToTicket(
                        $activeId,
                        $stagedFiles,
                        null,
                        $this->buildTicketCommentAuthzAssert(),
                        false,
                        false
                    );
                    foreach ($filesAttachments as $filesAttachment) {
                        $uploadedFiles[] = [
                            'id' => (int)$filesAttachment->getId(),
                            'fileName' => (string)$filesAttachment->getFileName(),
                            'fileSize' => (int)$filesAttachment->getFileSize(),
                        ];
                    }
                }

                $updatedTicket = $this->ticketService->updateTicket(
                    $activeId,
                    $data,
                    $this->buildTicketUpdateAuthzAssert($projectId)
                );
            $this->assignTicketResources($activeId ?? $id, $updKeys);
            } catch (\InvalidArgumentException $e) {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
                if (TicketWorkflowLock::isContention($e)) {
                    return new JSONResponse([
                        'success' => false,
                        'message' => $l->t('workflow_busy_try_again'),
                        'ticket_id' => $activeId,
                    ], 409);
                }
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('file_upload_failed_try_again'),
                    'ticket_id' => $activeId,
                ], 400);
            } catch (AppAccessDeniedException $e) {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
                $this->compensateUploadedAttachments($activeId, $uploadedFiles);
                throw $e;
            } catch (\Throwable $e) {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
                $this->compensateUploadedAttachments($activeId, $uploadedFiles);
                throw $e;
            }
            $this->cleanupFilesAttachmentStaging($stagedFiles);

            // Customer mail fans out inside TicketService::updateTicket (MH-10 parity).
            $currentUser = $this->userSession->getUser();
            if ($currentUser !== null) {
                try {
                    $this->activityEventService->logTicketUpdated($currentUser->getUID(), $updatedTicket);
                } catch (\Throwable $e) {
                    $this->logger->warning('Ticket updated activity failed', ['exception' => $e]);
                }
            }

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('ticket_updated'),
                'ticket_id' => $updatedTicket->getId(),
                'uploaded_files' => $uploadedFiles,
            ]);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (IllegalStatusTransitionException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('status_transition_not_allowed')
            ], 422);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ], 409);
            }
            $this->logger->error('Ticket update with uploads failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Delete ticket
     */
    #[NoAdminRequired]
    public function delete(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            if (!$this->permissionService->canDeleteTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();

            // Get cascade parameter
            $cascade = $this->request->getParam('cascade', false);
            $cascade = filter_var($cascade, FILTER_VALIDATE_BOOLEAN);

            // Use DeletionService for enhanced deletion (survivor id after merge hop).
            // Re-assert delete authz under the workflow lock (demotion/move TOCTOU).
            $result = $this->deletionService->deleteEntity(
                'ticket',
                $activeId,
                $cascade,
                $this->buildTicketDeleteAuthzAssert()
            );

            return new JSONResponse([
                'success' => true,
                'message' => $result['message'],
                'deleted_counts' => $result['deleted_counts'] ?? []
            ]);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ], 409);
            }
            $this->logger->error('Ticket delete failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Delete ticket (API endpoint)
     */
    #[NoAdminRequired]
    public function apiDelete(int $id): JSONResponse
    {
        return $this->delete($id);
    }

    /**
     * Create ticket (API endpoint) – delegates to store() so same permission checks apply
     */
    #[NoAdminRequired]
    public function apiStore(): JSONResponse
    {
        return $this->store();
    }

    /**
     * Update ticket (API endpoint) – delegates to update() so same permission checks apply
     */
    #[NoAdminRequired]
    public function apiUpdate(int $id): JSONResponse
    {
        return $this->update($id);
    }

    /**
     * Change ticket status
     */
    #[NoAdminRequired]
    public function changeStatus(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            if (!$this->permissionService->canEditTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();
            $oldStatus = $ticket->getStatus();
            $newStatus = $this->request->getParam('status');
            if ($newStatus !== null && $newStatus !== '') {
                $map = [
                    'open' => 'new',
                    'in_progress' => 'in_progress',
                    'inprogress' => 'in_progress',
                    'working' => 'in_progress',
                    'waiting_customer' => 'waiting',
                    'resolved' => 'done',
                    'closed' => 'done',
                ];
                $newStatus = $map[$newStatus] ?? $newStatus;
            }

            $updatedTicket = $this->ticketService->changeStatus(
                $activeId,
                $newStatus,
                $this->buildTicketEditAuthzAssert()
            );

            $currentUser = $this->userSession->getUser();
            // Customer mail fans out inside TicketService::changeStatus (MH-10 parity).
            if ($currentUser !== null) {
                try {
                    $this->activityEventService->logTicketStatusChanged($currentUser->getUID(), $updatedTicket, $oldStatus, (string)$newStatus);
                } catch (\Throwable $e) {
                    $this->logger->warning('Status changed activity failed', ['exception' => $e]);
                }
            }

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('status_updated')
            ]);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (IllegalStatusTransitionException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('status_transition_not_allowed')
            ], 422);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('ticket_update_conflict')
                ], 409);
            }
            $this->logger->error('Ticket change status failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('server_error_try_again_later')
            ], 400);
        }
    }

    /**
     * Merge ticket into another ticket
     * POST body: { target_id: N } or { target_ticket_number: "HD-..." }
     */
    #[NoAdminRequired]
    public function merge(int $id): JSONResponse
    {
        try {
            $targetId = $this->normalizeOptionalPositiveInt($this->request->getParam('target_id'));
            $targetTicketNumber = trim((string)$this->request->getParam('target_ticket_number', ''));
            $l = $this->l10nFactory->get('ticketcheck');

            if ($targetId === false) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_parameters'),
                ], 400);
            }

            if ($targetTicketNumber === '') {
                $targetTicketNumber = null;
            }

            if ($targetId === null && $targetTicketNumber === null) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('target_ticket_required'),
                ], 400);
            }

            $result = $this->mergeService->mergeTickets(
                $id,
                $targetId,
                $targetTicketNumber
            );

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('ticket_merged_successfully'),
                'target_id' => $result['target_id'],
                'comments_moved' => $result['comments_moved'],
                'attachments_moved' => $result['attachments_moved'],
                'relations_moved' => $result['relations_moved'],
                'relations_dropped' => $result['relations_dropped'],
            ]);
        } catch (\InvalidArgumentException $e) {
            $l = $this->l10nFactory->get('ticketcheck');
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again'),
                ], 409);
            }
            $mapped = $this->mapMergeExceptionMessage($l, $e);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404 : 400;
            return new JSONResponse([
                'success' => false,
                'message' => $mapped,
            ], $status);
        } catch (\OCP\AppFramework\Db\DoesNotExistException|\OCP\AppFramework\Db\MultipleObjectsReturnedException) {
            $l = $this->l10nFactory->get('ticketcheck');
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('ticket_not_found'),
            ], 404);
        } catch (\Exception $e) {
            $this->logger->error('Ticket merge failed', ['exception' => $e]);
            $l = $this->l10nFactory->get('ticketcheck');
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('merge_failed'),
            ], 400);
        }
    }

    /**
     * Split ticket into multiple new tickets
     * POST body: { tickets: [{title, description}, ...] }
     */
    #[NoAdminRequired]
    public function split(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $tickets = $this->request->getParam('tickets', []);

            if (!is_array($tickets) || count($tickets) < 2) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('split_need_two_or_more'),
                ], 400);
            }

            $result = $this->splitService->splitTicket($id, $tickets);
            $created = array_map(fn ($t) => [
                'id' => $t->getId(),
                'ticket_number' => $t->getTicketNumber(),
                'title' => $t->getTitle(),
            ], $result['created']);

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('ticket_split_successfully'),
                'created' => $created,
            ]);
        } catch (\InvalidArgumentException $e) {
            $status = TicketWorkflowLock::isContention($e) ? 409 : 400;
            return new JSONResponse(['success' => false, 'message' => $this->mapWorkflowClientMessage($e, $l)], $status);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['success' => false, 'message' => $l->t('workflow_busy_try_again')], 409);
            }
            $this->logger->error('Ticket split failed', ['exception' => $e]);
            $l = $this->l10nFactory->get('ticketcheck');
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('split_failed'),
            ], 400);
        }
    }

    /**
     * Get ticket links (related, blocks, blocked_by)
     */
    #[NoAdminRequired]
    public function getLinks(int $id): JSONResponse
    {
        $resolved = $this->resolveTicketForApiRead($id);
        if ($resolved instanceof JSONResponse) {
            return $resolved;
        }

        try {
            $links = $this->ticketLinkService->getLinksForTicket((int) $resolved->getId());
            return new JSONResponse(['links' => $links]);
        } catch (\Throwable $e) {
            $this->logger->error('Get links failed', ['exception' => $e]);
            return $this->ticketNotFoundJsonResponse();
        }
    }

    /**
     * Add ticket link
     * POST body: { linked_ticket_id: int, link_type: "related"|"blocks"|"blocked_by" }
     */
    #[NoAdminRequired]
    public function addLink(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $linkedId = $this->normalizeOptionalPositiveInt($this->request->getParam('linked_ticket_id'));
            $linkedNumber = $this->request->getParam('linked_ticket_number');
            $linkType = (string)($this->request->getParam('link_type') ?: 'related');
            $linkedTicketId = null;
            if ($linkedId === false) {
                return new JSONResponse(['success' => false, 'message' => $l->t('invalid_parameters')], 400);
            }
            if ($linkedId !== null) {
                $linkedTicketId = $linkedId;
            }
            if ($linkedTicketId === null && $linkedNumber !== null && $linkedNumber !== '') {
                try {
                    $linked = $this->ticketMapper->findByTicketNumber((string)$linkedNumber);
                    $linkedTicketId = $linked->getId();
                } catch (\OCP\AppFramework\Db\DoesNotExistException) {
                    return new JSONResponse(['success' => false, 'message' => $l->t('ticket_not_found')], 404);
                }
            }
            if ($linkedTicketId === null) {
                return new JSONResponse(['success' => false, 'message' => $l->t('linked_ticket_required')], 400);
            }
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved)) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $linkedResolved = $this->resolveActiveTicketForStaffMutate($linkedTicketId);
            if ($linkedResolved instanceof JSONResponse) {
                return $linkedResolved;
            }
            if (!$this->permissionService->canEditTicket($linkedResolved)) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $link = $this->ticketLinkService->addLink(
                (int) $resolved->getId(),
                (int) $linkedResolved->getId(),
                $linkType
            );
            return new JSONResponse([
                'success' => true,
                'link' => [
                    'id' => $link->getId(),
                    'ticket_id' => $link->getTicketId(),
                    'linked_ticket_id' => $link->getLinkedTicketId(),
                    'link_type' => $link->getLinkType(),
                ],
            ]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Remove ticket link
     * DELETE with query: link_id OR ticket_id+linked_ticket_id+link_type
     */
    #[NoAdminRequired]
    public function removeLink(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $linkId = $this->normalizeOptionalPositiveInt($this->request->getParam('link_id'));
            $linkedId = $this->normalizeOptionalPositiveInt($this->request->getParam('linked_ticket_id'));
            $linkType = $this->request->getParam('link_type');

            if ($linkId === false || $linkedId === false) {
                return new JSONResponse(['success' => false, 'message' => $l->t('invalid_parameters')], 400);
            }

            // Authz before any link lookup — closes missing-vs-foreign + link-id probe.
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved)) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $activeId = (int) $resolved->getId();

            if ($linkId !== null) {
                $this->ticketLinkService->removeLinkForTicket($activeId, $linkId);
            } elseif ($linkedId !== null && $linkType !== null) {
                // Mirror addLink: resolve+edit both sides before pair remove (no linked-id oracle).
                $linkedResolved = $this->resolveActiveTicketForStaffMutate($linkedId);
                if ($linkedResolved instanceof JSONResponse) {
                    return $linkedResolved;
                }
                if (!$this->permissionService->canEditTicket($linkedResolved)) {
                    return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
                }
                $this->ticketLinkService->removeLinkByPair(
                    $activeId,
                    (int) $linkedResolved->getId(),
                    (string)$linkType
                );
            } else {
                return new JSONResponse(['success' => false, 'message' => $l->t('link_identifier_required')], 400);
            }

            return new JSONResponse(['success' => true]);
        } catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
            // Missing link row after ticket authz — not a ticket-existence signal.
            return new JSONResponse(['success' => false, 'message' => $l->t('invalid_parameters')], 400);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Get ticket watchers
     */
    #[NoAdminRequired]
    public function getWatchers(int $id): JSONResponse
    {
        $resolved = $this->resolveTicketForApiRead($id);
        if ($resolved instanceof JSONResponse) {
            return $resolved;
        }

        try {
            $watchers = $this->ticketWatcherService->getWatchersWithDisplay((int) $resolved->getId());
            return new JSONResponse(['watchers' => $watchers]);
        } catch (\Throwable $e) {
            $this->logger->error('Get watchers failed', ['exception' => $e]);
            return $this->ticketNotFoundJsonResponse();
        }
    }

    /**
     * Add watcher
     * POST body: { user_id: string }
     */
    #[NoAdminRequired]
    public function addWatcher(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $userId = (string)$this->request->getParam('user_id');
            if ($userId === '') {
                return new JSONResponse(['success' => false, 'message' => $l->t('user_id_required')], 400);
            }
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved)) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $this->ticketWatcherService->addWatcher((int) $resolved->getId(), $userId);
            return new JSONResponse(['success' => true]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Remove watcher
     */
    #[NoAdminRequired]
    public function removeWatcher(int $id, string $userId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved)) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $this->ticketWatcherService->removeWatcher((int) $resolved->getId(), $userId);
            return new JSONResponse(['success' => true]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Get ticket co-assignees (staff).
     */
    #[NoAdminRequired]
    public function getCoAssignees(int $id): JSONResponse
    {
        $resolved = $this->resolveTicketForApiRead($id);
        if ($resolved instanceof JSONResponse) {
            return $resolved;
        }
        // Staff-surface gate, same as the agent ticket list: app admins who
        // canEditTicket (the write gate) must not 403 on the read.
        if (!$this->permissionService->canViewHelpdeskOverview((string)($this->permissionService->getCurrentUserId() ?? ''))) {
            $l = $this->l10nFactory->get('ticketcheck');
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
        }
        try {
            return new JSONResponse([
                'co_assignees' => $this->assigneeService?->getCoAssigneesWithDisplay((int)$resolved->getId()) ?? [],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Get co-assignees failed', ['exception' => $e]);
            return $this->ticketNotFoundJsonResponse();
        }
    }

    /**
     * Add a co-assignee. POST body: { user_id: string }
     */
    #[NoAdminRequired]
    public function addCoAssignee(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $userId = trim((string)$this->request->getParam('user_id'));
            if ($userId === '') {
                return new JSONResponse(['success' => false, 'message' => $l->t('user_id_required')], 400);
            }
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved) || $this->assigneeService === null) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $actor = (string)($this->userSession->getUser()?->getUID() ?? '');
            $this->assigneeService->addCoAssignee((int)$resolved->getId(), $userId, $actor);
            return new JSONResponse([
                'success' => true,
                'co_assignees' => $this->assigneeService->getCoAssigneesWithDisplay((int)$resolved->getId()),
            ]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Remove a co-assignee (idempotent).
     */
    #[NoAdminRequired]
    public function removeCoAssignee(int $id, string $userId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved) || $this->assigneeService === null) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $actor = (string)($this->userSession->getUser()?->getUID() ?? '');
            $this->assigneeService->removeCoAssignee((int)$resolved->getId(), $userId, $actor);
            return new JSONResponse([
                'success' => true,
                'co_assignees' => $this->assigneeService->getCoAssigneesWithDisplay((int)$resolved->getId()),
            ]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Assign a team (group) to the ticket. POST body: { group_id: string }
     */
    #[NoAdminRequired]
    public function assignTeam(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $groupId = trim((string)$this->request->getParam('group_id'));
            if ($groupId === '') {
                return new JSONResponse(['success' => false, 'message' => $l->t('invalid_parameters')], 400);
            }
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved) || $this->assigneeService === null) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $actor = (string)($this->userSession->getUser()?->getUID() ?? '');
            $stats = $this->assigneeService->assignTeam((int)$resolved->getId(), $groupId, $actor);
            return new JSONResponse([
                'success' => true,
                'added' => $stats['added'],
                'skipped' => $stats['skipped'],
                'co_assignees' => $this->assigneeService->getCoAssigneesWithDisplay((int)$resolved->getId()),
                'teams' => $this->teamRowsForTemplate((int)$resolved->getId()),
            ]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Remove a persistent team assignment.
     */
    #[NoAdminRequired]
    public function unassignTeam(int $id, string $groupId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if (!$this->permissionService->canEditTicket($resolved) || $this->assigneeService === null) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $actor = (string)($this->userSession->getUser()?->getUID() ?? '');
            $this->assigneeService->unassignTeam((int)$resolved->getId(), $groupId, $actor);
            return new JSONResponse([
                'success' => true,
                'teams' => $this->teamRowsForTemplate((int)$resolved->getId()),
            ]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Claim a team-queued ticket (actor must be a live member of a queued group).
     */
    #[NoAdminRequired]
    public function claimTeamTicket(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            if ($this->assigneeService === null) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }
            $actor = (string)($this->userSession->getUser()?->getUID() ?? '');
            $updated = $this->assigneeService->claimTeamTicket((int)$resolved->getId(), $actor);
            return new JSONResponse([
                'success' => true,
                'assigned_to' => $updated->getAssignedTo(),
            ]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Groups the actor may team-assign (NN-09: counts + fits flag only,
     * never member uids).
     */
    #[NoAdminRequired]
    public function assignableGroups(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        $resolved = $this->resolveTicketForApiRead($id);
        if ($resolved instanceof JSONResponse) {
            return $resolved;
        }
        if (!$this->permissionService->canEditTicket($resolved) || $this->assigneeService === null) {
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
        }
        try {
            $actor = (string)($this->userSession->getUser()?->getUID() ?? '');
            return new JSONResponse([
                'groups' => $this->assigneeService->getAssignableGroups((int)$resolved->getId(), $actor),
            ]);
        } catch (\InvalidArgumentException $e) {
            $mapped = $this->mapWorkflowClientMessage($e, $l);
            $status = ($mapped === $l->t('ticket_not_found')) ? 404
                : (TicketWorkflowLock::isContention($e) ? 409 : 400);
            return new JSONResponse(['success' => false, 'message' => $mapped], $status);
        }
    }

    /**
     * Bulk add one co-assignee to many tickets (NH-06). POST body:
     * { ticket_ids: int[], user_id: string }. Per-ticket results, no partial
     * rollback — same contract as bulkAction.
     */
    #[NoAdminRequired]
    public function bulkAddCoAssignee(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        // Same posture as bulkAction: guests and non-staff fail up front,
        // never as 100% per-item skips that look like success.
        if ($this->permissionService->isGuest()) {
            return new JSONResponse(['error' => $l->t('access_denied_use_customer_portal')], 403);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        $userId = trim((string)$this->request->getParam('user_id'));
        $rawIds = $this->request->getParam('ticket_ids', []);
        if ($userId === '' || !is_array($rawIds) || $rawIds === [] || $this->assigneeService === null) {
            return new JSONResponse(['success' => false, 'message' => $l->t('invalid_parameters')], 400);
        }
        // Same hard cap as bulkAction — never silently truncate the set.
        if (count($rawIds) > 100) {
            return new JSONResponse(['error' => $l->t('too_many_requests')], 400);
        }
        $actor = (string)($this->userSession->getUser()?->getUID() ?? '');
        $results = [];
        foreach ($rawIds as $rawId) {
            $ticketId = is_numeric($rawId) ? (int)$rawId : 0;
            if ($ticketId <= 0) {
                $results[] = ['id' => $rawId, 'success' => false, 'error' => $l->t('invalid_parameters')];
                continue;
            }
            try {
                $resolved = $this->resolveActiveTicketForStaffMutate($ticketId);
                if ($resolved instanceof JSONResponse) {
                    $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('ticket_not_found')];
                    continue;
                }
                if (!$this->permissionService->canEditTicket($resolved)) {
                    $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('access_denied')];
                    continue;
                }
                $this->assigneeService->addCoAssignee((int)$resolved->getId(), $userId, $actor);
                $results[] = ['id' => $ticketId, 'success' => true];
            } catch (\InvalidArgumentException $e) {
                $results[] = ['id' => $ticketId, 'success' => false, 'error' => $this->mapWorkflowClientMessage($e, $l)];
            } catch (\Throwable $e) {
                $this->logger->error('Bulk co-assignee failed', ['ticket_id' => $ticketId, 'exception' => $e]);
                $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('an_error_occurred')];
            }
        }
        $added = count(array_filter($results, static fn (array $r): bool => $r['success'] === true));
        return new JSONResponse([
            'success' => true,
            'results' => $results,
            'added' => $added,
            'skipped' => count($results) - $added,
        ]);
    }

    /**
     * Team rows with display names for template/JSON serialization.
     *
     * @return array<int, array{group_id: string, display_name: string}>
     */
    private function teamRowsForTemplate(int $ticketId): array
    {
        $out = [];
        if ($this->assigneeService === null) {
            return $out;
        }
        foreach ($this->assigneeService->getTeamGroupIds($ticketId) as $gid) {
            $group = $this->groupManager->get($gid);
            $out[] = [
                'group_id' => $gid,
                'display_name' => $group !== null ? $group->getDisplayName() : $gid,
            ];
        }
        return $out;
    }

    /**
     * Assign ticket to user
     */
    #[NoAdminRequired]
    public function assign(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            // Authorize the surviving ticket (same merge hop as addComment).
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            if (!$this->permissionService->canEditTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();
            $userId = $this->request->getParam('user_id');
            $updatedTicket = $this->ticketService->assignTicket(
                $activeId,
                $userId,
                $this->buildTicketEditAuthzAssert()
            );

            $currentUser = $this->userSession->getUser();

            // Assignment mail fans out inside TicketService::assignTicket (MH-10 parity).
            if ($currentUser !== null) {
                try {
                    $this->activityEventService->logTicketAssigned($currentUser->getUID(), $updatedTicket, $userId !== null ? (string)$userId : null);
                } catch (\Throwable $e) {
                    $this->logger->warning('Ticket assigned activity failed', ['exception' => $e]);
                }
            }

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('ticket_assigned_successfully')
            ]);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ], 409);
            }
            $this->logger->error('Ticket assign failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Add comment to ticket
     */
    #[NoAdminRequired]
    public function addComment(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            // Authorize the surviving ticket. Authz on a merged source while the
            // comment lands on another project would be an IDOR.
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            if (!$this->permissionService->canCommentOnTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();
            $content = $this->request->getParam('content');
            // Coerce JSON/form truthy values; never trust client-supplied strings as PHP truthiness.
            $isInternal = filter_var($this->request->getParam('is_internal', false), FILTER_VALIDATE_BOOLEAN);

            // Validate content is not empty
            if (!is_string($content) || trim($content) === '') {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('comment_content_required')
                ], 400);
            }

            $content = trim($content);

            // Only staff (global or project Agent+) may create private notes —
            // hide UI is not enough (API bypass).
            if (!$this->permissionService->canCreateInternalNotes($ticket)) {
                $isInternal = false;
            }

            // FM-06: device files travel in the same request — batch-validate
            // before any mutation, then combined-limit account with Files
            // selections (portal parity).
            $attachmentValidationError = $this->validatePendingAttachmentUploads();
            if ($attachmentValidationError !== null) {
                return $attachmentValidationError;
            }
            $uploadStats = $this->pendingAttachmentUploadStats();
            $pendingDeviceCount = (int)$uploadStats['count'];

            $filesPrep = $this->prepareFilesAttachmentBatch(
                (string)($this->permissionService->getCurrentUserId() ?? ''),
                $pendingDeviceCount,
                (int)$uploadStats['totalSize']
            );
            if ($filesPrep instanceof JSONResponse) {
                return $filesPrep;
            }
            $stagedFiles = $filesPrep['staged'];

            $uploadedFiles = [];
            try {
                $comment = $this->ticketService->addComment(
                    $activeId,
                    $content,
                    $isInternal,
                    false,
                    $this->buildTicketCommentAuthzAssert(),
                    null,
                    $pendingDeviceCount > 0 || $stagedFiles !== []
                );
                try {
                    if ($pendingDeviceCount > 0) {
                        if ($this->commentAttachmentUploads === null) {
                            throw new \InvalidArgumentException('file_upload_failed_try_again');
                        }
                        $uploadedFiles = $this->commentAttachmentUploads->persistPendingCommentUploads(
                            $activeId,
                            (int)$comment->getId(),
                            $_FILES['attachments'] ?? [],
                            $pendingDeviceCount,
                            false,
                            $this->buildTicketCommentAuthzAssert(),
                            false
                        );
                    }
                    if ($stagedFiles !== []) {
                        $filesAttachments = $this->filesAttachments->attachBatchToTicket(
                            $activeId,
                            $stagedFiles,
                            (int)$comment->getId(),
                            $this->buildTicketCommentAuthzAssert(),
                            false,
                            false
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
                    // Portal parity: compensate every row created by this
                    // request before removing the orphan reply itself.
                    $this->compensateUploadedAttachments($activeId, $uploadedFiles);
                    try {
                        $this->ticketService->deleteComment($activeId, (int)$comment->getId());
                    } catch (\Throwable $cleanup) {
                        $this->logger->error('Staff reply attach failed; comment compensation delete failed', [
                            'ticket_id' => $activeId,
                            'comment_id' => $comment->getId(),
                            'exception' => $cleanup,
                        ]);
                    }
                    throw $e;
                }
            } finally {
                $this->cleanupFilesAttachmentStaging($stagedFiles);
            }

            // Customer mail fans out inside TicketService::addComment unless
            // deferred; attachment-bearing replies dispatch here, after
            // compensation can no longer remove the comment (FM-06).
            $attachmentReport = null;
            if (!$isInternal && ($pendingDeviceCount > 0 || $stagedFiles !== [])) {
                $this->notificationDispatcher?->commentAddedFromCurrentActor(
                    $ticket,
                    (string)$comment->getAuthorName(),
                    $content,
                    false,
                    (int)$comment->getId(),
                    $attachmentReport
                );
            }

            // Customer mail fans out inside TicketService::addComment (MH-10 parity);
            // internal notes never trigger customer mail (NN-04).
            $currentUser = $this->userSession->getUser();
            if ($currentUser !== null) {
                try {
                    $this->activityEventService->logTicketCommentAdded($currentUser->getUID(), $ticket, (bool)$isInternal);
                } catch (\Throwable $e) {
                    $this->logger->warning('Comment activity failed', ['exception' => $e]);
                }
            }

            $payload = [
                'success' => true,
                'message' => $l->t('comment_added'),
                'comment' => [
                    'id' => $comment->getId(),
                    'author' => $comment->getAuthorName(),
                    'content' => $comment->getContent(),
                    'created_at' => $comment->getCreatedAt()->format('Y-m-d H:i:s'),
                ],
                'uploaded_files' => $uploadedFiles,
            ];
            if ($attachmentReport !== null) {
                // FM-05/MH-13: the reply surfaces mailed vs. omitted files —
                // no bare success on partial delivery.
                $payload['mail_attachments'] = $attachmentReport;
            }
            if ($activeId !== $id) {
                $payload['redirected_from'] = $id;
                $payload['ticket_id'] = $activeId;
            }

            return new JSONResponse($payload);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (\InvalidArgumentException $e) {
            if ($e->getMessage() === 'file_upload_failed_try_again') {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('file_upload_failed_try_again'),
                ], 400);
            }
            $this->logger->error('Ticket add comment failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ], 409);
            }
            $this->logger->error('Ticket add comment failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * API: Get all tickets (agents/admins only; guests must use portal)
     */
    #[NoAdminRequired]
    public function apiIndex(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse([
                'error' => $l->t('access_denied_use_customer_portal')
            ], 403);
        }
        if ($this->isStaffTicketListDenied()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }

        // Limit API response to avoid loading too many tickets at once.
        // Additive picker fields (MemoCheck refcard lookup, 2026-12-11):
        // entities serialize id-only here, so map the label fields clients
        // need to search/display without per-ticket apiShow round-trips.
        // Scoped staff (#18) only ever receive their member projects' rows.
        $tickets = $this->fetchTicketsForListFilters([], '', 1000);
        return new JSONResponse(array_map(static fn ($t) => [
            'id' => $t->getId(),
            'ticket_number' => $t->getTicketNumber(),
            'title' => $t->getTitle(),
            'status' => $t->getStatus(),
        ], $tickets));
    }

    /**
     * API: Search editable tickets that can be used as merge targets.
     */
    #[NoAdminRequired]
    public function searchMergeTargets(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied_use_customer_portal')
            ], 403);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        }

        $sourceId = $this->normalizeOptionalPositiveInt($this->request->getParam('source_id'));
        if ($sourceId === false || $sourceId === null) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('invalid_parameters')
            ], 400);
        }

        // purpose=move: same searchable set (unmerged, editable, non-source)
        // with done/closed targets allowed — the merge picker default
        // retains its behaviour for any other/absent value (AC-B-6).
        $purpose = (string)$this->request->getParam('purpose', 'merge');
        if (!in_array($purpose, ['merge', 'move'], true)) {
            $purpose = 'merge';
        }

        $query = trim((string)$this->request->getParam('query', ''));
        if (strlen($query) < 2) {
            return new JSONResponse([
                'success' => true,
                'tickets' => [],
                'message' => $l->t('merge_search_min_chars')
            ]);
        }

        try {
            $source = $this->ticketMapper->find($sourceId);
            if (!$this->permissionService->canEditTicket($source)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $tickets = [];
            foreach ($this->ticketMapper->searchMergeTargets($query, $sourceId, 20) as $ticket) {
                if (!$this->permissionService->canEditTicket($ticket)) {
                    continue;
                }
                // Merge keeps its historical target set: open tickets only.
                // purpose=move additionally offers done/closed tickets —
                // tidying old threads is a legitimate move use (AC-B-6).
                if ($purpose === 'merge' && \OCA\Ticketcheck\Db\Ticket::normalizeStatus($ticket->getStatus()) === \OCA\Ticketcheck\Db\Ticket::STATUS_DONE) {
                    continue;
                }

                $tickets[] = $this->formatMergeTargetTicket($ticket);
                if (count($tickets) >= 8) {
                    break;
                }
            }

            return new JSONResponse([
                'success' => true,
                'tickets' => $tickets
            ]);
        } catch (\OCP\AppFramework\Db\DoesNotExistException|\OCP\AppFramework\Db\MultipleObjectsReturnedException) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('ticket_not_found')
            ], 404);
        } catch (\Throwable $e) {
            $this->logger->error('Merge target search failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 500);
        }
    }

    /**
     * API: Search project/customer options for ticket list filters.
     */
    #[NoAdminRequired]
    public function searchFilterOptions(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied_use_customer_portal')
            ], 403);
        }
        if ($this->isStaffTicketListDenied()) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        }
        $scopeIds = $this->staffTicketListScope();

        $type = strtolower(trim((string)$this->request->getParam('type', '')));
        $query = trim((string)$this->request->getParam('query', ''));
        $limit = $this->normalizeOptionalPositiveInt($this->request->getParam('limit'));
        if ($limit === false || $limit === null) {
            $limit = 25;
        }
        $limit = max(5, min($limit, 50));

        try {
            if ($type === 'project') {
                if ($this->permissionService->canBrowseGlobalProjectDirectory()) {
                    $projects = $this->projectService->getAllProjects($limit, 0, false, $query);
                } elseif ($scopeIds !== null) {
                    // Project-only staff (#18): member projects only, never
                    // the administered/global directory and never other
                    // projects' names.
                    $userId = (string) ($this->permissionService->getCurrentUserId() ?? '');
                    $projects = $this->projectService->getMemberProjectsDirectory($userId, 500)['projects'];
                    $projects = array_values(array_filter(
                        $projects,
                        static fn (array $project): bool => in_array((int)($project['id'] ?? 0), $scopeIds, true)
                    ));
                    if ($query !== '') {
                        $needle = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
                        $projects = array_values(array_filter(
                            $projects,
                            static function (array $project) use ($needle): bool {
                                $name = (string) ($project['name'] ?? '');
                                $customer = (string) ($project['customer_name'] ?? '');
                                $hay = function_exists('mb_strtolower')
                                    ? mb_strtolower($name . ' ' . $customer, 'UTF-8')
                                    : strtolower($name . ' ' . $customer);
                                return str_contains($hay, $needle);
                            }
                        ));
                    }
                    $projects = array_slice($projects, 0, $limit);
                } else {
                    $userId = (string) ($this->permissionService->getCurrentUserId() ?? '');
                    $projects = $this->projectService->getAdministeredProjectsDirectory($userId, $limit)['projects'];
                    if ($query !== '') {
                        $needle = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
                        $projects = array_values(array_filter(
                            $projects,
                            static function (array $project) use ($needle): bool {
                                $name = (string) ($project['name'] ?? '');
                                $customer = (string) ($project['customer_name'] ?? '');
                                $hay = function_exists('mb_strtolower')
                                    ? mb_strtolower($name . ' ' . $customer, 'UTF-8')
                                    : strtolower($name . ' ' . $customer);
                                return str_contains($hay, $needle);
                            }
                        ));
                    }
                }
                $options = array_map(static function (array $project): array {
                    return [
                        'value' => (string)$project['id'],
                        'label' => !empty($project['customer_name'])
                            ? ($project['name'] . ' (' . $project['customer_name'] . ')')
                            : (string)$project['name'],
                    ];
                }, $projects);

                return new JSONResponse([
                    'success' => true,
                    'type' => 'project',
                    'options' => $options,
                ]);
            }

            if ($type === 'customer') {
                if ($this->permissionService->canBrowseGlobalProjectDirectory()) {
                    $customers = $this->projectService->getAllCustomers(500, 0, $query !== '' ? $query : null);
                } elseif ($scopeIds !== null) {
                    // Customers linked to the scoped member projects only (#18).
                    $userId = (string) ($this->permissionService->getCurrentUserId() ?? '');
                    $customers = $this->projectService->getMemberProjectsDirectory($userId, 500)['customers'];
                    if ($query !== '') {
                        $needle = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
                        $customers = array_values(array_filter($customers, static function (array $customer) use ($needle): bool {
                            $name = function_exists('mb_strtolower') ? mb_strtolower((string)($customer['name'] ?? ''), 'UTF-8') : strtolower((string)($customer['name'] ?? ''));
                            $email = function_exists('mb_strtolower') ? mb_strtolower((string)($customer['email'] ?? ''), 'UTF-8') : strtolower((string)($customer['email'] ?? ''));
                            return str_contains($name, $needle) || str_contains($email, $needle);
                        }));
                    }
                } else {
                    $userId = (string) ($this->permissionService->getCurrentUserId() ?? '');
                    $customers = $this->projectService->getAdministeredProjectsDirectory($userId, 500)['customers'];
                    if ($query !== '') {
                        $needle = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
                        $customers = array_values(array_filter($customers, static function (array $customer) use ($needle): bool {
                            $name = function_exists('mb_strtolower') ? mb_strtolower((string)($customer['name'] ?? ''), 'UTF-8') : strtolower((string)($customer['name'] ?? ''));
                            $email = function_exists('mb_strtolower') ? mb_strtolower((string)($customer['email'] ?? ''), 'UTF-8') : strtolower((string)($customer['email'] ?? ''));
                            return str_contains($name, $needle) || str_contains($email, $needle);
                        }));
                    }
                }
                $customers = array_slice($customers, 0, $limit);
                $options = array_map(static function (array $customer): array {
                    return [
                        'value' => (string)$customer['id'],
                        'label' => (string)$customer['name'],
                    ];
                }, $customers);

                return new JSONResponse([
                    'success' => true,
                    'type' => 'customer',
                    'options' => $options,
                ]);
            }

            if ($type === 'assignee') {
                $projectIdParam = $this->normalizeOptionalPositiveInt($this->request->getParam('project_id'));
                if ($scopeIds !== null) {
                    // Scoped staff (#18): assignees come from the member
                    // projects' effective teams only — never the global
                    // agent directory, never another project's roster. A
                    // project outside the scope yields no options.
                    $requestedProjectId = ($projectIdParam === false || $projectIdParam === null) ? null : $projectIdParam;
                    if ($requestedProjectId !== null && !in_array($requestedProjectId, $scopeIds, true)) {
                        return new JSONResponse([
                            'success' => true,
                            'type' => 'assignee',
                            'options' => [],
                        ]);
                    }
                    $memberProjects = $requestedProjectId !== null ? [$requestedProjectId] : $scopeIds;
                    $byId = [];
                    foreach ($memberProjects as $memberProjectId) {
                        foreach ($this->projectService->getEffectiveProjectMembers((int)$memberProjectId) as $member) {
                            $memberUid = (string)($member['user_id'] ?? '');
                            if ($memberUid === '' || isset($byId[$memberUid])) {
                                continue;
                            }
                            if ($this->groupManager->isInGroup($memberUid, PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
                                continue;
                            }
                            $byId[$memberUid] = [
                                'user_id' => $memberUid,
                                'user_name' => (string)($member['user_name'] ?? $memberUid) . ' (Project Team)',
                                'is_project_member' => true,
                            ];
                        }
                    }
                    $users = array_values($byId);
                    if ($query !== '') {
                        $needle = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
                        $users = array_values(array_filter($users, static function (array $user) use ($needle): bool {
                            $hay = function_exists('mb_strtolower')
                                ? mb_strtolower(((string)($user['user_name'] ?? '')) . ' ' . ((string)($user['user_id'] ?? '')), 'UTF-8')
                                : strtolower(((string)($user['user_name'] ?? '')) . ' ' . ((string)($user['user_id'] ?? '')));
                            return str_contains($hay, $needle);
                        }));
                    }
                    usort($users, static fn (array $a, array $b): int => strcmp((string)$a['user_name'], (string)$b['user_name']));
                    $users = array_slice($users, 0, $limit);
                } else {
                    $users = $this->collectAssignableUsers(
                        ($projectIdParam === false || $projectIdParam === null) ? null : $projectIdParam,
                        $query,
                        $limit
                    );
                }
                $options = array_map(static function (array $user): array {
                    return [
                        'value' => (string)$user['user_id'],
                        'label' => (string)$user['user_name'],
                    ];
                }, $users);

                return new JSONResponse([
                    'success' => true,
                    'type' => 'assignee',
                    'options' => $options,
                ]);
            }

            return new JSONResponse([
                'success' => false,
                'message' => $l->t('invalid_parameters')
            ], 400);
        } catch (\Throwable $e) {
            $this->logger->error('Filter option search failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 500);
        }
    }

    /**
     * API: Get single ticket
     */
    #[NoAdminRequired]
    public function apiShow(int $id): JSONResponse
    {
        $resolved = $this->resolveTicketForApiRead($id);
        if ($resolved instanceof JSONResponse) {
            return $resolved;
        }

        $ticket = $resolved;
        return new JSONResponse([
            'id' => $ticket->getId(),
            'ticket_number' => $ticket->getTicketNumber(),
            'title' => $ticket->getTitle(),
            'description' => $ticket->getDescription(),
            'status' => $ticket->getStatus(),
            'priority' => $ticket->getPriority(),
            'category' => $ticket->getCategory(),
            'customer_name' => $ticket->getCustomerName(),
            'customer_email' => $ticket->getCustomerEmail(),
            'assigned_to' => $ticket->getAssignedTo(),
            // NN-02: co-assignee roster is staff-only — never on customer/requester serializers.
            // canViewHelpdeskOverview matches the read gate (admins are staff
            // even outside helpdesk_agents — isAgent() would hide the key).
            ...($this->permissionService->canViewHelpdeskOverview((string)($this->permissionService->getCurrentUserId() ?? ''))
                ? ['co_assignees' => $this->assigneeService?->getCoAssigneeUserIds((int)$ticket->getId()) ?? []]
                : []),
        ]);
    }

    /**
     * Upload attachment to ticket
     */
    #[NoAdminRequired]
    public function uploadAttachment(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            // Authorize the surviving ticket (same merge hop as addComment).
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            // Align with addComment: anyone who may reply may attach files to that reply.
            // canEditTicket is staff-scoped (global or project Agent+) and
            // blocked project Support Users from reply uploads — reply
            // permission intentionally stays at comment level here (#32 audit).
            if (!$this->permissionService->canCommentOnTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();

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
            $validation = $this->attachmentUploadService->validateUploadedFile($file);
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
            if ($commentId !== null && !$this->commentBelongsToTicket($ticket, $commentId)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_parameters')
                ], 400);
            }

            $attachment = $this->ticketService->addAttachmentFromUploadedFile(
                $activeId,
                (string)$file['tmp_name'],
                $originalName,
                (int)$file['size'],
                $mimeType,
                $commentId,
                false,
                $this->buildTicketCommentAuthzAssert(),
                false
            );

            $payload = [
                'success' => true,
                'message' => $l->t('file_uploaded'),
                'attachment' => [
                    'id' => $attachment->getId(),
                    'fileName' => $attachment->getFileName(),
                    'fileSize' => $attachment->getFormattedFileSize(),
                ],
            ];
            if ($activeId !== $id) {
                $payload['redirected_from'] = $id;
            }

            return new JSONResponse($payload);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (\Throwable $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ], 409);
            }
            $this->logger->error('Ticket upload comment attachment failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Download attachment
     *
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function downloadAttachment(int $ticketId, int $attachmentId): \OCP\AppFramework\Http\Response
    {
        $resolved = $this->resolveTicketForApiRead($ticketId);
        if ($resolved instanceof JSONResponse) {
            return $resolved;
        }

        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $ticketId = $resolved->getId();

            $attachment = $this->findAttachmentForTicket($ticketId, $attachmentId);
            if ($attachment === null) {
                return new JSONResponse([
                    'error' => $l->t('attachment_not_found')
                ], 404);
            }

            if (!$this->ticketService->canViewerAccessAttachment(
                $attachment,
                $this->permissionService->canViewInternalNotes($resolved)
            )) {
                return new JSONResponse([
                    'error' => $l->t('attachment_not_found')
                ], 404);
            }

            $requestInline = $this->request->getParam(AttachmentDisplayHelper::INLINE_QUERY_PARAM) === '1';
            $result = $this->attachmentDelivery->buildStreamResponse($attachment, $ticketId, $requestInline);
            if (!$result['ok']) {
                return new JSONResponse(['error' => $l->t($result['error'])], $result['status']);
            }

            return $result['response'];
        } catch (\Exception $e) {
            $this->logger->error('Ticket download attachment failed', ['exception' => $e]);
            return new JSONResponse([
                'error' => $l->t('an_error_occurred')
            ], 400);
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
     * Delete attachment
     */
    #[NoAdminRequired]
    public function deleteAttachment(int $ticketId, int $attachmentId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            // Authorize the surviving ticket under the shared workflow lock path.
            $resolved = $this->resolveActiveTicketForStaffMutate($ticketId);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;

            if (!$this->permissionService->canEditTicket($ticket)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied')
                ], 403);
            }

            $activeId = (int) $ticket->getId();

            // Row + file removal under the ticket workflow lock; re-check edit
            // authz on the locked entity (closes demotion/move TOCTOU).
            $this->ticketService->deleteAttachment(
                $activeId,
                $attachmentId,
                $this->buildTicketEditAuthzAssert()
            );

            return new JSONResponse([
                'success' => true,
                'message' => $l->t('attachment_deleted_successfully')
            ]);
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied')
            ], 403);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('workflow_busy_try_again')
                ], 409);
            }
            if ($e->getMessage() === 'Attachment not found') {
                return new JSONResponse([
                    'success' => false,
                    'message' => $l->t('attachment_not_found')
                ], 404);
            }
            $this->logger->error('Ticket delete attachment failed', ['exception' => $e]);
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Ensure a provided comment belongs to the same ticket.
     * Staff may bind attachments to internal notes; guests never see those ids.
     */
    private function commentBelongsToTicket($ticket, int $commentId): bool
    {
        try {
            $includeInternal = $this->permissionService->canViewInternalNotes($ticket);
            $comments = $this->ticketService->getComments((int)$ticket->getId(), $includeInternal);
            foreach ($comments as $comment) {
                if ((int) $comment->getId() === $commentId) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to validate comment ownership for attachment upload', [
                'ticket_id' => $ticket->getId(),
                'comment_id' => $commentId,
                'exception' => $e,
            ]);
        }
        return false;
    }

    /**
     * Legacy CSV export — GET removed (CSRF session-exfil). Use ExportController POST.
     */
    #[NoAdminRequired]
    public function exportCsv(): \OCP\AppFramework\Http\Response
    {
        $l = $this->l10nFactory->get('ticketcheck');
        return new \OCP\AppFramework\Http\JSONResponse([
            'error' => $l->t('use_export_ui'),
            'message' => $l->t('use_export_ui'),
        ], 410);
    }

    /**
     * Legacy single-ticket HTML export — GET removed (CSRF session-exfil,
     * same class as exportCsv). Prefer the Export UI / CSRF-protected POSTs.
     */
    #[NoAdminRequired]
    public function exportPdf(int $id): \OCP\AppFramework\Http\Response
    {
        $l = $this->l10nFactory->get('ticketcheck');
        return new \OCP\AppFramework\Http\JSONResponse([
            'error' => $l->t('use_export_ui'),
            'message' => $l->t('use_export_ui'),
        ], 410);
    }

    /**
     * Bulk action on multiple tickets
     */
    #[NoAdminRequired]
    public function bulkAction(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse(['error' => $l->t('access_denied_use_customer_portal')], 403);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        try {
            $action = (string) $this->request->getParam('action', '');
            $ticketIds = $this->request->getParam('ticket_ids', []);
            $data = $this->request->getParam('data', []);
            if (!is_array($data)) {
                $data = [];
            }

            if (!is_array($ticketIds) || $ticketIds === []) {
                return new JSONResponse(['error' => $l->t('ticket_ids_array_required')], 400);
            }

            // Hard cap prevents accidental DoS / timeout from huge selections.
            $maxBulk = 100;
            if (count($ticketIds) > $maxBulk) {
                return new JSONResponse([
                    'error' => $l->t('too_many_requests'),
                ], 400);
            }

            // An unknown action must fail the whole request up front (400) —
            // never per-item "unknown_action" successes-status-200 noise.
            if (!in_array($action, ['assign', 'priority', 'status', 'delete'], true)) {
                return new JSONResponse(['error' => $l->t('unknown_action')], 400);
            }

            $statusMap = [
                'open' => 'new',
                'in_progress' => 'in_progress',
                'inprogress' => 'in_progress',
                'working' => 'in_progress',
                'waiting_customer' => 'waiting',
                'resolved' => 'done',
                'closed' => 'done',
            ];

            $results = [];
            $successCount = 0;

            foreach ($ticketIds as $ticketIdRaw) {
                $ticketId = (int) $ticketIdRaw;
                if ($ticketId <= 0) {
                    $results[] = ['id' => $ticketIdRaw, 'success' => false, 'error' => $l->t('invalid_parameters')];
                    continue;
                }

                try {
                    // Resolve via getActiveTicket only — never ticketMapper->find first
                    // (DoesNotExist used to fall through to operation_failed vs foreign ticket_not_found).
                    try {
                        $active = $this->ticketService->getActiveTicket($ticketId);
                    } catch (\Throwable $e) {
                        $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('ticket_not_found')];
                        continue;
                    }
                    $activeId = (int) $active->getId();
                    if ($action === 'delete' && $activeId !== $ticketId) {
                        $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('operation_failed')];
                        continue;
                    }
                    $ticket = $active;
                    $ticketId = $activeId;

                    // Uniform not-found for no project view; capability deny stays access_denied.
                    if (!$this->permissionService->canViewTicketWithProjectAccess($ticket)) {
                        $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('ticket_not_found')];
                        continue;
                    }
                    if (!$this->permissionService->canEditTicket($ticket)) {
                        $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('access_denied')];
                        continue;
                    }

                    switch ($action) {
                        case 'assign':
                            if (!array_key_exists('assigned_to', $data)) {
                                $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('invalid_parameters')];
                                break;
                            }
                            $assignee = $data['assigned_to'];
                            $assigneeId = ($assignee === null || $assignee === '') ? null : (string) $assignee;
                            $this->ticketService->assignTicket(
                                $ticketId,
                                $assigneeId,
                                $this->buildTicketEditAuthzAssert()
                            );
                            $successCount++;
                            $results[] = ['id' => $ticketId, 'success' => true];
                            break;

                        case 'priority':
                            if (!isset($data['priority']) || $data['priority'] === '') {
                                $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('invalid_parameters')];
                                break;
                            }
                            $this->ticketService->updateTicket(
                                $ticketId,
                                ['priority' => (string) $data['priority']],
                                $this->buildTicketEditAuthzAssert()
                            );
                            $successCount++;
                            $results[] = ['id' => $ticketId, 'success' => true];
                            break;

                        case 'status':
                            if (!isset($data['status']) || $data['status'] === '') {
                                $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('invalid_parameters')];
                                break;
                            }
                            $normalized = $statusMap[$data['status']] ?? (string) $data['status'];
                            if (!in_array($normalized, Ticket::getStatuses(), true)) {
                                $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('invalid_parameters')];
                                break;
                            }
                            $this->ticketService->changeStatus(
                                $ticketId,
                                $normalized,
                                $this->buildTicketEditAuthzAssert()
                            );
                            $successCount++;
                            $results[] = ['id' => $ticketId, 'success' => true];
                            break;

                        case 'delete':
                            if (!$this->permissionService->canDeleteTicket($ticket)) {
                                $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('access_denied')];
                                break;
                            }
                            // Full cascade under workflow lock; re-assert delete authz on locked entity.
                            $this->ticketService->deleteTicket(
                                $ticketId,
                                $this->buildTicketDeleteAuthzAssert()
                            );
                            $successCount++;
                            $results[] = ['id' => $ticketId, 'success' => true];
                            break;

                        default:
                            $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('unknown_action')];
                    }
                } catch (AppAccessDeniedException $e) {
                    $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('access_denied')];
                } catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
                    // Uniform with foreign-project deny (no missing-vs-inaccessible oracle).
                    $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('ticket_not_found')];
                } catch (IllegalStatusTransitionException $e) {
                    $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('status_transition_not_allowed')];
                } catch (\Throwable $e) {
                    $message = $e->getMessage();
                    if ($message === 'Cannot modify a ticket that has been merged into another ticket'
                        || TicketWorkflowLock::isContention($e)) {
                        $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('operation_failed')];
                    } else {
                        $results[] = ['id' => $ticketId, 'success' => false, 'error' => $l->t('operation_failed')];
                    }
                }
            }

            return new JSONResponse([
                'success' => true,
                'processed' => count($results),
                'succeeded' => $successCount,
                'failed' => count($results) - $successCount,
                'results' => $results
            ]);
        } catch (\Exception $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['error' => $l->t('workflow_busy_try_again')], 409);
            }
            return new JSONResponse(['error' => $l->t('request_failed')], 400);
        }
    }

    /**
     * Get available users for project assignment (agents/admins only)
     */
    #[NoAdminRequired]
    public function getProjectUsers(int $projectId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            return new JSONResponse(['error' => $l->t('access_denied')], 403);
        }
        try {
            return new JSONResponse([
                'success' => true,
                'users' => $this->collectAssignableUsers($projectId, null, 50)
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Ticket get available agents failed', ['exception' => $e]);
            $l = $this->l10nFactory->get('ticketcheck');
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('an_error_occurred')
            ], 400);
        }
    }

    /**
     * Search assignable users for a specific ticket (assignment + watchers).
     */
    #[NoAdminRequired]
    public function searchAssignableUsers(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
        }

        $query = trim((string)$this->request->getParam('query', ''));
        $limit = $this->normalizeOptionalPositiveInt($this->request->getParam('limit'));
        if ($limit === false || $limit === null) {
            $limit = 25;
        }
        $limit = max(5, min($limit, 50));

        try {
            $resolved = $this->resolveActiveTicketForStaffMutate($id);
            if ($resolved instanceof JSONResponse) {
                return $resolved;
            }
            $ticket = $resolved;
            if (!$this->permissionService->canEditTicket($ticket)) {
                return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
            }

            return new JSONResponse([
                'success' => true,
                'users' => $this->collectAssignableUsers($ticket->getProjectId(), $query, $limit)
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Assignable users search failed', ['ticket_id' => $id, 'exception' => $e]);
            return new JSONResponse(['success' => false, 'message' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Directory search for bulk-assign picker (helpdesk agents/admins roster).
     * Never ask operators to type raw UIDs — pick from this list only.
     */
    #[NoAdminRequired]
    public function searchBulkAssignableUsers(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->permissionService->isGuest()) {
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
        }
        if (!$this->permissionService->canViewHelpdeskOverview((string) ($this->permissionService->getCurrentUserId() ?? ''))) {
            return new JSONResponse(['success' => false, 'message' => $l->t('access_denied')], 403);
        }

        $query = trim((string)$this->request->getParam('query', ''));
        $limit = $this->normalizeOptionalPositiveInt($this->request->getParam('limit'));
        if ($limit === false || $limit === null) {
            $limit = 25;
        }
        $limit = max(5, min($limit, 50));
        $projectId = $this->normalizeOptionalPositiveInt($this->request->getParam('project_id'));

        try {
            return new JSONResponse([
                'success' => true,
                'users' => $this->collectAssignableUsers(
                    ($projectId === false || $projectId === null) ? null : $projectId,
                    $query,
                    $limit
                ),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Bulk assignable users search failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'message' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Re-assert delete authz on the locked fresh ticket entity.
     *
     * @return callable(Ticket):void
     */
    private function buildTicketDeleteAuthzAssert(): callable
    {
        return function (Ticket $fresh): void {
            if (!$this->permissionService->canDeleteTicket($fresh)) {
                throw new AppAccessDeniedException('access_denied');
            }
        };
    }

    /**
     * Re-assert edit authz on the locked fresh ticket entity.
     *
     * @return callable(Ticket):void
     */
    private function buildTicketEditAuthzAssert(): callable
    {
        return function (Ticket $fresh): void {
            if (!$this->permissionService->canEditTicket($fresh)) {
                throw new AppAccessDeniedException('access_denied');
            }
        };
    }

    /**
     * Re-assert comment authz on the locked fresh ticket entity.
     *
     * @return callable(Ticket):void
     */
    private function buildTicketCommentAuthzAssert(): callable
    {
        return function (Ticket $fresh): void {
            if (!$this->permissionService->canCommentOnTicket($fresh)) {
                throw new AppAccessDeniedException('access_denied');
            }
        };
    }

    /**
     * Re-assert edit + project-move authz on the locked fresh ticket entity.
     *
     * @return callable(Ticket):void
     */
    private function buildTicketUpdateAuthzAssert(?int $targetProjectId): callable
    {
        return function (Ticket $fresh) use ($targetProjectId): void {
            if (!$this->permissionService->canEditTicket($fresh)) {
                throw new AppAccessDeniedException('access_denied');
            }
            if (!$this->permissionService->canMoveTicketToProject($fresh, $targetProjectId)) {
                throw new AppAccessDeniedException('access_denied');
            }
        };
    }

    /**
     * Projects/customers the current user may pick on create/edit forms.
     *
     * @return array{projects: list<array<string, mixed>>, customers: list<array<string, mixed>>}
     */
    private function resolveEditableProjectsAndCustomers(): array
    {
        if ($this->permissionService->canBrowseGlobalProjectDirectory()) {
            return [
                'projects' => $this->projectService->getAllProjects(500, 0),
                'customers' => $this->projectService->getAllCustomers(500, 0),
            ];
        }

        $userId = (string) ($this->permissionService->getCurrentUserId() ?? '');
        if ($this->staffTicketListScope() !== null) {
            // Project-only staff (#18) on the scoped list: member projects
            // (any effective role), not Admin-role projects only — otherwise
            // Support/Agent members would see tickets they cannot filter.
            // Create/edit forms stay overview-gated, so this widening only
            // affects picker options within their own membership.
            return $this->projectService->getMemberProjectsDirectory($userId, 500);
        }
        return $this->projectService->getAdministeredProjectsDirectory($userId, 500);
    }

    /**
     * Validate a project_id change and sync customer fields when the project actually moves.
     *
     * @return array{error: ?JSONResponse, fields: array<string, mixed>}
     */
    private function prepareTicketProjectChange(Ticket $ticket, ?int $projectId): array
    {
        $l = $this->l10nFactory->get('ticketcheck');
        $currentRaw = $ticket->getProjectId();
        $currentId = $currentRaw !== null && $currentRaw !== '' ? (int) $currentRaw : null;

        if (!$this->permissionService->canMoveTicketToProject($ticket, $projectId)) {
            return [
                'error' => new JSONResponse([
                    'success' => false,
                    'message' => $l->t('access_denied'),
                ], 403),
                'fields' => [],
            ];
        }

        if ($projectId === $currentId) {
            return ['error' => null, 'fields' => []];
        }

        if ($projectId === null) {
            return [
                'error' => null,
                'fields' => [
                    'customer_id' => null,
                ],
            ];
        }

        $project = $this->projectService->getProject($projectId);
        if ($project === null) {
            return [
                'error' => new JSONResponse([
                    'success' => false,
                    'message' => $l->t('invalid_project_id'),
                ], 400),
                'fields' => [],
            ];
        }

        $fields = [
            'customer_id' => isset($project['customer_id']) && $project['customer_id'] !== ''
                ? (int) $project['customer_id']
                : null,
        ];
        if (!empty($project['customer_email'])) {
            $fields['customer_email'] = (string) $project['customer_email'];
        }
        if (!empty($project['customer_name'])) {
            $fields['customer_name'] = (string) $project['customer_name'];
        }

        return ['error' => null, 'fields' => $fields];
    }

    /**
     * @return int|null|false int for valid positive IDs, null when empty, false when invalid
     */
    private function normalizeOptionalPositiveInt(mixed $projectIdParam): int|null|false
    {
        if ($projectIdParam === null || $projectIdParam === '') {
            return null;
        }

        if (is_int($projectIdParam)) {
            return $projectIdParam > 0 ? $projectIdParam : false;
        }

        if (is_string($projectIdParam)) {
            $trimmed = trim($projectIdParam);
            if ($trimmed === '') {
                return null;
            }
            if (!ctype_digit($trimmed)) {
                return false;
            }
            $projectId = (int)$trimmed;
            return $projectId > 0 ? $projectId : false;
        }

        return false;
    }

    /**
     * @return array{id: int, ticket_number: string, title: string, customer_name: string, customer_email: string, status: string, priority: string}
     */
    /**
     * Display name for a lifecycle actor uid (edited_by/deleted_by). Falls
     * back to the raw uid when the account is gone — never null leaking into
     * the template.
     */
    /**
     * "Source: defect report" backlink (geo-maps spec US-002 AC-7): only
     * defect-report writes ever set source_ref, so a non-null ref + an
     * enabled defectcheck app is a safe gate — this also covers the
     * guest-actor path whose created_by is 'portal:<id>' rather than
     * 'defect-report'. Returns null when no provenance exists.
     */
    private function defectReportUrlFor(Ticket $ticket): ?string
    {
        $ref = $ticket->getSourceRef();
        if ($ref === null || trim($ref) === '') {
            return null;
        }
        try {
            $appManager = \OCP\Server::get(\OCP\App\IAppManager::class);
            if (!$appManager->isEnabledForUser('defectcheck')) {
                return null;
            }
            return $this->urlGenerator->linkToRoute('defectcheck.page.reports')
                . '?ref=' . urlencode(trim($ref));
        } catch (\Throwable) {
            return null;
        }
    }

    private function displayNameForUid(?string $uid): ?string
    {
        if ($uid === null || $uid === '') {
            return null;
        }
        $user = $this->userManager->get($uid);
        $name = $user !== null ? trim((string)$user->getDisplayName()) : '';
        return $name !== '' ? $name : $uid;
    }

    /**
     * uid → display name for the primary assignees of a ticket page (#35).
     *
     * @param \OCA\Ticketcheck\Db\Ticket[] $tickets
     * @return array<string, string>
     */
    private function assigneeNameMap(array $tickets): array
    {
        $map = [];
        foreach ($tickets as $ticket) {
            $uid = trim((string)($ticket->getAssignedTo() ?? ''));
            if ($uid !== '' && !isset($map[$uid])) {
                $map[$uid] = $this->displayNameForUid($uid) ?? $uid;
            }
        }
        return $map;
    }

    /**
     * Provenance badge for a moved comment (NN-B11): ticket number + link
     * only when the reader may view the source ticket; generic otherwise.
     *
     * @return array{number: string, url: string}|'generic'|null
     */
    private function movedFromBadge(\OCA\Ticketcheck\Db\Comment $comment)
    {
        $sourceId = $comment->getMovedFromTicketId();
        if ($sourceId === null) {
            return null;
        }
        try {
            $source = $this->ticketMapper->find((int)$sourceId);
        } catch (\Throwable) {
            return 'generic';
        }
        if (!$this->permissionService->canViewTicket($source)) {
            return 'generic';
        }
        return [
            'number' => (string)$source->getTicketNumber(),
            'url' => $this->urlGenerator->linkToRoute('ticketcheck.ticket.show', ['id' => (int)$source->getId()]),
        ];
    }

    /**
     * Which direction (if any) this actor may toggle the comment:
     * 'internal' | 'public' | null — drives the one-click menu item.
     */
    private function commentToggleTarget(\OCA\Ticketcheck\Db\Comment $comment, Ticket $ticket): ?string
    {
        if ($comment->getIsInternal()) {
            return $this->permissionService->canToggleCommentVisibility($comment, $ticket, false) ? 'public' : null;
        }
        return $this->permissionService->canToggleCommentVisibility($comment, $ticket, true) ? 'internal' : null;
    }

    /**
     * In-thread move system lines built from helpdesk_comment_moves audit
     * rows, one per batch, rendered on BOTH sides of a move (MH-B09a).
     *
     * @return list<array<string, mixed>>
     */
    private function moveSystemLines(int $ticketId): array
    {
        if ($this->commentMoveMapper === null) {
            return [];
        }
        $batches = [];
        foreach ($this->commentMoveMapper->findForTicket($ticketId) as $row) {
            $batches[$row->getBatchId()][] = $row;
        }
        $lines = [];
        foreach ($batches as $batchId => $rows) {
            $first = $rows[0];
            $commentCount = 0;
            $attachmentCount = 0;
            foreach ($rows as $row) {
                if ($row->getItemKind() === 'comment') {
                    $commentCount++;
                } else {
                    $attachmentCount++;
                }
            }
            $isOut = (int)$first->getSourceTicketId() === $ticketId;
            $counterpartId = $isOut ? (int)$first->getTargetTicketId() : (int)$first->getSourceTicketId();
            $counterpart = 'generic';
            try {
                $counterpartTicket = $this->ticketMapper->find($counterpartId);
                if ($this->permissionService->canViewTicket($counterpartTicket)) {
                    $counterpart = [
                        'number' => (string)$counterpartTicket->getTicketNumber(),
                        'url' => $this->urlGenerator->linkToRoute('ticketcheck.ticket.show', ['id' => $counterpartId]),
                    ];
                }
            } catch (\Throwable) {
                $counterpart = 'generic';
            }
            $lines[] = [
                'type' => 'move',
                'time' => $first->getCreatedAt(),
                'data' => [
                    'direction' => $isOut ? 'out' : 'in',
                    'commentCount' => $commentCount,
                    'attachmentCount' => $attachmentCount,
                    'actorName' => $this->displayNameForUid($first->getActorUid()) ?? $first->getActorUid(),
                    'counterpart' => $counterpart,
                    'batchId' => $batchId,
                ],
            ];
        }
        return $lines;
    }

    /**
     * Map a lifecycle failure onto the stable wire contract (error_code +
     * optional per-field map) — one code path for all four staff routes.
     */
    private function lifecycleError(\OCA\Ticketcheck\Exception\CommentLifecycleException $e, \OCP\IL10N $l): JSONResponse
    {
        $code = $e->getErrorCode();
        $messageKey = [
            'comment_not_found' => 'comment_not_found',
            'comment_deleted' => 'comment_deleted',
            'comment_not_deleted' => 'comment_not_deleted',
            'access_denied' => 'access_denied',
            'edit_window_expired' => 'comment_edit_window_expired',
            'ticket_not_found' => 'ticket_not_found',
            'ticket_merged' => 'ticket_merged',
            'too_many_items' => 'move_too_many_items',
            'invalid_selection' => 'move_invalid_selection',
            'content_required' => 'comment_content_required',
            'no_fields' => 'comment_nothing_to_update',
            'attachment_bound_to_comment' => 'attachment_bound_to_comment',
            'idempotency_conflict' => 'idempotency_conflict',
        ][$code] ?? 'an_error_occurred';

        $payload = [
            'success' => false,
            'error_code' => $code,
            'message' => $l->t($messageKey),
        ];
        $fields = $e->getFields();
        if ($fields !== []) {
            $payload['fields'] = array_map(
                static fn (string $fieldKey): string => $l->t($fieldKey),
                $fields
            );
        }
        return new JSONResponse($payload, $e->getHttpStatus());
    }

    /**
     * Lifecycle service accessor — tests constructing the controller without
     * the new dependency get a clean 500 instead of a null deref.
     */
    private function requireCommentLifecycle(): CommentLifecycleService
    {
        if ($this->commentLifecycle === null) {
            throw new \RuntimeException('Comment lifecycle service not wired');
        }
        return $this->commentLifecycle;
    }

    /**
     * Staff comment update — content and/or visibility, per-field atomic
     * authz enforced in the service (spec MH-A02/MH-A12).
     */
    #[NoAdminRequired]
    public function updateComment(int $id, int $commentId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            if ($this->permissionService->isGuest()) {
                return new JSONResponse(['success' => false, 'error_code' => 'access_denied', 'message' => $l->t('access_denied')], 403);
            }
            $contentRaw = $this->request->getParam('content');
            $content = $contentRaw === null ? null : (string)$contentRaw;
            $isInternalRaw = $this->request->getParam('is_internal');
            // Form-encoded "false" is a string — coerce explicitly (NN-A10).
            $isInternal = null;
            if ($isInternalRaw !== null) {
                $isInternal = filter_var($isInternalRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($isInternal === null) {
                    return new JSONResponse([
                        'success' => false,
                        'error_code' => 'invalid_selection',
                        'message' => $l->t('invalid_parameters'),
                    ], 400);
                }
            }
            $comment = $this->requireCommentLifecycle()->updateComment($id, $commentId, $content, $isInternal);
            return new JSONResponse([
                'success' => true,
                'message' => $l->t('comment_updated'),
                'comment' => [
                    'id' => $comment->getId(),
                    'content' => $comment->getContent(),
                    'is_internal' => $comment->getIsInternal(),
                    'edited_at' => $comment->getEditedAt() !== null ? $comment->getEditedAt()->format(\DateTimeInterface::ATOM) : null,
                    'edited_by' => $this->displayNameForUid($comment->getEditedBy()),
                ],
            ]);
        } catch (\OCA\Ticketcheck\Exception\CommentLifecycleException $e) {
            return $this->lifecycleError($e, $l);
        } catch (\Throwable $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['success' => false, 'error_code' => 'conflict', 'message' => $l->t('workflow_busy_try_again')], 409);
            }
            $this->logger->error('Comment update failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error_code' => 'internal_error', 'message' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Staff comment soft-delete — tombstone + bound attachment wipe (US-A04).
     */
    #[NoAdminRequired]
    public function deleteComment(int $id, int $commentId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            if ($this->permissionService->isGuest()) {
                return new JSONResponse(['success' => false, 'error_code' => 'access_denied', 'message' => $l->t('access_denied')], 403);
            }
            $this->requireCommentLifecycle()->softDeleteComment($id, $commentId);
            return new JSONResponse(['success' => true, 'message' => $l->t('comment_deleted')]);
        } catch (\OCA\Ticketcheck\Exception\CommentLifecycleException $e) {
            return $this->lifecycleError($e, $l);
        } catch (\Throwable $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['success' => false, 'error_code' => 'conflict', 'message' => $l->t('workflow_busy_try_again')], 409);
            }
            $this->logger->error('Comment delete failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error_code' => 'internal_error', 'message' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Staff comment purge — tombstone-only, helpdesk admin only (US-A05).
     */
    #[NoAdminRequired]
    public function purgeComment(int $id, int $commentId): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            if ($this->permissionService->isGuest()) {
                return new JSONResponse(['success' => false, 'error_code' => 'access_denied', 'message' => $l->t('access_denied')], 403);
            }
            $this->requireCommentLifecycle()->purgeComment($id, $commentId);
            return new JSONResponse(['success' => true, 'message' => $l->t('comment_purged')]);
        } catch (\OCA\Ticketcheck\Exception\CommentLifecycleException $e) {
            return $this->lifecycleError($e, $l);
        } catch (\Throwable $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['success' => false, 'error_code' => 'conflict', 'message' => $l->t('workflow_busy_try_again')], 409);
            }
            $this->logger->error('Comment purge failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error_code' => 'internal_error', 'message' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Staff selective move — comments (with bound attachments) and/or
     * standalone attachments to another ticket (US-B01/US-B02).
     */
    #[NoAdminRequired]
    public function moveComments(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            if ($this->permissionService->isGuest()) {
                return new JSONResponse(['success' => false, 'error_code' => 'access_denied', 'message' => $l->t('access_denied')], 403);
            }
            $targetId = $this->normalizeOptionalPositiveInt($this->request->getParam('target_ticket_id'));
            if ($targetId === false || $targetId === null) {
                return new JSONResponse([
                    'success' => false,
                    'error_code' => 'invalid_selection',
                    'message' => $l->t('invalid_parameters'),
                    'fields' => ['target_ticket_id' => $l->t('move_select_target_required')],
                ], 400);
            }
            $commentIds = $this->normalizeIdListParam($this->request->getParam('comment_ids', []));
            $attachmentIds = $this->normalizeIdListParam($this->request->getParam('attachment_ids', []));
            $idempotencyKey = $this->request->getParam('idempotency_key');
            if ($idempotencyKey === null) {
                $idempotencyKey = $this->request->getHeader('X-TC-Idempotency-Key');
            }
            // The key is mandatory (spec MH-B08): a move without dedup is
            // not retry-safe — a browser retry would double-move items.
            if ($idempotencyKey === null || trim((string)$idempotencyKey) === '') {
                return new JSONResponse([
                    'success' => false,
                    'error_code' => 'idempotency_key_required',
                    'message' => $l->t('idempotency_key_required'),
                ], 400);
            }
            $receipt = $this->requireCommentLifecycle()->moveCommentsAndAttachments(
                $id,
                $targetId,
                $commentIds,
                $attachmentIds,
                (string)$idempotencyKey
            );
            return new JSONResponse([
                'success' => true,
                'message' => $l->t('move_completed'),
                'batch_id' => $receipt['batch_id'],
                'comments_moved' => $receipt['comments_moved'],
                'attachments_moved' => $receipt['attachments_moved'],
                'cleared_checklist_bindings' => $receipt['cleared_checklist_bindings'],
                'target_ticket_id' => $receipt['target_ticket_id'],
            ]);
        } catch (\OCA\Ticketcheck\Exception\CommentLifecycleException $e) {
            return $this->lifecycleError($e, $l);
        } catch (\Throwable $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['success' => false, 'error_code' => 'conflict', 'message' => $l->t('workflow_busy_try_again')], 409);
            }
            $this->logger->error('Comment move failed', ['exception' => $e]);
            return new JSONResponse(['success' => false, 'error_code' => 'internal_error', 'message' => $l->t('an_error_occurred')], 500);
        }
    }

    /**
     * Accept an array param or a comma-separated id list; only positive ints
     * survive (never trust client id typing).
     *
     * @return int[]
     */
    private function normalizeIdListParam(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $value) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT);
            if ($parsed !== false && $parsed > 0) {
                $ids[] = $parsed;
            }
        }
        return array_values(array_unique($ids));
    }

    private function formatMergeTargetTicket(Ticket $ticket): array
    {
        return [
            'id' => $ticket->getId(),
            'ticket_number' => $ticket->getTicketNumber(),
            'title' => $ticket->getTitle(),
            'customer_name' => $ticket->getCustomerName(),
            'customer_email' => $ticket->getCustomerEmail(),
            'status' => $ticket->getStatus(),
            'priority' => $ticket->getPriority(),
        ];
    }

    /**
     * Collect assignable users with optional text filter.
     *
     * @return array<int, array{user_id: string, user_name: string, is_project_member: bool}>
     */
    private function collectAssignableUsers(?int $projectId, ?string $query, int $limit): array
    {
        $query = $query !== null ? trim($query) : '';
        $normalizedNeedle = $query !== '' ? (function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query)) : '';
        $availableAgents = [];

        if ($projectId !== null) {
            try {
                $projectMembers = $this->projectService->getEffectiveProjectMembers($projectId);
                foreach ($projectMembers as $member) {
                    if ($this->groupManager->isInGroup((string)$member['user_id'], PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
                        continue;
                    }
                    $availableAgents[$member['user_id']] = [
                        'user_id' => $member['user_id'],
                        'user_name' => $member['user_name'] . ' (Project Team)',
                        'is_project_member' => true,
                    ];
                }
            } catch (\Throwable $e) {
                // project lookup failures should not break assignment search
            }
        }

        $helpdeskGroups = ['helpdesk_admins', 'helpdesk_agents'];
        foreach ($helpdeskGroups as $groupName) {
            $group = $this->groupManager->get($groupName);
            if ($group === null) {
                continue;
            }
            $groupUsers = $group->getUsers();
            if (!is_iterable($groupUsers)) {
                continue;
            }
            foreach ($groupUsers as $user) {
                $userId = $user->getUID();
                if (isset($availableAgents[$userId])) {
                    continue;
                }
                if ($this->groupManager->isInGroup($userId, PermissionService::GROUP_HELPDESK_CUSTOMERS)) {
                    continue;
                }
                $availableAgents[$userId] = [
                    'user_id' => $userId,
                    'user_name' => $user->getDisplayName(),
                    'is_project_member' => false,
                ];
            }
        }

        // Fail closed: never fall back to searching all Nextcloud users.
        $availableAgents = array_values($availableAgents);
        if ($normalizedNeedle !== '') {
            $availableAgents = array_values(array_filter($availableAgents, static function (array $user) use ($normalizedNeedle): bool {
                $hayName = function_exists('mb_strtolower') ? mb_strtolower($user['user_name'], 'UTF-8') : strtolower($user['user_name']);
                $hayId = function_exists('mb_strtolower') ? mb_strtolower($user['user_id'], 'UTF-8') : strtolower($user['user_id']);
                return str_contains($hayName, $normalizedNeedle) || str_contains($hayId, $normalizedNeedle);
            }));
        }

        usort($availableAgents, static function (array $a, array $b): int {
            if ($a['is_project_member'] && !$b['is_project_member']) return -1;
            if (!$a['is_project_member'] && $b['is_project_member']) return 1;
            return strcmp($a['user_name'], $b['user_name']);
        });

        return array_slice($availableAgents, 0, $limit);
    }

    private function mapMergeExceptionMessage(\OCP\IL10N $l, \InvalidArgumentException $e): string
    {
        $message = trim($e->getMessage());
        // Uniform not-found for missing and non-editable targets (no existence oracle).
        if ($message === 'ticket_not_found'
            || str_starts_with($message, 'Permission denied')) {
            return $l->t('ticket_not_found');
        }

        return match ($message) {
            'Either target_id or target_ticket_number is required' => $l->t('target_ticket_required'),
            default => $l->t('merge_failed'),
        };
    }

    /**
     * Map workflow InvalidArgumentException text to stable l10n keys (no internal leak).
     */
    private function mapWorkflowClientMessage(\InvalidArgumentException $e, \OCP\IL10N $l): string
    {
        $message = trim($e->getMessage());
        if ($message === 'ticket_not_found'
            || $message === ''
            || str_starts_with($message, 'Permission denied')) {
            return $l->t('ticket_not_found');
        }
        if (TicketWorkflowLock::isContention($e) || str_contains($message, 'expand ticket locks')) {
            return $l->t('workflow_busy_try_again');
        }
        if (str_contains($message, 'merged')) {
            return $l->t('ticket_already_merged');
        }
        if (str_contains($message, 'Link does not belong')) {
            return $l->t('invalid_parameters');
        }
        if (str_contains($message, 'Link already exists') || str_contains($message, 'already watching')) {
            return $l->t('already_exists');
        }
        if (str_contains($message, 'Cannot link a ticket to itself') || str_contains($message, 'Invalid link type')) {
            return $l->t('invalid_parameters');
        }
        if (str_contains($message, 'already_primary')) {
            return $l->t('already_primary_assignee');
        }
        if (str_contains($message, 'max_coassignees')) {
            return $l->t('max_coassignees_reached');
        }
        if (str_contains($message, 'no_assignable_members') || str_contains($message, 'group_not_assignable')) {
            return $l->t('no_assignable_team_members');
        }
        if (str_contains($message, 'not_assignable')) {
            return $l->t('invalid_parameters');
        }
        if (str_contains($message, 'User not found') || str_contains($message, 'not an assignable') || str_contains($message, 'Guests cannot')) {
            return $l->t('invalid_parameters');
        }
        if (str_contains($message, 'At least 2') || str_contains($message, 'title and description') || str_contains($message, '255')) {
            return $l->t('invalid_parameters');
        }
        if (str_contains($message, 'closed ticket') || str_contains($message, 'Cannot split')) {
            return $l->t('split_failed');
        }

        return $l->t('an_error_occurred');
    }


    /**
     * Surviving ticket for staff mutations.
     * Missing → 404 ticket_not_found; AuthZ deny → 403 access_denied (never 404-as-deny).
     *
     * @return Ticket|JSONResponse
     */
    private function resolveActiveTicketForStaffMutate(int $id)
    {
        $l = $this->l10nFactory->get('ticketcheck');
        try {
            $ticket = $this->ticketService->getActiveTicket($id);
        } catch (DoesNotExistException|MultipleObjectsReturnedException) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('ticket_not_found'),
            ], Http::STATUS_NOT_FOUND);
        }

        if (!$this->permissionService->canViewTicketWithProjectAccess($ticket)) {
            return new JSONResponse([
                'success' => false,
                'message' => $l->t('access_denied'),
            ], Http::STATUS_FORBIDDEN);
        }

        return $ticket;
    }

    private function ticketNotFoundJsonResponse(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');

        return new JSONResponse([
            'error' => $l->t('ticket_not_found'),
        ], Http::STATUS_NOT_FOUND);
    }

    private function ticketAccessDeniedJsonResponse(): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');

        return new JSONResponse([
            'error' => $l->t('access_denied'),
            'ok' => false,
        ], Http::STATUS_FORBIDDEN);
    }

    /**
     * @return Ticket|JSONResponse
     */
    private function resolveTicketForApiRead(int $id)
    {
        try {
            $ticket = $this->ticketMapper->find($id);
        } catch (DoesNotExistException|MultipleObjectsReturnedException) {
            return $this->ticketNotFoundJsonResponse();
        }

        if (!$this->permissionService->canViewTicketWithProjectAccess($ticket)) {
            return $this->ticketAccessDeniedJsonResponse();
        }

        // After merge, conversation/attachments live on the survivor.
        try {
            $active = $this->ticketService->getActiveTicket($id);
        } catch (\Throwable) {
            return $this->ticketNotFoundJsonResponse();
        }

        if ((int) $active->getId() !== $id
            && !$this->permissionService->canViewTicketWithProjectAccess($active)) {
            return $this->ticketAccessDeniedJsonResponse();
        }

        return $active;
    }
    /**
     * Resolve the `resources` request param to a validated key set.
     * Returns a 422 JSONResponse on violation (uniform, no oracle).
     *
     * @return list<string>|JSONResponse
     */
    private function resolveResourceParam(): array|JSONResponse
    {
        if ($this->ticketResources === null) {
            return [];
        }
        try {
            return $this->ticketResources->resolveWriteKeys($this->request->getParam('resources'));
        } catch (ValidationException $e) {
            return new JSONResponse([
                'error' => $this->l10nFactory->get('ticketcheck')->t('resource_validation_failed'),
                'fields' => $e->getErrors(),
            ], 422);
        }
    }

    /**
     * Write the ticket's resource edge set under the shared write guard.
     * A failure here leaves the ticket with an empty/prior set — never a
     * dangling edge; logged and editable afterwards.
     *
     * @param list<string> $keys
     */
    private function assignTicketResources(int $ticketId, array $keys): void
    {
        $resources = $this->ticketResources;
        if ($resources === null) {
            return;
        }
        try {
            $prior = $resources->keysForTicket($ticketId);
            $resources->withResourceWriteGuard(function () use ($resources, $ticketId, $keys) {
                // Re-validate inside the guard — a catalog delete/disable
                // racing resolveResourceParam() must not land doomed keys (NN-11).
                $resources->assertEnabledKeys($keys);
                $resources->setForTicket($ticketId, $keys);
            });
            $added = array_values(array_diff($keys, $prior));
            $removed = array_values(array_diff($prior, $keys));
            if (($added !== [] || $removed !== []) && $prior !== []) {
                // Activity is best-effort: a publish failure must never
                // roll back an already-consistent edge set.
                try {
                    $ticket = $this->ticketMapper->find($ticketId);
                    $this->activityEventService->logTicketResourcesChanged(
                        (string)($this->userSession->getUser()?->getUID() ?? ''),
                        $ticket,
                        $added,
                        $removed,
                    );
                } catch (\Throwable $ae) {
                    $this->logger->warning('ticketcheck: resource activity emit failed', ['exception' => $ae]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('ticketcheck: resource map write failed', [
                'exception' => $e,
                'ticket' => $ticketId,
            ]);
        }
    }

    /**
     * Resource picker payload for templates: enabled options, full label
     * map, and the ticket's current pairs (incl. disabled/deleted markers).
     */
    private function resourceTemplateParams(?\OCA\Ticketcheck\Db\Ticket $ticket = null): array
    {
        $out = ['resources' => [], 'resourceLabelMap' => [], 'ticketResources' => []];
        if ($this->ticketResources !== null) {
            $out['resources'] = $this->ticketResources->options();
            $out['resourceLabelMap'] = $this->ticketResources->labelMap();
            if ($ticket !== null) {
                $out['ticketResources'] = $this->ticketResources->pairsForTicket((int)$ticket->getId());
            }
        }
        return $out;
    }


    /** Account-less customer_email that can be invited to the portal (NH-01). */
    private function customerCanInvite(\OCA\Ticketcheck\Db\Ticket $ticket): bool
    {
        $email = strtolower(trim((string)$ticket->getCustomerEmail()));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if ($this->guestIdentities !== null && $this->guestIdentities->findByEmail($email) !== null) {
            return false;
        }
        try {
            return empty($this->userManager->getByEmail($email));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Invite an account-less ticket customer to the guest portal (NH-01):
     * find-or-create the identity, grant the ticket's project, send the
     * magic-link invite mail. Idempotent — a second invite reuses the same
     * identity and re-enqueues a fresh OTP mail.
     */
    #[NoAdminRequired]
    public function inviteCustomer(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if (!$this->permissionService->canAccessGuestUserAdministration()) {
            return new JSONResponse(['success' => false, 'error' => $l->t('access_denied')], 403);
        }
        try {
            $ticket = $this->ticketMapper->find($id);
        } catch (\Throwable) {
            return new JSONResponse(['success' => false, 'error' => $l->t('ticket_not_found')], 404);
        }
        if ($this->guestIdentities === null || $this->guestInvite === null) {
            return new JSONResponse(['success' => false, 'error' => $l->t('an_error_occurred')], 503);
        }
        $email = strtolower(trim((string)$ticket->getCustomerEmail()));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return new JSONResponse(['success' => false, 'error' => $l->t('invalid_email_address')], 422);
        }
        if (!empty($this->userManager->getByEmail($email))) {
            return new JSONResponse(['success' => false, 'error' => $l->t('invite_account_exists')], 409);
        }
        $actor = (string)($this->permissionService->getCurrentUserId() ?? 'system');
        [$identity, $reused] = $this->guestIdentities->findOrCreateWithReuse(
            $email, (string)$ticket->getCustomerName(), $actor
        );
        $identityId = (int)$identity->getId();
        if ($ticket->getProjectId()) {
            try {
                $this->guestIdentities->grantProjects($identityId, [(int)$ticket->getProjectId()], null, $actor);
            } catch (\InvalidArgumentException) {
                // Phantom project id on the ticket — invite still proceeds;
                // the identity simply has no project grant.
            }
        }
        $sent = $this->guestInvite->sendInvite($identityId);
        return new JSONResponse([
            'success' => $sent,
            'identity_id' => $identityId,
            'reused' => $reused,
            'invite_sent' => $sent,
        ]);
    }

    #[NoAdminRequired]
    public function attachFileFromNextcloud(int $id): JSONResponse
    {
        $l = $this->l10nFactory->get('ticketcheck');
        if ($this->filesAttachments === null) {
            return new JSONResponse(['error' => $l->t('an_error_occurred'), 'error_code' => 'files_attach_unavailable'], 503);
        }
        $uid = (string)($this->userSession->getUser()?->getUID() ?? '');
        if ($uid === '') {
            return new JSONResponse(['error' => $l->t('access_denied'), 'error_code' => 'access_denied'], 403);
        }

        $resolved = $this->resolveActiveTicketForStaffMutate($id);
        if ($resolved instanceof JSONResponse) {
            return $resolved;
        }
        $ticket = $resolved;
        if (!$this->permissionService->canCommentOnTicket($ticket)) {
            return new JSONResponse(['error' => $l->t('access_denied'), 'error_code' => 'access_denied'], 403);
        }
        $activeId = (int)$ticket->getId();

        $rawFileId = $this->request->getParam('fileId');
        if (!((is_int($rawFileId) || (is_string($rawFileId) && ctype_digit($rawFileId))) && (int)$rawFileId > 0)) {
            return new JSONResponse(['error' => $l->t('invalid_parameters'), 'error_code' => 'invalid_file_id'], 422);
        }
        $fileId = (int)$rawFileId;

        $commentId = $this->normalizeOptionalPositiveInt($this->request->getParam('comment_id'));
        if ($commentId === false || ($commentId !== null && !$this->commentBelongsToTicket($ticket, $commentId))) {
            return new JSONResponse(['error' => $l->t('invalid_parameters'), 'error_code' => 'invalid_parameters'], 400);
        }

        try {
            $attachment = $this->filesAttachments->attachFileToTicket(
                $activeId,
                $uid,
                $fileId,
                $commentId,
                $this->buildTicketCommentAuthzAssert(),
                false,
                false
            );
        } catch (AppAccessDeniedException $e) {
            return new JSONResponse(['error' => $l->t('access_denied'), 'error_code' => 'access_denied'], 403);
        } catch (\InvalidArgumentException $e) {
            $code = match ($e->getMessage()) {
                'files_attach_invalid_file_id' => 'invalid_file_id',
                'files_attach_not_found' => 'file_not_found',
                'file_too_large' => 'attachment_too_large',
                'invalid_attachment' => 'invalid_attachment',
                default => 'invalid_attachment',
            };
            $status = $code === 'file_not_found' ? 404 : 422;
            return new JSONResponse(['error' => $l->t('invalid_parameters'), 'error_code' => $code], $status);
        } catch (\Throwable $e) {
            if (TicketWorkflowLock::isContention($e)) {
                return new JSONResponse(['error' => $l->t('ticket_update_conflict'), 'error_code' => 'conflict'], 409);
            }
            $this->logger->error('Nextcloud Files attachment persist failed', [
                'exception' => $e,
                'ticket_id' => $activeId,
                'uid' => $uid,
                'file_id' => $fileId,
            ]);
            return new JSONResponse(['error' => $l->t('an_error_occurred'), 'error_code' => 'upload_failed'], 500);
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
    }

}
