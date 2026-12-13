<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Controller;

use OCA\Ticketcheck\Controller\CustomerPortalController;
use OCA\Ticketcheck\Controller\RequesterCompanionController;
use OCA\Ticketcheck\Exception\RoleDeniedException;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\IdempotencyService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\RequestTemplateService;
use OCA\Ticketcheck\Service\RequesterTicketService;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Companion template read (spec request-templates-2026-12-12 FM-08):
 * active-only ordered rows for submittable projects; no submit access
 * is byte-identical NOT_FOUND to a nonexistent project (no oracle);
 * the response shape matches the web embed (shared service read path).
 */
final class RequesterCompanionTemplatesTest extends TestCase
{
	private RequesterTicketService $tickets;
	private RequestTemplateService $templates;
	private PermissionService $permissions;
	private ProjectService $projects;
	private bool $projectExists = true;
	private bool $projectActive = true;
	private bool $projectActiveMissing = false;
	/** @var list<int> */
	private array $submittable = [7];

	protected function setUp(): void
	{
		$this->tickets = $this->createMock(RequesterTicketService::class);
		$this->tickets->method('requireUid')->willReturn('req1');

		$this->templates = $this->createMock(RequestTemplateService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->projects = $this->createMock(ProjectService::class);
		$this->projectExists = true;
		$this->projectActive = true;
		$this->projectActiveMissing = false;
		$this->submittable = [7];

		$this->permissions->method('getRequesterSubmittableProjectIds')
			->willReturnCallback(fn (string $uid): array => $this->submittable);
		$this->permissions->method('requesterIntakeAccessForUid')->willReturn(false);
		$this->projects->method('getProject')->willReturnCallback(
			function (int $id): ?array {
				if (!$this->projectExists) {
					return null;
				}
				$project = ['id' => $id];
				if (!$this->projectActiveMissing) {
					$project['active'] = $this->projectActive ? 1 : 0;
				}
				return $project;
			}
		);
	}

	private function controller(): RequesterCompanionController
	{
		return new RequesterCompanionController(
			'ticketcheck',
			$this->createMock(IRequest::class),
			$this->tickets,
			$this->createMock(CustomerPortalController::class),
			$this->createMock(IdempotencyService::class),
			$this->createMock(AttachmentDeliveryService::class),
			$this->createMock(LoggerInterface::class),
			$this->templates,
			$this->permissions,
			$this->projects,
		);
	}

	private function templateRow(int $id, string $name): array
	{
		return [
			'id' => $id,
			'name' => $name,
			'hint' => null,
			'subject' => 'Subject ' . $name,
			'body' => 'Body ' . $name,
			'category_key' => 'general',
			'priority' => 'normal',
		];
	}

	public function testReturnsActiveOrderedTemplatesForSubmittableProject(): void
	{
		$rows = [$this->templateRow(2, 'Second'), $this->templateRow(1, 'First')];
		$this->templates->method('listForSubmittableProjects')
			->with([7])
			->willReturn([7 => $rows]);

		$response = $this->controller()->templates(7);
		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame($rows, $data['templates']);
	}

	public function testNoSubmitAccessIsUniformNotFound(): void
	{
		$this->submittable = [];
		$response = $this->controller()->templates(7);
		$this->assertSame(404, $response->getStatus());
		$this->assertSame('NOT_FOUND', $response->getData()['error']);
	}

	public function testMissingProjectShapeIdenticalToNoAccess(): void
	{
		$this->projectExists = false;
		$missing = $this->controller()->templates(40404);

		$this->projectExists = true;
		$this->submittable = [];
		$noAccess = $this->controller()->templates(7);

		$this->assertSame($missing->getStatus(), $noAccess->getStatus());
		$this->assertSame(json_encode($missing->getData()), json_encode($noAccess->getData()));
	}

	public function testInactiveProjectIsNotFound(): void
	{
		$this->projectActive = false;
		$response = $this->controller()->templates(7);
		$this->assertSame(404, $response->getStatus());
	}

	public function testMissingActiveFlagFailsClosed(): void
	{
		// Audit S-3: an absent `active` must not read as active.
		$this->projectActiveMissing = true;
		$this->templates->expects($this->never())->method('listForSubmittableProjects');
		$response = $this->controller()->templates(7);
		$this->assertSame(404, $response->getStatus());
		$this->assertSame('NOT_FOUND', $response->getData()['error']);
	}

	public function testIntakeAccessFallbackGrantsRead(): void
	{
		$this->submittable = [];
		$this->permissions = $this->createMock(PermissionService::class);
		$this->permissions->method('getRequesterSubmittableProjectIds')->willReturn([]);
		$this->permissions->method('requesterIntakeAccessForUid')->willReturn(true);
		$this->templates->method('listForSubmittableProjects')->willReturn([7 => [$this->templateRow(1, 'A')]]);

		$response = $this->controller()->templates(7);
		$this->assertSame(200, $response->getStatus());
	}

	public function testRoleDeniedActorNeverReceivesTemplateData(): void
	{
		$tickets = $this->createMock(RequesterTicketService::class);
		$tickets->method('requireUid')->willThrowException(new RoleDeniedException('denied'));
		$controller = new RequesterCompanionController(
			'ticketcheck',
			$this->createMock(IRequest::class),
			$tickets,
			$this->createMock(CustomerPortalController::class),
			$this->createMock(IdempotencyService::class),
			$this->createMock(AttachmentDeliveryService::class),
			$this->createMock(LoggerInterface::class),
			$this->templates,
			$this->permissions,
			$this->projects,
		);

		$response = $controller->templates(7);
		$this->assertSame(403, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('ROLE_DENIED', $data['error']['code'] ?? null);
		$this->assertArrayNotHasKey('templates', $data);
	}

	public function testMissingProjectServiceFailsClosed(): void
	{
		$controller = new RequesterCompanionController(
			'ticketcheck',
			$this->createMock(IRequest::class),
			$this->tickets,
			$this->createMock(CustomerPortalController::class),
			$this->createMock(IdempotencyService::class),
			$this->createMock(AttachmentDeliveryService::class),
			$this->createMock(LoggerInterface::class),
			$this->templates,
			$this->permissions,
			null,
		);

		$response = $controller->templates(7);
		$this->assertSame(404, $response->getStatus());
		$this->assertSame('NOT_FOUND', $response->getData()['error']);
	}
}
