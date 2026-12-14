<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\TicketController;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\DeletionService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\MergeService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCA\Ticketcheck\Service\SplitService;
use OCA\Ticketcheck\Service\TicketLinkService;
use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Service\TicketWatcherService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TicketControllerFilterOptionsTest extends TestCase
{
    /** @var IRequest&\PHPUnit\Framework\MockObject\MockObject */
    private IRequest $request;
    /** @var PermissionService&\PHPUnit\Framework\MockObject\MockObject */
    private PermissionService $permissionService;
    /** @var ProjectService&\PHPUnit\Framework\MockObject\MockObject */
    private ProjectService $projectService;
    /** @var IGroupManager&\PHPUnit\Framework\MockObject\MockObject */
    private IGroupManager $groupManager;
    /** @var TicketMapper&\PHPUnit\Framework\MockObject\MockObject */
    private TicketMapper $ticketMapper;
    private TicketController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->request = $this->createMock(IRequest::class);
        $ticketService = $this->createMock(TicketService::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $mergeService = $this->createMock(MergeService::class);
        $this->projectService = $this->createMock(ProjectService::class);
        $deletionService = $this->createMock(DeletionService::class);
        $this->ticketMapper = $this->createMock(TicketMapper::class);
        $ticketMapper = $this->ticketMapper;
        $attachmentMapper = $this->createMock(AttachmentMapper::class);
        $urlGenerator = $this->createMock(IURLGenerator::class);
        $userSession = $this->createMock(IUserSession::class);
        $safeFilenameService = $this->createMock(SafeFilenameService::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $config = $this->createMock(IConfig::class);
        $this->groupManager = $this->createMock(IGroupManager::class);
        $userManager = $this->createMock(IUserManager::class);
        $logger = $this->createMock(LoggerInterface::class);
        $ticketLinkService = $this->createMock(TicketLinkService::class);
        $ticketWatcherService = $this->createMock(TicketWatcherService::class);
        $splitService = $this->createMock(SplitService::class);
        $activityEventService = $this->createMock(ActivityEventService::class);
        $attachmentUploadService = $this->createMock(AttachmentUploadService::class);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn(string $key): string => $key);
        $l10nFactory->method('get')->with('ticketcheck')->willReturn($l10n);

        $this->permissionService->method('getCurrentUserId')->willReturn('agent1');

        $this->controller = new TicketController(
            'ticketcheck',
            $this->request,
            $ticketService,
            $this->permissionService,
            $mergeService,
            $this->projectService,
            $deletionService,
            $ticketMapper,
            $attachmentMapper,
            $urlGenerator,
            $userSession,
            $safeFilenameService,
            $l10nFactory,
            $config,
            $this->groupManager,
            $userManager,
            $logger,
            $ticketLinkService,
            $ticketWatcherService,
            $splitService,
            $activityEventService,
            $attachmentUploadService,
            $this->createMock(LocaleFormatService::class),
            $this->createMock(NavigationContextService::class),
            $this->createMock(FrontEndAssetService::class),
            new AttachmentDeliveryService($this->createMock(IConfig::class), new SafeFilenameService()),
        );
    }

    private function stubParams(array $params): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($params): mixed {
                return $params[$key] ?? $default;
            }
        );
    }

    private function stubAgentRoster(): void
    {
        $adminsGroup = $this->createMock(IGroup::class);
        $adminsGroup->method('getUsers')->willReturn([
            $this->createConfiguredMock(IUser::class, [
                'getUID' => 'admin_john',
                'getDisplayName' => 'Admin John',
            ]),
        ]);
        $agentsGroup = $this->createMock(IGroup::class);
        $agentsGroup->method('getUsers')->willReturn([
            $this->createConfiguredMock(IUser::class, [
                'getUID' => 'agent_mark',
                'getDisplayName' => 'Agent Mark',
            ]),
            $this->createConfiguredMock(IUser::class, [
                'getUID' => 'customer_jane',
                'getDisplayName' => 'Customer Jane',
            ]),
        ]);
        $this->groupManager->method('get')->willReturnCallback(
            static fn(string $groupName): ?IGroup => match ($groupName) {
                'helpdesk_admins' => $adminsGroup,
                'helpdesk_agents' => $agentsGroup,
                default => null,
            }
        );
        $this->groupManager->method('isInGroup')->willReturnCallback(
            static fn(string $userId, string $group): bool =>
                $group === PermissionService::GROUP_HELPDESK_CUSTOMERS && $userId === 'customer_jane'
        );
    }

    public function testAssigneeOptionsForbiddenForGuests(): void
    {
        $this->permissionService->method('isGuest')->willReturn(true);
        $this->stubParams(['type' => 'assignee']);

        $response = $this->controller->searchFilterOptions();

        self::assertSame(403, $response->getStatus());
        self::assertFalse($response->getData()['success']);
    }

    public function testAssigneeOptionsForbiddenForNonStaff(): void
    {
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('canViewHelpdeskOverview')->willReturn(false);
        $this->stubParams(['type' => 'assignee']);

        $response = $this->controller->searchFilterOptions();

        self::assertSame(403, $response->getStatus());
        self::assertFalse($response->getData()['success']);
    }

    public function testAssigneeOptionsMapRosterAndExcludeCustomers(): void
    {
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('canViewHelpdeskOverview')->willReturn(true);
        $this->stubAgentRoster();
        $this->stubParams(['type' => 'assignee', 'query' => '', 'limit' => 25]);

        $response = $this->controller->searchFilterOptions();
        $data = $response->getData();

        self::assertSame(200, $response->getStatus());
        self::assertTrue($data['success']);
        self::assertSame('assignee', $data['type']);
        $values = array_column($data['options'], 'value');
        sort($values);
        self::assertSame(['admin_john', 'agent_mark'], $values, 'customer-group members must not appear');
        foreach ($data['options'] as $option) {
            self::assertArrayHasKey('value', $option);
            self::assertArrayHasKey('label', $option);
            self::assertNotSame('', $option['label']);
        }
    }

    public function testAssigneeOptionsApplyQueryFilter(): void
    {
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('canViewHelpdeskOverview')->willReturn(true);
        $this->stubAgentRoster();
        $this->stubParams(['type' => 'assignee', 'query' => 'mark', 'limit' => 25]);

        $data = $this->controller->searchFilterOptions()->getData();

        self::assertTrue($data['success']);
        self::assertSame([['value' => 'agent_mark', 'label' => 'Agent Mark']], $data['options']);
    }

    public function testAssigneeOptionsScopedByProject(): void
    {
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('canViewHelpdeskOverview')->willReturn(true);
        $this->projectService->expects(self::once())
            ->method('getEffectiveProjectMembers')
            ->with(42)
            ->willReturn([
                ['user_id' => 'team_a', 'user_name' => 'Project Alice'],
            ]);
        $this->groupManager->method('get')->willReturn(null);
        $this->groupManager->method('isInGroup')->willReturn(false);
        $this->stubParams(['type' => 'assignee', 'query' => '', 'limit' => 25, 'project_id' => 42]);

        $data = $this->controller->searchFilterOptions()->getData();

        self::assertTrue($data['success']);
        self::assertCount(1, $data['options']);
        self::assertSame('team_a', $data['options'][0]['value']);
        self::assertSame('Project Alice (Project Team)', $data['options'][0]['label']);
    }

    private function stubProjectOnlyStaff(array $scopeIds): void
    {
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('canViewHelpdeskOverview')->willReturn(false);
        $this->permissionService->method('canViewStaffTicketList')->willReturn(true);
        $this->permissionService->method('getStaffTicketListProjectIds')->willReturn($scopeIds);
        $this->permissionService->method('canBrowseGlobalProjectDirectory')->willReturn(false);
    }

    public function testProjectOptionsForProjectOnlyStaffStayWithinScope(): void
    {
        // #18: scoped staff get member-project options confined to their
        // effective projects — never the global directory, never other
        // projects (even if a buggy directory handed them back).
        $this->stubProjectOnlyStaff([10, 11]);
        $this->projectService->expects(self::never())->method('getAllProjects');
        $this->projectService->expects(self::never())->method('getAdministeredProjectsDirectory');
        $this->projectService->method('getMemberProjectsDirectory')->willReturn([
            'projects' => [
                ['id' => 10, 'name' => 'Alpha', 'customer_name' => 'Acme'],
                ['id' => 99, 'name' => 'Other Project', 'customer_name' => 'Outside'],
                ['id' => 11, 'name' => 'Beta', 'customer_name' => ''],
            ],
            'customers' => [],
        ]);
        $this->stubParams(['type' => 'project', 'query' => '', 'limit' => 25]);

        $data = $this->controller->searchFilterOptions()->getData();

        self::assertTrue($data['success']);
        self::assertSame(['10', '11'], array_column($data['options'], 'value'));
    }

    public function testCustomerOptionsForProjectOnlyStaffComeFromMemberDirectory(): void
    {
        $this->stubProjectOnlyStaff([10]);
        $this->projectService->expects(self::never())->method('getAllCustomers');
        $this->projectService->expects(self::never())->method('getAdministeredProjectsDirectory');
        $this->projectService->method('getMemberProjectsDirectory')->willReturn([
            'projects' => [['id' => 10, 'name' => 'Alpha', 'customer_name' => 'Acme']],
            'customers' => [['id' => 7, 'name' => 'Acme', 'email' => 'a@example.com']],
        ]);
        $this->stubParams(['type' => 'customer', 'query' => '', 'limit' => 25]);

        $data = $this->controller->searchFilterOptions()->getData();

        self::assertTrue($data['success']);
        self::assertSame([['value' => '7', 'label' => 'Acme']], $data['options']);
    }

    public function testAssigneeOptionsForProjectOnlyStaffUseScopeTeamsOnly(): void
    {
        $this->stubProjectOnlyStaff([10]);
        $this->projectService->expects(self::once())
            ->method('getEffectiveProjectMembers')
            ->with(10)
            ->willReturn([
                ['user_id' => 'member1', 'user_name' => 'Member One'],
                ['user_id' => 'member2', 'user_name' => 'Member Two'],
            ]);
        $this->groupManager->expects(self::never())->method('get');
        $this->groupManager->method('isInGroup')->willReturn(false);
        $this->stubParams(['type' => 'assignee', 'query' => '', 'limit' => 25]);

        $data = $this->controller->searchFilterOptions()->getData();

        self::assertTrue($data['success']);
        self::assertSame(['member1', 'member2'], array_column($data['options'], 'value'));
    }

    public function testAssigneeOptionsForProjectOnlyStaffOutsideScopeAreEmpty(): void
    {
        $this->stubProjectOnlyStaff([10]);
        $this->projectService->expects(self::never())->method('getEffectiveProjectMembers');
        $this->groupManager->expects(self::never())->method('get');
        $this->stubParams(['type' => 'assignee', 'query' => '', 'limit' => 25, 'project_id' => 99]);

        $data = $this->controller->searchFilterOptions()->getData();

        self::assertTrue($data['success']);
        self::assertSame([], $data['options']);
    }

    public function testApiIndexForProjectOnlyStaffNeverLeaksOtherProjects(): void
    {
        // #18: apiIndex goes through the same scoped fetch as the HTML
        // list (shared staffTicketListScope). The mapper receives the
        // project_ids scope filter, and the controller post-filter drops
        // any out-of-scope row a mapper path might hand back.
        $this->stubProjectOnlyStaff([10, 11]);
        $this->ticketMapper->expects(self::never())->method('findAll');
        $inScope = new Ticket();
        $inScope->setId(1);
        $inScope->setProjectId(10);
        $inScope->setTitle('In scope');
        $outScope = new Ticket();
        $outScope->setId(2);
        $outScope->setProjectId(99);
        $outScope->setTitle('Outside scope');
        $noProject = new Ticket();
        $noProject->setId(3);
        $noProject->setProjectId(null);
        $noProject->setTitle('No project');
        $this->ticketMapper->method('search')->willReturnCallback(
            static function (string $query, array $filters) use ($inScope, $outScope, $noProject): array {
                self::assertSame([10, 11], $filters['project_ids'] ?? null);
                return [$inScope, $outScope, $noProject];
            }
        );

        $response = $this->controller->apiIndex();
        $data = $response->getData();

        self::assertSame(200, $response->getStatus());
        self::assertSame([1], array_column($data, 'id'));
    }

    public function testUnknownTypeReturns400(): void
    {
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('canViewHelpdeskOverview')->willReturn(true);
        $this->stubParams(['type' => 'bogus']);

        $response = $this->controller->searchFilterOptions();

        self::assertSame(400, $response->getStatus());
        self::assertFalse($response->getData()['success']);
    }
}
