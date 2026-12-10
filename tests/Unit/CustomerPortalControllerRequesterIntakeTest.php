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
 * Requester-intake acceptance on portal create (spec
 * requester-intake-2026-12-09 FM-05): outer/inner gates split by actor, the
 * former project null-out replaced with submittable-set membership, the
 * general-request path kept, and uniform denial for closed/inactive/
 * nonexistent projects.
 */
final class CustomerPortalControllerRequesterIntakeTest extends TestCase
{
	private CustomerPortalController $controller;
	/** @var PermissionService&MockObject */
	private $permissionService;
	/** @var TicketService&MockObject */
	private $ticketService;
	/** @var ProjectService&MockObject */
	private $projectService;
	/** @var list<array<string, mixed>> */
	private array $createdPayloads = [];
	private ?string $requestedProjectId = '12';

	protected function setUp(): void
	{
		parent::setUp();
		$this->createdPayloads = [];
		$this->requestedProjectId = '12';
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

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/ticketcheck/portal/tickets/123');

		$navigationContext = $this->createMock(NavigationContextService::class);
		$navigationContext->method('canGuestCreateTicket')->willReturn(true);

		$this->projectService->method('getProject')->willReturnCallback(
			static fn (int $id): ?array => ['id' => $id, 'name' => 'Project ' . $id, 'active' => 1]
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
			$this->createMock(GuestPortalPageService::class),
			new GuestPasswordPolicyService(),
			new PortalTicketListFilterService(),
			new AttachmentDeliveryService($this->createMock(IConfig::class), new SafeFilenameService()),
		);
	}

	public function testRequesterProjectInSubmittableSetIsAccepted(): void
	{
		$this->permissionService->method('getRequesterSubmittableProjectIds')->willReturn([12]);
		$this->controller = $this->buildController();

		$response = $this->controller->storeTicket();

		$this->assertSame(200, $response->getStatus(), json_encode($response->getData()));
		$this->assertCount(1, $this->createdPayloads);
		$this->assertSame(12, $this->createdPayloads[0]['project_id']);
		$this->assertSame('req1', $this->permissionService->getCurrentUserId());
		$this->assertTrue((bool)$this->createdPayloads[0]['created_by_guest']);
	}

	public function testRequesterProjectOutsideSubmittableSetIsRejected403(): void
	{
		$this->requestedProjectId = '99';
		$this->permissionService->method('getRequesterSubmittableProjectIds')->willReturn([12]);
		$this->controller = $this->buildController();

		$response = $this->controller->storeTicket();

		$this->assertSame(403, $response->getStatus());
		$this->assertSame('no_project_access', $response->getData()['error']);
		$this->assertSame([], $this->createdPayloads);
	}

	public function testClosedInactiveAndMissingProjectsProduceIdentical403(): void
	{
		$this->permissionService->method('getRequesterSubmittableProjectIds')->willReturn([]);
		$controller = $this->buildController();

		$bodies = [];
		foreach (['77', '78', '999'] as $pid) {
			$this->requestedProjectId = $pid;
			$response = $controller->storeTicket();
			$this->assertSame(403, $response->getStatus());
			$bodies[] = $response->getData();
		}
		$this->assertSame($bodies[0], $bodies[1]);
		$this->assertSame($bodies[0], $bodies[2]);
		$this->assertSame([], $this->createdPayloads);
	}

	public function testGeneralRequestWithoutProjectStaysUnprojected(): void
	{
		$this->requestedProjectId = null;
		$this->permissionService->method('getRequesterSubmittableProjectIds')->willReturn([12]);
		$this->controller = $this->buildController();

		$response = $this->controller->storeTicket();

		$this->assertSame(200, $response->getStatus());
		$this->assertCount(1, $this->createdPayloads);
		$this->assertNull($this->createdPayloads[0]['project_id']);
	}
}
