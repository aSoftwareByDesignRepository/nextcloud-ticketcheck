<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Controller;

use OCA\Ticketcheck\Controller\ProjectRequesterIntakeController;
use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectRequesterIntakeService;
use OCA\Ticketcheck\Service\ProjectService;
use OCP\IRequest;
use OCP\IL10N;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Intake API surface (spec requester-intake-2026-12-09 FM-04): the uniform
 * project_not_found 404 (same byte shape as ProjectGroupController) and the
 * stable error vocabulary the admin UI's field-errors pack consumes.
 */
final class ProjectRequesterIntakeControllerTest extends TestCase
{
	private ProjectRequesterIntakeService $service;
	private PermissionService $permissions;
	private ProjectService $projects;
	private IRequest $request;
	private ActivityEventService $activity;

	protected function setUp(): void
	{
		$this->service = $this->createMock(ProjectRequesterIntakeService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->projects = $this->createMock(ProjectService::class);
		$this->request = $this->createMock(IRequest::class);
		$this->activity = $this->createMock(ActivityEventService::class);
	}

	private function controller(): ProjectRequesterIntakeController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $key, array $params = []): string => $key
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);

		$this->projects->method('getProject')->willReturn(['id' => 7, 'name' => 'IT']);

		return new ProjectRequesterIntakeController(
			'ticketcheck',
			$this->request,
			$this->service,
			$this->projects,
			$this->permissions,
			$this->activity,
			$factory,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function assertUniform404($response): void
	{
		$this->assertSame(404, $response->getStatus());
		$this->assertSame([
			'success' => false,
			'error_code' => 'project_not_found',
			'error' => 'project_not_found',
		], $response->getData());
	}

	public function testGuestGetsUniformNotFound(): void
	{
		$this->permissions->method('isGuest')->willReturn(true);
		$this->assertUniform404($this->controller()->getIntake(7));
	}

	public function testNonManagerGetsUniformNotFound(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(false);
		$this->assertUniform404($this->controller()->updateIntake(7));
	}

	public function testMissingProjectGetsUniformNotFound(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->projects = $this->createMock(ProjectService::class);
		$this->projects->method('getProject')->willReturn(null);
		$this->assertUniform404($this->controller()->getIntake(7));
	}

	public function testInvalidModeMapsToFieldError(): void
	{
		$this->allowManage();
		$this->service->method('updateProjectIntake')->willThrowException(
			new \Exception('Invalid intake mode')
		);

		$response = $this->controller()->updateIntake(7);
		$this->assertSame(422, $response->getStatus());
		$this->assertSame('invalid_intake_mode', $response->getData()['error_code']);
		$this->assertArrayHasKey('requester_intake', $response->getData()['fields']);
	}

	public function testDuplicateLinkMapsTo409(): void
	{
		$this->allowManage();
		$this->request->method('getParam')->willReturn('teachers');
		$this->service->method('linkGroup')->willThrowException(
			new \Exception('Group link exists')
		);

		$response = $this->controller()->linkRequesterGroup(7);
		$this->assertSame(409, $response->getStatus());
		$this->assertSame('group_link_exists', $response->getData()['error_code']);
	}

	public function testMissingLinkMapsTo404(): void
	{
		$this->allowManage();
		$this->service->method('unlinkGroup')->willThrowException(
			new \Exception('Group link not found')
		);

		$response = $this->controller()->unlinkRequesterGroup(7, 'gone');
		$this->assertSame(404, $response->getStatus());
		$this->assertSame('group_link_not_found', $response->getData()['error_code']);
	}

	public function testValidModeReturnsMode(): void
	{
		$this->allowManage();
		$this->request->method('getParam')->willReturn('groups');
		$this->service->method('updateProjectIntake')->willReturn('groups');

		$response = $this->controller()->updateIntake(7);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('groups', $response->getData()['mode']);
	}

	public function testModeUpdateEmitsActivityEvent(): void
	{
		$this->allowManage();
		$this->service->method('updateProjectIntake')->willReturn('all');
		$this->activity->expects($this->once())->method('logProjectGroupEvent')->with(
			'boss',
			7,
			'IT',
			'requester_intake_mode_changed',
			['mode' => 'all'],
		);

		$response = $this->controller()->updateIntake(7);
		$this->assertSame(200, $response->getStatus());
	}

	public function testLinkEmitsActivityEvent(): void
	{
		$this->allowManage();
		$this->request->method('getParam')->willReturn('teachers');
		$this->service->method('linkGroup')->willReturn([
			'id' => 1,
			'project_id' => 7,
			'group_id' => 'teachers',
			'display_name' => 'Team teachers',
			'member_count' => 3,
			'missing' => false,
			'added_at' => null,
			'added_by' => 'boss',
		]);
		$this->activity->expects($this->once())->method('logProjectGroupEvent')->with(
			'boss',
			7,
			'IT',
			'requester_intake_group_linked',
			['group_id' => 'teachers'],
		);

		$response = $this->controller()->linkRequesterGroup(7);
		$this->assertSame(200, $response->getStatus());
	}

	public function testUnlinkEmitsActivityEvent(): void
	{
		$this->allowManage();
		$this->service->method('unlinkGroup')->willReturn(true);
		$this->activity->expects($this->once())->method('logProjectGroupEvent')->with(
			'boss',
			7,
			'IT',
			'requester_intake_group_unlinked',
			['group_id' => 'teachers'],
		);

		$response = $this->controller()->unlinkRequesterGroup(7, 'teachers');
		$this->assertSame(200, $response->getStatus());
	}

	public function testActivityFailureDoesNotBreakMutation(): void
	{
		$this->allowManage();
		$this->service->method('unlinkGroup')->willReturn(true);
		$this->activity->method('logProjectGroupEvent')->willThrowException(
			new \RuntimeException('activity backend down')
		);

		$response = $this->controller()->unlinkRequesterGroup(7, 'teachers');
		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->getData()['success']);
	}

	public function testListReturnsDecoratedRowsIncludingMissingGroup(): void
	{
		$this->allowManage();
		$this->service->method('getRequesterGroupLinks')->willReturn([[
			'id' => 1,
			'project_id' => 7,
			'group_id' => 'gone',
			'display_name' => 'gone',
			'member_count' => null,
			'missing' => true,
			'added_at' => null,
			'added_by' => 'boss',
		]]);

		$response = $this->controller()->listRequesterGroups(7);
		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->getData()['groups'][0]['missing']);
	}

	private function allowManage(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canAccessProject')->willReturn(true);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->permissions->method('getCurrentUserId')->willReturn('boss');
	}
}
