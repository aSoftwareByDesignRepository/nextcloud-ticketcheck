<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Controller;

use OCA\Ticketcheck\Controller\ProjectGroupController;
use OCA\Ticketcheck\Service\ActivityEventService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectGroupService;
use OCA\Ticketcheck\Service\ProjectService;
use OCP\AppFramework\Http\DataResponse;
use OCP\L10N\IFactory;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Pins the TH-02 no-oracle contract: missing project, insufficient access,
 * and guests all collapse to the SAME 404 body. Also pins the stable
 * error-code vocabulary + fields map the field-errors pack renders.
 */
final class ProjectGroupControllerTest extends TestCase
{
	private ProjectGroupService $groups;
	private PermissionService $permissions;
	private ProjectService $projects;
	private IRequest $request;

	protected function setUp(): void
	{
		$this->groups = $this->createMock(ProjectGroupService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->request = $this->createMock(IRequest::class);
		$this->projects = $this->createMock(ProjectService::class);
		// Default fixture: the project exists; deny-leg tests override with
		// willReturn(null) to exercise the uniform-404 existence collapse.
		$this->projects->method('getProject')->willReturn(['id' => 7, 'name' => 'p']);
	}

	private function controller(): ProjectGroupController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $k) => $k);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('get')->willReturn($l10n);

		return new ProjectGroupController(
			'ticketcheck',
			$this->request,
			$this->groups,
			$this->projects,
			$this->permissions,
			$this->createMock(ActivityEventService::class),
			$l10nFactory,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testMissingProjectCollapsesToUniformNotFound(): void
	{
		// NN-05: a nonexistent project must be indistinguishable from a
		// denied one — both gates (read and manage) check existence even
		// when the caller is an app admin (canAccessProject short-circuits).
		$this->projects = $this->createMock(ProjectService::class);
		$this->projects->method('getProject')->willReturn(null);
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canAccessProject')->willReturn(true);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);

		$this->deniedBody($this->controller()->listGroups(99999));

		$this->setUp();
		$this->projects = $this->createMock(ProjectService::class);
		$this->projects->method('getProject')->willReturn(null);
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->groups->expects($this->never())->method('searchGroups');
		$this->deniedBody($this->controller()->searchGroups(99999));
	}

	private function deniedBody(DataResponse $r): array
	{
		$this->assertSame(404, $r->getStatus());
		$data = $r->getData();
		$this->assertFalse($data['success']);
		$this->assertSame('project_not_found', $data['error_code']);
		return $data;
	}

	public function testReadDeniedForGuestAndForNonMemberIdentically(): void
	{
		// Guest user → 404
		$this->permissions->method('isGuest')->willReturn(true);
		$this->permissions->method('canAccessProject')->willReturn(true);
		$guest = $this->deniedBody($this->controller()->listGroups(7));

		// Non-guest without access → identical body (no existence oracle)
		$this->setUp();
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canAccessProject')->willReturn(false);
		$noAccess = $this->deniedBody($this->controller()->listGroups(7));

		$this->assertSame($guest, $noAccess);
	}

	public function testManageDeniedCollapsesTo404(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(false);
		foreach (['searchGroups', 'linkGroup'] as $m) {
			$this->deniedBody($this->controller()->$m(7));
		}
		$this->deniedBody($this->controller()->updateGroupRole(7, 'g1'));
		$this->deniedBody($this->controller()->unlinkGroup(7, 'g1'));
	}

	public function testListGroupsReturnsRows(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canAccessProject')->willReturn(true);
		$this->groups->method('getProjectGroupLinks')->willReturn([
			['id' => 1, 'group_id' => 'g1', 'role' => 'Agent', 'missing' => false],
		]);
		$r = $this->controller()->listGroups(7);
		$this->assertSame(200, $r->getStatus());
		$this->assertCount(1, $r->getData()['groups']);
	}

	public function testLinkRejectsEmptyGroupId(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->request->method('getParam')->willReturnCallback(
			fn (string $k, $d = null) => $k === 'group_id' ? '  ' : $d
		);
		$r = $this->controller()->linkGroup(7);
		$this->assertSame(422, $r->getStatus());
		$data = $r->getData();
		$this->assertSame('invalid_group_id', $data['error_code']);
		$this->assertArrayHasKey('group_id', $data['fields']);
	}

	public function testLinkMapsServiceErrorsToCodes(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->request->method('getParam')->willReturnCallback(
			fn (string $k, $d = null) => ['group_id' => 'g1', 'role' => 'Agent'][$k] ?? $d
		);

		$cases = [
			['Invalid role. Must be: Admin, Agent, or Support User', 422, 'invalid_role'],
			['Group is reserved and cannot be linked', 422, 'group_reserved'],
			['Group link limit reached', 422, 'group_limit_reached'],
			['Group not found', 404, 'group_not_found'],
			['Project not found', 404, 'project_not_found'],
			['Access denied', 403, 'access_denied'],
			['Only project or app administrators can change group links', 403, 'access_denied'],
			['something odd', 400, 'an_error_occurred'],
		];
		foreach ($cases as [$msg, $status, $code]) {
			$this->setUp();
			$this->permissions->method('isGuest')->willReturn(false);
			$this->permissions->method('canManageProjectMembers')->willReturn(true);
			$this->request->method('getParam')->willReturnCallback(
				fn (string $k, $d = null) => ['group_id' => 'g1', 'role' => 'Agent'][$k] ?? $d
			);
			$this->groups->method('linkGroup')->willThrowException(new \Exception($msg));
			$r = $this->controller()->linkGroup(7);
			$this->assertSame($status, $r->getStatus(), $msg);
			$this->assertSame($code, $r->getData()['error_code'], $msg);
		}
	}

	public function testLinkSuccessShape(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->request->method('getParam')->willReturnCallback(
			fn (string $k, $d = null) => ['group_id' => 'g1', 'role' => 'Agent'][$k] ?? $d
		);
		$this->groups->method('linkGroup')->willReturn([
			'id' => 3, 'project_id' => 7, 'group_id' => 'g1', 'role' => 'Agent',
			'added_at' => '2026-11-29T00:00:00+00:00', 'added_by' => 'boss',
		]);
		$r = $this->controller()->linkGroup(7);
		$data = $r->getData();
		$this->assertTrue($data['success']);
		$this->assertSame('g1', $data['link']['group_id']);
	}

	public function testGroupIdPassedThroughUndecoded(): void
	{
		// The dispatcher decodes route params once — the controller must not
		// decode again or gids with literal '%' would be corrupted.
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->groups->expects($this->once())
			->method('unlinkGroup')
			->with(7, 'team%40x');
		$this->controller()->unlinkGroup(7, 'team%40x');
	}

	public function testEffectiveMembersReadGate(): void
	{
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canAccessProject')->willReturn(true);
		$this->groups->method('getEffectiveMembers')->willReturn([
			['id' => null, 'user_id' => 'u1', 'via' => 'groups'],
		]);
		$r = $this->controller()->getEffectiveMembers(7);
		$this->assertSame(200, $r->getStatus());
		$this->assertNull($r->getData()['members'][0]['id']);
	}
}
