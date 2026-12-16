<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\CustomerPortalController;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\KBArticleMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\GuestLayoutParamsProvider;
use OCA\Ticketcheck\Service\GuestPasswordPolicyService;
use OCA\Ticketcheck\Service\GuestPortalPageService;
use OCA\Ticketcheck\Service\HtmlSanitizerService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\PortalTicketListFilterService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCA\Ticketcheck\Service\SurveyService;
use OCA\Ticketcheck\Service\TicketLinkService;
use OCA\Ticketcheck\Service\TicketService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-31 (#31, agent-rights spec): /portal "Your tickets" is the current
 * user's own requester-scope list for EVERY NC-managed actor.
 *
 * Cells pinned here (spec AC-31.x, NN-04):
 * - dual-role staff (staff scope wins → isPortalScopedActor false) must load
 *   via findByCreatorOrEmail and must NEVER call findByProjects/findAll —
 *   the team-queue loader that previously leaked other people's tickets.
 * - portalProjects for non-guests derive from the shown ticket set only.
 * - pure staff with zero own tickets get the empty state, not a queue.
 * - guests keep the project-visible loader unchanged; requesters keep the
 *   requester loader (regression guards).
 *
 * Mapper calls are recorded (PHPUnit first-matcher semantics make mixed
 * expects()+willReturnCallback stubs return null — recorders assert on
 * what actually happened instead). Harness mirrors
 * CustomerPortalRequesterProjectTest.
 */
final class CustomerPortalControllerIndexScopeTest extends TestCase
{
    /** @var PermissionService&MockObject */
    private $permissionService;
    /** @var TicketMapper&MockObject */
    private $ticketMapper;
    /** @var ProjectService&MockObject */
    private $projectService;
    /** @var IUserManager&MockObject */
    private $userManager;

    private bool $guest = false;
    private bool $requester = false;
    /** @var list<Ticket> */
    private array $candidates = [];
    /** @var list<int> ticket ids canPortalViewTicket admits */
    private array $viewableIds = [];
    /** @var array<string, list<array>> method → invocations */
    private array $mapperCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->guest = false;
        $this->requester = false;
        $this->candidates = [];
        $this->viewableIds = [];
        $this->mapperCalls = [];
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->ticketMapper = $this->createMock(TicketMapper::class);
        $this->projectService = $this->createMock(ProjectService::class);
        $this->userManager = $this->createMock(IUserManager::class);
    }

    private function ticket(int $id, ?int $projectId, string $createdBy): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId($id);
        $ticket->setProjectId($projectId);
        $ticket->setCreatedBy($createdBy);
        $ticket->setCreatedByGuest(false);
        $ticket->setCustomerName('Customer ' . $id);
        $ticket->setTicketNumber('HD-' . $id);
        $ticket->setStatus(Ticket::STATUS_NEW);
        $ticket->setCreatedAt(new \DateTime('2026-12-01'));
        return $ticket;
    }

    private function calls(string $method): int
    {
        return count($this->mapperCalls[$method] ?? []);
    }

    private function buildController(): CustomerPortalController
    {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name, $default = null) => $default
        );

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(
            static fn (string $key): string => $key
        );
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $this->permissionService->method('isGuest')
            ->willReturnCallback(fn (): bool => $this->guest);
        $this->permissionService->method('isRequester')
            ->willReturnCallback(fn (): bool => $this->requester);
        $this->permissionService->method('getCurrentUserId')
            ->willReturnCallback(fn (): string => $this->guest ? '' : 'dual1');
        $this->permissionService->method('getCurrentUserEmail')
            ->willReturnCallback(fn (): string => $this->guest ? '' : 'dual1@x.io');
        $this->permissionService->method('getCurrentUserDisplayName')->willReturn('Dual One');
        $this->permissionService->method('getAccessibleProjectIds')->willReturn([7, 9]);
        $this->permissionService->method('canPortalViewTicket')->willReturnCallback(
            fn (Ticket $t): bool => in_array($t->getId(), $this->viewableIds, true)
        );

        $calls = &$this->mapperCalls;
        $this->ticketMapper->method('findByCreatorOrEmail')
            ->willReturnCallback(function () use (&$calls): array {
                $calls['findByCreatorOrEmail'][] = func_get_args();
                return $this->candidates;
            });
        foreach (['findByProjects', 'findAll', 'findByCustomerEmail'] as $m) {
            $this->ticketMapper->method($m)
                ->willReturnCallback(function () use (&$calls, $m): array {
                    $calls[$m][] = func_get_args();
                    return [];
                });
        }

        $this->projectService->method('getProject')->willReturnCallback(
            static fn (int $id): ?array => ['id' => $id, 'name' => 'Project ' . $id, 'active' => 1]
        );

        $user = $this->createMock(IUser::class);
        $user->method('getDisplayName')->willReturn('Dual One');
        $this->userManager->method('get')->willReturn($user);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRoute')->willReturn('/apps/ticketcheck/');

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, string $default = '') => $default
        );

        $portalPageService = $this->createMock(GuestPortalPageService::class);
        $portalPageService->method('render')->willReturnCallback(
            static fn (string $tpl, string $page, array $params = []): TemplateResponse =>
                new TemplateResponse('ticketcheck', $tpl, $params)
        );

        return new CustomerPortalController(
            'ticketcheck',
            $request,
            $this->createMock(TicketService::class),
            $this->permissionService,
            $this->projectService,
            $this->ticketMapper,
            $this->createMock(KBArticleMapper::class),
            $this->createMock(AttachmentMapper::class),
            $urlGenerator,
            $this->createMock(IUserSession::class),
            $this->createMock(IGroupManager::class),
            $this->userManager,
            $this->createMock(\OCA\Theming\Service\ThemesService::class),
            $this->createMock(\OCP\ISession::class),
            $this->createMock(EmailPreferencesService::class),
            $this->createMock(SafeFilenameService::class),
            $config,
            $l10nFactory,
            $this->createMock(HtmlSanitizerService::class),
            $this->createMock(IMailer::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(GuestLayoutParamsProvider::class),
            $this->createMock(SurveyService::class),
            $this->createMock(TicketLinkService::class),
            $this->createMock(AttachmentUploadService::class),
            $this->createMock(NavigationContextService::class),
            $portalPageService,
            new GuestPasswordPolicyService(),
            new PortalTicketListFilterService(),
            new AttachmentDeliveryService($this->createMock(IConfig::class), new SafeFilenameService()),
        );
    }

    /** AC-31.1 + NN-04 + AC-31.5: dual-role staff get own tickets only. */
    public function testDualRoleStaffLoadsOwnRequesterScopeNeverProjectQueue(): void
    {
        // Staff scope wins: NOT portal-scoped even if requester-group member.
        $this->guest = false;
        $this->requester = false; // isRequester() returns false for staff users

        $ownA = $this->ticket(1, 7, 'dual1');  // own ticket, project they staff
        $ownB = $this->ticket(2, 9, 'dual1');  // own ticket, foreign project (requester intake)
        $denied = $this->ticket(3, 7, 'dual1'); // own-created but view-denied
        $this->candidates = [$ownA, $ownB, $denied];
        $this->viewableIds = [1, 2];

        $response = $this->buildController()->index();
        $params = $response->getParams();

        // NN-04: requester-scope loader ran; the team-queue loaders never did.
        $this->assertSame(1, $this->calls('findByCreatorOrEmail'));
        $this->assertSame('dual1', $this->mapperCalls['findByCreatorOrEmail'][0][0]);
        $this->assertSame('dual1@x.io', $this->mapperCalls['findByCreatorOrEmail'][0][1]);
        $this->assertSame(0, $this->calls('findByProjects'));
        $this->assertSame(0, $this->calls('findAll'));
        $this->assertSame(0, $this->calls('findByCustomerEmail'));

        $this->assertSame([1, 2], array_map(static fn (Ticket $t) => $t->getId(), $params['tickets']));

        // AC-31.5: project filter derives from the shown set — projects 7 and
        // 9 appear (tickets 1/2), nothing else the user staffs is injected.
        $projectIds = array_map(static fn (array $p) => (int)$p['id'], $params['projects']);
        sort($projectIds);
        $this->assertSame([7, 9], $projectIds);
    }

    /** AC-31.4: pure staff with zero own tickets see the empty state, not the queue. */
    public function testPureStaffWithNoOwnTicketsGetsEmptyList(): void
    {
        $this->guest = false;
        $this->requester = false;
        $this->candidates = [];

        // getAccessibleProjectIds returns [7,9] — they staff projects, yet the
        // portal must show their own (empty) set, not the staffed queue.
        $response = $this->buildController()->index();
        $params = $response->getParams();

        $this->assertSame(1, $this->calls('findByCreatorOrEmail'));
        $this->assertSame(0, $this->calls('findByProjects'));
        $this->assertSame(0, $this->calls('findAll'));
        $this->assertSame([], $params['tickets']);
        $this->assertSame([], $params['projects']);
        $this->assertSame(0, $params['stats']['total']);
    }

    /** AC-31.3: contained guests keep the project-visible loader. */
    public function testGuestKeepsProjectVisibleLoader(): void
    {
        $this->guest = true;
        $this->requester = false;

        $response = $this->buildController()->index();

        $this->assertSame(1, $this->calls('findByProjects'));
        $this->assertSame([7, 9], $this->mapperCalls['findByProjects'][0][0]);
        $this->assertSame(0, $this->calls('findByCreatorOrEmail'));
        $this->assertSame([], $response->getParams()['tickets']);
    }

    /** AC-31.2: pure requesters keep the requester loader (unchanged path). */
    public function testRequesterKeepsRequesterScopeLoader(): void
    {
        $this->guest = false;
        $this->requester = true; // portal-scoped → loadGuestVisibleTickets → isRequester → requester loader
        $own = $this->ticket(5, 7, 'dual1');
        $this->candidates = [$own];
        $this->viewableIds = [5];

        $response = $this->buildController()->index();

        $this->assertSame(1, $this->calls('findByCreatorOrEmail'));
        $this->assertSame(0, $this->calls('findByProjects'));
        $this->assertSame([5], array_map(static fn (Ticket $t) => $t->getId(), $response->getParams()['tickets']));
    }
}
