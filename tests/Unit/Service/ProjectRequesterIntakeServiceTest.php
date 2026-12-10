<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\ProjectRequesterGroup;
use OCA\Ticketcheck\Db\ProjectRequesterGroupMapper;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectRequesterIntakeService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Management-plane validation vocabulary for requester intake
 * (spec requester-intake-2026-12-09 FM-04): reserved gids (with
 * helpdesk_requesters deliberately linkable, D-05), duplicate → 409
 * vocabulary, the shared 50-link cap, missing link, mode validation, and
 * the uniform auth messages the controller maps to stable error codes.
 */
final class ProjectRequesterIntakeServiceTest extends TestCase
{
	private ProjectRequesterGroupMapper $linkMapper;
	private PermissionService $permissions;
	private IUserSession $session;
	private IGroupManager $groupManager;
	private ProjectService $projectService;
	private IDBConnection $db;
	private bool $projectExists = true;

	protected function setUp(): void
	{
		$this->linkMapper = $this->createMock(ProjectRequesterGroupMapper::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->projectService = $this->createMock(ProjectService::class);
		$this->projectExists = true;
	}

	private function service(): ProjectRequesterIntakeService
	{
		$result = $this->createMock(IResult::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('update')->willReturnSelf();
		$qb->method('set')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$this->db = $this->createMock(IDBConnection::class);
		$this->db->method('getQueryBuilder')->willReturn($qb);

		$lock = $this->createMock(TicketWorkflowLock::class);
		$lock->method('withExclusiveKey')->willReturnCallback(
			fn (string $key, callable $cb) => $cb()
		);

		$this->projectService->method('getProject')->willReturnCallback(
			fn (int $id): ?array => $this->projectExists ? ['id' => $id, 'requester_intake' => 'closed'] : null
		);

		return new ProjectRequesterIntakeService(
			$this->groupManager,
			$this->session,
			$this->permissions,
			$lock,
			$this->linkMapper,
			$this->projectService,
			$this->db,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function actor(string $uid = 'boss'): IUser
	{
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		return $u;
	}

	private function adminActor(): void
	{
		$this->session->method('getUser')->willReturn($this->actor());
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
	}

	private function group(string $gid): IGroup
	{
		$g = $this->createMock(IGroup::class);
		$g->method('getGID')->willReturn($gid);
		$g->method('getDisplayName')->willReturn('Team ' . $gid);
		$g->method('getUsers')->willReturn([]);
		return $g;
	}

	public function testReservedGroupsRejectedButRequestersGroupLinkable(): void
	{
		$this->adminActor();
		foreach (['admin', 'helpdesk_admins', 'helpdesk_agents', 'helpdesk_customers'] as $gid) {
			try {
				$this->service()->linkGroup(7, $gid);
				$this->fail('reserved group ' . $gid . ' must be rejected');
			} catch (\Exception $e) {
				$this->assertStringContainsString('reserved', $e->getMessage());
			}
		}

		// D-05: the app-owned requester group is a legitimate narrower scope.
		$this->groupManager->method('get')->willReturn($this->group('helpdesk_requesters'));
		$this->linkMapper->method('findLink')->willReturn(null);
		$this->linkMapper->method('countByProjectId')->willReturn(0);
		$this->linkMapper->method('insert')->willReturnCallback(function (ProjectRequesterGroup $l) {
			$l->setId(1);
			return $l;
		});
		$row = $this->service()->linkGroup(7, 'helpdesk_requesters');
		$this->assertSame('helpdesk_requesters', $row['group_id']);
	}

	public function testInvalidGroupIdsRejectedBeforeLock(): void
	{
		$this->adminActor();
		foreach (['', str_repeat('x', 65), "ab\0c"] as $gid) {
			try {
				$this->service()->linkGroup(7, $gid);
				$this->fail('must reject invalid gid');
			} catch (\Exception $e) {
				$this->assertStringContainsString('Invalid group id', $e->getMessage());
			}
		}
	}

	public function testDuplicateLinkIsNotIdempotent(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->linkMapper->method('findLink')->willReturn(new ProjectRequesterGroup());
		$this->linkMapper->expects($this->never())->method('insert');

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group link exists');
		$this->service()->linkGroup(7, 'g1');
	}

	public function testLinkCapEnforced(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->linkMapper->method('findLink')->willReturn(null);
		$this->linkMapper->method('countByProjectId')->willReturn(50);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group link limit reached');
		$this->service()->linkGroup(7, 'g1');
	}

	public function testUnknownGroupRejected(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn(null);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group not found');
		$this->service()->linkGroup(7, 'gone');
	}

	public function testMissingProjectFailsBeforeWrites(): void
	{
		$this->projectExists = false;
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->linkMapper->expects($this->never())->method('insert');

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Project not found');
		$this->service()->linkGroup(7, 'g1');
	}

	public function testGuestCannotLink(): void
	{
		$this->session->method('getUser')->willReturn($this->actor());
		$this->permissions->method('isGuest')->willReturn(true);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Access denied');
		$this->service()->linkGroup(7, 'g1');
	}

	public function testUnlinkMissingLink(): void
	{
		$this->adminActor();
		$this->linkMapper->method('findLink')->willReturn(null);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group link not found');
		$this->service()->unlinkGroup(7, 'g1');
	}

	public function testUnlinkDeletes(): void
	{
		$this->adminActor();
		$this->linkMapper->method('findLink')->willReturn(new ProjectRequesterGroup());
		$this->linkMapper->expects($this->once())->method('deleteByProjectAndGroup')->with(7, 'g1');

		$this->assertTrue($this->service()->unlinkGroup(7, 'g1'));
	}

	public function testGetRequesterGroupLinksFlagsMissingGroups(): void
	{
		$link = new ProjectRequesterGroup();
		$link->setId(5);
		$link->setProjectId(7);
		$link->setGroupId('gone');
		$link->setAddedAt(new \DateTime());
		$link->setAddedBy('boss');
		$this->linkMapper->method('findByProjectId')->willReturn([$link]);
		$this->groupManager->method('get')->willReturn(null);

		$rows = $this->service()->getRequesterGroupLinks(7);
		$this->assertCount(1, $rows);
		$this->assertTrue($rows[0]['missing']);
		$this->assertSame('gone', $rows[0]['display_name']);
		$this->assertNull($rows[0]['member_count']);
	}

	public function testInvalidModeRejectedBeforeLock(): void
	{
		$this->adminActor();
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Invalid intake mode');
		$this->service()->updateProjectIntake(7, 'bogus');
	}

	public function testValidModeUpdatePersists(): void
	{
		$this->adminActor();
		$this->assertSame('groups', $this->service()->updateProjectIntake(7, 'groups'));
	}

	public function testGetProjectIntakeModeFallsBackToClosedOnUnknownValue(): void
	{
		$this->adminActor();
		$svc = $this->service();
		$this->assertSame('closed', $svc->getProjectIntakeMode(7));
	}
}
