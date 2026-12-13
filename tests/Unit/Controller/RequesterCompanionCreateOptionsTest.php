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
use OCA\Ticketcheck\Service\TicketCategoryService;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RequesterCompanionCreateOptionsTest extends TestCase
{
	private RequesterTicketService $tickets;
	private PermissionService $permissions;
	private ProjectService $projects;
	private TicketCategoryService $categories;

	protected function setUp(): void
	{
		$this->tickets = $this->createMock(RequesterTicketService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->projects = $this->createMock(ProjectService::class);
		$this->categories = $this->createMock(TicketCategoryService::class);
	}

	private function controller(): RequesterCompanionController
	{
		return new RequesterCompanionController(
			'ticketcheck', $this->createMock(IRequest::class), $this->tickets,
			$this->createMock(CustomerPortalController::class), $this->createMock(IdempotencyService::class),
			$this->createMock(AttachmentDeliveryService::class), $this->createMock(LoggerInterface::class),
			$this->createMock(RequestTemplateService::class), $this->permissions, $this->projects, $this->categories,
		);
	}

	public function testReturnsOnlyActiveSubmittableProjectsAndEditableVocabulary(): void
	{
		$this->tickets->method('requireUid')->willReturn('req1');
		$this->permissions->method('getRequesterSubmittableProjectIds')->with('req1')->willReturn([3, 1, 2, 4]);
		$this->projects->method('getProject')->willReturnCallback(static fn (int $id): ?array => match ($id) {
			1 => ['id' => 1, 'name' => 'Zulu', 'active' => 1],
			2 => ['id' => 2, 'name' => 'Alpha', 'active' => 1],
			3 => ['id' => 3, 'name' => 'Inactive', 'active' => 0],
			default => null,
		});
		$this->categories->method('options')->willReturn([
			['key' => 'general', 'label' => 'General'],
			['key' => 'bug', 'label' => 'Bug'],
		]);
		$this->categories->method('defaultKey')->willReturn('general');

		$response = $this->controller()->createOptions();
		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame([
			['id' => 2, 'name' => 'Alpha'],
			['id' => 1, 'name' => 'Zulu'],
		], $data['projects']);
		$this->assertContains('normal', $data['priorities']);
		$this->assertSame('bug', $data['categories'][1]['key']);
		$this->assertSame('general', $data['defaultCategory']);
	}

	public function testNoSubmittableProjectsStillAllowsGeneralCreateVocabulary(): void
	{
		$this->tickets->method('requireUid')->willReturn('req1');
		$this->permissions->method('getRequesterSubmittableProjectIds')->willReturn([]);
		$this->categories->method('options')->willReturn([['key' => 'general', 'label' => 'General']]);
		$this->categories->method('defaultKey')->willReturn('general');
		$data = $this->controller()->createOptions()->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame([], $data['projects']);
		$this->assertNotEmpty($data['priorities']);
		$this->assertNotEmpty($data['categories']);
	}

	public function testRoleDenialFailsClosed(): void
	{
		$this->tickets->method('requireUid')->willThrowException(new RoleDeniedException('denied'));
		$response = $this->controller()->createOptions();
		$this->assertSame(403, $response->getStatus());
		$this->assertSame('ROLE_DENIED', $response->getData()['error']['code']);
	}
}
