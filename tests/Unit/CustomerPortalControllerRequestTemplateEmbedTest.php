<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\CustomerPortalController;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\KBArticleMapper;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\GuestLayoutParamsProvider;
use OCA\Ticketcheck\Service\GuestPortalPageService;
use OCA\Ticketcheck\Service\HtmlSanitizerService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\PortalTicketListFilterService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\RequestTemplateService;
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
 * NN-02 portal embed scoping (spec request-templates-2026-12-12 FM-06):
 * `createTicket()` must hand the template service ONLY the project ids
 * already in the picker (submittable ∪ guest-granted, active), never a
 * broader set — and must degrade to an empty payload when the service
 * is absent or fails. The delivery filter itself (active-only, ordered)
 * is proven for real SQL by RequestTemplateMapperIntegrationTest.
 */
final class CustomerPortalControllerRequestTemplateEmbedTest extends TestCase
{
	/** @var PermissionService&MockObject */
	private $permissionService;
	/** @var ProjectService&MockObject */
	private $projectService;
	/** @var RequestTemplateService&MockObject */
	private $requestTemplates;
	/** @var GuestPortalPageService&MockObject */
	private $portalPageService;
	/** @var int[] */
	private array $serviceReceivedIds = [];
	/** @var list<int> */
	private array $submittableIds = [7];

	protected function setUp(): void
	{
		parent::setUp();
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->projectService = $this->createMock(ProjectService::class);
		$this->requestTemplates = $this->createMock(RequestTemplateService::class);
		$this->portalPageService = $this->createMock(GuestPortalPageService::class);
		$this->serviceReceivedIds = [];
		$this->submittableIds = [7];

		$this->permissionService->method('getCurrentUserId')->willReturn('req1');
		$this->permissionService->method('isGuest')->willReturn(false);
		$this->permissionService->method('isRequesterGroupMember')->willReturn(true);
		$this->permissionService->method('checkRateLimit')->willReturn(true);
		$this->permissionService->method('getAccessibleProjectIds')->willReturn([7]);
		$this->permissionService->method('getRequesterSubmittableProjectIds')
			->willReturnCallback(fn (): array => $this->submittableIds);

		$this->projectService->method('getProject')->willReturnCallback(
			static fn (int $id): ?array => ['id' => $id, 'name' => 'Project ' . $id, 'active' => 1]
		);

		$this->requestTemplates->method('listForSubmittableProjects')
			->willReturnCallback(function (array $ids) {
				$this->serviceReceivedIds = array_map('intval', $ids);
				$out = [];
				foreach ($ids as $id) {
					$out[(int)$id] = [[
						'id' => 15,
						'name' => 'Equipment',
						'hint' => null,
						'subject' => 'New equipment request',
						'body' => null,
						'category_key' => 'general',
						'priority' => 'high',
					]];
				}
				return $out;
			});

		$this->portalPageService->method('render')
			->willReturnCallback(static fn (string $tpl, string $page, array $params = []): TemplateResponse =>
				new TemplateResponse('ticketcheck', $tpl, $params));
	}

	private function buildController(?RequestTemplateService $templates): CustomerPortalController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $key): string => $key);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l10n);

		$ticketService = $this->createMock(TicketService::class);
		$ticketService->method('countRecentPortalActionsByUser')->willReturn(0);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/ticketcheck/tickets/new');

		return new CustomerPortalController(
			'ticketcheck',
			$this->createMock(IRequest::class),
			$ticketService,
			$this->permissionService,
			$this->projectService,
			$this->createMock(TicketMapper::class),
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
			$this->createMock(NavigationContextService::class),
			$this->portalPageService,
			new \OCA\Ticketcheck\Service\GuestPasswordPolicyService(),
			new PortalTicketListFilterService(),
			new AttachmentDeliveryService($this->createMock(IConfig::class), new SafeFilenameService()),
			null, // ticketCategories → builtin fallback params
			null, // portalSessions
			null, // guestIdentities
			null, // notificationDispatcher
			null, // filesAttachments
			null, // guestIdentityService
			$templates,
		);
	}

	public function testEmbedRequestsOnlyPickerProjectIds(): void
	{
		// Actor is submittable to project 7 only; project 9 (which may have
		// templates) must never reach the delivery service.
		$controller = $this->buildController($this->requestTemplates);
		$response = $controller->createTicket();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame([7], $this->serviceReceivedIds);
		$params = $response->getParams();
		$this->assertSame([7], array_keys($params['requestTemplatesByProject']));
		$this->assertSame('Equipment', $params['requestTemplatesByProject'][7][0]['name']);
	}

	public function testEmbedIsEmptyWhenActorHasNoSubmittableProjects(): void
	{
		$this->submittableIds = [];
		$controller = $this->buildController($this->requestTemplates);
		$response = $controller->createTicket();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame([], $this->serviceReceivedIds, 'service must not be called for mode-none');
		$this->assertSame([], $response->getParams()['requestTemplatesByProject']);
	}

	public function testEmbedDegradesToEmptyWhenServiceFails(): void
	{
		$this->requestTemplates->method('listForSubmittableProjects')
			->willThrowException(new \RuntimeException('db gone'));
		$controller = $this->buildController($this->requestTemplates);
		$response = $controller->createTicket();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame([], $response->getParams()['requestTemplatesByProject']);
	}

	public function testEmbedDegradesToEmptyWhenServiceAbsent(): void
	{
		$controller = $this->buildController(null);
		$response = $controller->createTicket();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame([], $response->getParams()['requestTemplatesByProject']);
	}
}
