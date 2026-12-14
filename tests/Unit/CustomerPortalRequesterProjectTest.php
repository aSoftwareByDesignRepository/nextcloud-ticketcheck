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
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-22 (#22): requester-scope portal creates may be required to carry a
 * project (admin toggle, PermissionService::requesterProjectRequired()).
 * Toggle on + no project → 400 project_required_for_ticket; toggle off →
 * general request as before (D-R09). Non-submittable and nonexistent
 * projects collapse to the same 403 (no oracle). Toggle on with zero
 * submittable projects disables the create form (canCreateTicket=false).
 *
 * Harness follows CustomerPortalControllerRequesterIntakeTest (construction
 * + storeTicket invocation) and RequestTemplateEmbedTest (createTicket
 * params via a GuestPortalPageService stub returning TemplateResponse).
 */
final class CustomerPortalRequesterProjectTest extends TestCase
{
    /** @var PermissionService&MockObject */
    private $permissionService;
    /** @var TicketService&MockObject */
    private $ticketService;
    /** @var ProjectService&MockObject */
    private $projectService;
    /** @var list<array<string, mixed>> */
    private array $createdPayloads = [];
    private ?string $requestedProjectId = '12';
    private bool $requesterProjectRequiredFlag = false;
    /** @var list<int> */
    private array $submittableIds = [12];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createdPayloads = [];
        $this->requestedProjectId = '12';
        $this->requesterProjectRequiredFlag = false;
        $this->submittableIds = [12];
        $this->ticketService = $this->createMock(TicketService::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->projectService = $this->createMock(ProjectService::class);
    }

    private function buildController(): CustomerPortalController
    {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(function (string $name, $default = null) {
            return match ($name) {
                'title' => 'Requester ticket title',
                'description' => 'Requester ticket description',
                'priority' => 'normal',
                'category' => 'general',
                'project_id' => $this->requestedProjectId,
                default => $default,
            };
        });

        $ticketMapper = $this->createMock(TicketMapper::class);
        $ticketMapper->method('countRecentByUser')->willReturn(0);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key): string => $key);
        $l10nFactory = $this->createMock(IFactory::class);
        $l10nFactory->method('get')->willReturn($l10n);

        $this->permissionService->method('getCurrentUserId')->willReturn('req1');
        $this->permissionService->method('isGuest')->willReturn(false);
        $this->permissionService->method('isRequester')->willReturn(true);
        $this->permissionService->method('isRequesterGroupMember')->willReturn(true);
        $this->permissionService->method('checkRateLimit')->willReturn(true);
        $this->permissionService->method('getCurrentUserDisplayName')->willReturn('Req One');
        $this->permissionService->method('getCurrentUserEmail')->willReturn('req1@x.io');
        $this->permissionService->method('getAccessibleProjectIds')->willReturn([]);
        $this->permissionService->method('requesterProjectRequired')
            ->willReturnCallback(fn (): bool => $this->requesterProjectRequiredFlag);
        $this->permissionService->method('getRequesterSubmittableProjectIds')
            ->willReturnCallback(fn (): array => $this->submittableIds);

        $ticket = new Ticket();
        $ticket->setId(123);
        $this->ticketService->method('createTicket')->willReturnCallback(
            function (array $data) use ($ticket) {
                $this->createdPayloads[] = $data;
                return $ticket;
            }
        );
        $this->ticketService->method('withGuestActivityGate')->willReturnCallback(
            static fn (string $userId, callable $callback) => $callback()
        );
        $this->ticketService->method('countRecentPortalActionsByUser')->willReturn(0);

        $urlGenerator = $this->createMock(IURLGenerator::class);
        $urlGenerator->method('linkToRoute')->willReturn('/apps/ticketcheck/portal/tickets/123');

        $navigationContext = $this->createMock(NavigationContextService::class);
        $navigationContext->method('canGuestCreateTicket')->willReturn(true);

        // 999 stands in for a nonexistent project; anything else "exists".
        $this->projectService->method('getProject')->willReturnCallback(
            static fn (int $id): ?array => $id === 999
                ? null
                : ['id' => $id, 'name' => 'Project ' . $id, 'active' => 1]
        );

        $portalPageService = $this->createMock(GuestPortalPageService::class);
        $portalPageService->method('render')->willReturnCallback(
            static fn (string $tpl, string $page, array $params = []): TemplateResponse =>
                new TemplateResponse('ticketcheck', $tpl, $params)
        );

        return new CustomerPortalController(
            'ticketcheck',
            $request,
            $this->ticketService,
            $this->permissionService,
            $this->projectService,
            $ticketMapper,
            $this->createMock(KBArticleMapper::class),
            $this->createMock(AttachmentMapper::class),
            $urlGenerator,
            $this->createMock(IUserSession::class),
            $this->createMock(IGroupManager::class),
            $this->createMock(IUserManager::class),
            $this->createMock(\OCA\Theming\Service\ThemesService::class),
            $this->createMock(\OCP\ISession::class),
            $this->createMock(EmailPreferencesService::class),
            $this->createMock(SafeFilenameService::class),
            $this->createMock(IConfig::class),
            $l10nFactory,
            $this->createMock(HtmlSanitizerService::class),
            $this->createMock(IMailer::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(GuestLayoutParamsProvider::class),
            $this->createMock(SurveyService::class),
            $this->createMock(TicketLinkService::class),
            $this->createMock(AttachmentUploadService::class),
            $navigationContext,
            $portalPageService,
            new GuestPasswordPolicyService(),
            new PortalTicketListFilterService(),
            new AttachmentDeliveryService($this->createMock(IConfig::class), new SafeFilenameService()),
        );
    }

    public function testNonSubmittableAndNonexistentProjectCollapseToSame403(): void
    {
        $this->requesterProjectRequiredFlag = true;
        $this->submittableIds = [12];
        $controller = $this->buildController();

        $bodies = [];
        foreach (['99', '999'] as $pid) {
            // 99 exists but is not submittable; 999 does not exist at all.
            $this->requestedProjectId = $pid;
            $response = $controller->storeTicket();
            $this->assertSame(403, $response->getStatus(), 'project ' . $pid);
            $this->assertSame('no_project_access', $response->getData()['error'] ?? null);
            $bodies[] = $response->getData();
        }

        $this->assertSame($bodies[0], $bodies[1], 'non-submittable and nonexistent must be indistinguishable');
        $this->assertSame([], $this->createdPayloads);
    }

    public function testToggleOnWithoutProjectReturns400ProjectRequired(): void
    {
        // AC-22.2
        $this->requesterProjectRequiredFlag = true;
        $this->requestedProjectId = null;
        $this->submittableIds = [12];
        $controller = $this->buildController();

        $response = $controller->storeTicket();

        $this->assertSame(400, $response->getStatus());
        $this->assertSame('project_required_for_ticket', $response->getData()['error'] ?? null);
        $this->assertSame([], $this->createdPayloads);
    }

    public function testToggleOffWithoutProjectProceedsAsGeneralRequest(): void
    {
        // AC-22.1 (toggle-off half): unchanged D-R09 general request.
        $this->requesterProjectRequiredFlag = false;
        $this->requestedProjectId = null;
        $this->submittableIds = [12];
        $controller = $this->buildController();

        $response = $controller->storeTicket();

        $this->assertNotSame(400, $response->getStatus());
        $this->assertNotSame('project_required_for_ticket', $response->getData()['error'] ?? null);
        $this->assertSame(200, $response->getStatus(), (string)json_encode($response->getData()));
        $this->assertCount(1, $this->createdPayloads);
        $this->assertNull($this->createdPayloads[0]['project_id']);
    }

    public function testToggleOnWithZeroSubmittableProjectsDisablesCreateTicket(): void
    {
        // AC-22.4 (controller half): no submittable projects + toggle on →
        // the form must not offer a creation path.
        $this->requesterProjectRequiredFlag = true;
        $this->submittableIds = [];
        $controller = $this->buildController();

        $response = $controller->createTicket();

        $this->assertInstanceOf(TemplateResponse::class, $response);
        $params = $response->getParams();
        $this->assertSame(true, $params['requesterRequireProject'] ?? null);
        $this->assertSame(false, $params['canCreateTicket'] ?? null);
        $this->assertSame([], $params['projects'] ?? null);
    }
}
