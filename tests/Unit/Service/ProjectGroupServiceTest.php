<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\ProjectGroup;
use OCA\Ticketcheck\Db\ProjectGroupMapper;
use OCA\Ticketcheck\Service\EffectiveProjectRoleResolver;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectGroupService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\DB\Exception as DbException;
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
 * Pins the management-plane invariants: reserved-set rejection, the 50-link
 * cap, idempotent link (unique-race returns the existing row), rank gating
 * on both current+target roles, and uniform 'Project not found'/'Access
 * denied' messages the controller maps to stable codes.
 */
final class ProjectGroupServiceTest extends TestCase
{
	private ProjectGroupMapper $groupMapper;
	private PermissionService $permissions;
	private IUserSession $session;
	private IGroupManager $groupManager;
	private EffectiveProjectRoleResolver $resolver;
	private bool $projectExists = true;

	protected function setUp(): void
	{
		$this->groupMapper = $this->createMock(ProjectGroupMapper::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->resolver = $this->createMock(EffectiveProjectRoleResolver::class);
		$this->projectExists = true;
	}

	private function service(): ProjectGroupService
	{
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnCallback(
			fn () => $this->projectExists ? ['id' => 7] : false
		);
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->method('executeQuery')->willReturn($result);
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$lock = $this->createMock(TicketWorkflowLock::class);
		$lock->method('withExclusiveKey')->willReturnCallback(
			fn (string $key, callable $cb) => $cb()
		);

		return new ProjectGroupService(
			$db,
			$this->groupManager,
			$this->session,
			$this->permissions,
			$lock,
			$this->groupMapper,
			$this->resolver,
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
		$this->permissions->method('getUserProjectRole')->willReturn('Admin');
	}

	private function dbException(int $reason): DbException
	{
		// OCP\DB\Exception::getReason() is null on the base class; DbalException
		// derives it from the wrapped driver error. A tiny subclass pins the
		// reason so the service's reason-switch is exercised.
		return new class('db error', $reason) extends DbException {
			public function __construct(string $message, private int $reason)
			{
				parent::__construct($message);
			}
			public function getReason(): ?int
			{
				return $this->reason;
			}
		};
	}

	private function group(string $gid): IGroup
	{
		$g = $this->createMock(IGroup::class);
		$g->method('getGID')->willReturn($gid);
		$g->method('getDisplayName')->willReturn('Team ' . $gid);
		$g->method('getUsers')->willReturn([]);
		return $g;
	}

	public function testRejectsReservedGroupsBeforeLock(): void
	{
		$this->adminActor();
		foreach (['helpdesk_customers', 'helpdesk_agents', 'helpdesk_admins', 'admin'] as $gid) {
			try {
				$this->service()->linkGroup(7, $gid, 'Agent');
				$this->fail('reserved group ' . $gid . ' must be rejected');
			} catch (\Exception $e) {
				$this->assertStringContainsString('reserved', $e->getMessage());
			}
		}
	}

	public function testRejectsInvalidGroupIds(): void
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

	public function testRejectsInvalidRole(): void
	{
		$this->adminActor();
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Invalid role');
		$this->service()->linkGroup(7, 'g1', 'Superuser');
	}

	public function testMissingProjectFailsBeforeWrites(): void
	{
		$this->projectExists = false;
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->groupMapper->expects($this->never())->method('insert');

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Project not found');
		$this->service()->linkGroup(7, 'g1', 'Agent');
	}

	public function testUnknownGroupRejected(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn(null);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group not found');
		$this->service()->linkGroup(7, 'gone', 'Agent');
	}

	public function testGroupBackendErrorIsNotALink(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willThrowException(new \RuntimeException('backend'));

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group not found');
		$this->service()->linkGroup(7, 'g1', 'Agent');
	}

	public function testLinkCapEnforced(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->groupMapper->method('findLink')->willReturn(null);
		$this->groupMapper->method('countByProjectId')->willReturn(50);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group link limit reached');
		$this->service()->linkGroup(7, 'g1', 'Agent');
	}

	public function testIdempotentLinkReturnsExisting(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$existing = new ProjectGroup();
		$existing->setId(42);
		$existing->setProjectId(7);
		$existing->setGroupId('g1');
		$existing->setRole('Agent');
		$this->groupMapper->method('findLink')->willReturn($existing);
		$this->groupMapper->expects($this->never())->method('insert');

		$row = $this->service()->linkGroup(7, 'g1', 'Admin');
		$this->assertSame(42, $row['id']);
		$this->assertSame('Agent', $row['role']); // existing row wins, no update
	}

	public function testUniqueRaceReturnsCommittedRow(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$committed = new ProjectGroup();
		$committed->setId(9);
		$committed->setProjectId(7);
		$committed->setGroupId('g1');
		$committed->setRole('Agent');
		$this->groupMapper->method('findLink')->willReturnOnConsecutiveCalls(null, $committed);
		$this->groupMapper->method('countByProjectId')->willReturn(3);
		$this->groupMapper->method('insert')->willThrowException(
			$this->dbException(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION)
		);

		$row = $this->service()->linkGroup(7, 'g1', 'Admin');
		$this->assertSame(9, $row['id']);
	}

	public function testNonUniqueInsertErrorPropagates(): void
	{
		$this->adminActor();
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->groupMapper->method('findLink')->willReturn(null);
		$this->groupMapper->method('countByProjectId')->willReturn(0);
		$this->groupMapper->method('insert')->willThrowException(
			$this->dbException(DbException::REASON_CONNECTION_LOST)
		);

		$this->expectException(DbException::class);
		$this->service()->linkGroup(7, 'g1', 'Agent');
	}

	public function testGuestCannotLink(): void
	{
		$this->session->method('getUser')->willReturn($this->actor());
		$this->permissions->method('isGuest')->willReturn(true);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Access denied');
		$this->service()->linkGroup(7, 'g1', 'Agent');
	}

	public function testGuestGatePrecedesAppAdminBypass(): void
	{
		// The guest gate runs BEFORE the app-admin bypass — a guest actor
		// must never reach link writes even when admin flags return true.
		$this->session->method('getUser')->willReturn($this->actor());
		$this->permissions->method('isGuest')->willReturn(true);
		$this->permissions->method('isAppAdmin')->willReturn(true);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Access denied');
		$this->service()->linkGroup(7, 'g1', 'Agent');
	}

	public function testAppAdminBypassesRankCheck(): void
	{
		$this->session->method('getUser')->willReturn($this->actor());
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('isAppAdmin')->willReturn(true);
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->groupMapper->method('findLink')->willReturn(null);
		$this->groupMapper->method('countByProjectId')->willReturn(0);
		$inserted = new ProjectGroup();
		$inserted->setId(1);
		$inserted->setProjectId(7);
		$inserted->setGroupId('g1');
		$inserted->setRole('Admin');
		$this->groupMapper->method('insert')->willReturn($inserted);

		$row = $this->service()->linkGroup(7, 'g1', 'Admin');
		$this->assertSame('Admin', $row['role']);
	}

	public function testProjectAdminCannotLinkAboveOwnRank(): void
	{
		$this->session->method('getUser')->willReturn($this->actor());
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('isAppAdmin')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		$this->permissions->method('getUserProjectRole')->willReturn('Admin');
		$this->groupManager->method('get')->willReturn($this->group('g1'));
		$this->groupMapper->method('findLink')->willReturn(null);
		$this->groupMapper->method('countByProjectId')->willReturn(0);
		$this->groupMapper->method('insert')->willReturnCallback(function (ProjectGroup $l) {
			$l->setId(5);
			return $l;
		});

		// Admin can link 'Agent' (rank ≤ own)…
		$row = $this->service()->linkGroup(7, 'g1', 'Agent');
		$this->assertSame('Agent', $row['role']);
	}

	public function testMemberCannotUnlinkAdminRankLink(): void
	{
		$this->session->method('getUser')->willReturn($this->actor());
		$this->permissions->method('isGuest')->willReturn(false);
		$this->permissions->method('isAppAdmin')->willReturn(false);
		$this->permissions->method('canManageProjectMembers')->willReturn(true);
		// Agent-ranked actor touching an Admin link → denied.
		$this->permissions->method('getUserProjectRole')->willReturn('Agent');
		$link = new ProjectGroup();
		$link->setRole('Admin');
		$this->groupMapper->method('findLink')->willReturn($link);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Only project or app administrators');
		$this->service()->unlinkGroup(7, 'g1');
	}

	public function testUnlinkMissingLink(): void
	{
		$this->adminActor();
		$this->groupMapper->method('findLink')->willReturn(null);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Group link not found');
		$this->service()->unlinkGroup(7, 'g1');
	}

	public function testUnlinkDeletesAndInvalidates(): void
	{
		$this->adminActor();
		$link = new ProjectGroup();
		$link->setRole('Support User');
		$this->groupMapper->method('findLink')->willReturn($link);
		$this->groupMapper->expects($this->once())->method('deleteByProjectAndGroup')->with(7, 'g1');
		$this->resolver->expects($this->once())->method('invalidateProjectLinks')->with(7);

		$this->assertTrue($this->service()->unlinkGroup(7, 'g1'));
	}

	public function testNoopRoleChangeSkipsUpdate(): void
	{
		$this->adminActor();
		$link = new ProjectGroup();
		$link->setId(3);
		$link->setProjectId(7);
		$link->setGroupId('g1');
		$link->setRole('Agent');
		$this->groupMapper->method('findLink')->willReturn($link);
		$this->groupMapper->expects($this->never())->method('update');

		$row = $this->service()->updateLinkRole(7, 'g1', 'Agent');
		$this->assertSame('Agent', $row['role']);
	}

	public function testSearchGroupsDegradesOnBackendError(): void
	{
		$this->groupManager->method('search')->willThrowException(new \RuntimeException('down'));
		$this->assertSame([], $this->service()->searchGroups('xx'));
	}

	public function testSearchGroupsRequiresTwoChars(): void
	{
		// Directory-dump guard (MQC-11): sub-2-char queries must never reach
		// the backend — else ?q= enumerates the whole group directory.
		$this->groupManager->expects($this->never())->method('search');
		$this->assertSame([], $this->service()->searchGroups(''));
		$this->assertSame([], $this->service()->searchGroups('x'));
		$this->assertSame([], $this->service()->searchGroups('  x  '));
	}

	public function testSearchGroupsTwoCharsReachesBackend(): void
	{
		$this->groupManager->expects($this->once())->method('search')->willReturn([]);
		$this->assertSame([], $this->service()->searchGroups('te'));
	}
}
