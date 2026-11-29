<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\ProjectGroup;
use OCA\Ticketcheck\Db\ProjectGroupMapper;
use OCA\Ticketcheck\Service\EffectiveProjectRoleResolver;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Pins the effective-role contract (spec §4): direct ∪ linked-group legs,
 * max-rank pick, customers void everything, group-backend outages deny
 * (never grant), and stale links contribute nothing while staying listed.
 */
final class EffectiveProjectRoleResolverTest extends TestCase
{
	private IGroupManager $groupManager;
	private IUserManager $userManager;
	private ProjectGroupMapper $groupMapper;
	private IDBConnection $db;
	private IResult $directResult;
	private array $directRows = [];

	protected function setUp(): void
	{
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupMapper = $this->createMock(ProjectGroupMapper::class);
		$this->directResult = $this->createMock(IResult::class);
		$this->directResult->method('fetch')->willReturnCallback(function () {
			return array_shift($this->directRows) ?: false;
		});

		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->method('executeQuery')->willReturn($this->directResult);

		$this->db = $this->createMock(IDBConnection::class);
		$this->db->method('getQueryBuilder')->willReturn($qb);
	}

	private function resolver(): EffectiveProjectRoleResolver
	{
		return new EffectiveProjectRoleResolver(
			$this->db,
			$this->groupManager,
			$this->userManager,
			$this->groupMapper,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function link(int $projectId, string $gid, string $role): ProjectGroup
	{
		$link = new ProjectGroup();
		$link->setProjectId($projectId);
		$link->setGroupId($gid);
		$link->setRole($role);
		$link->setAddedBy('admin');
		return $link;
	}

	private function user(string $uid, bool $enabled = true): IUser
	{
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('isEnabled')->willReturn($enabled);
		$u->method('getDisplayName')->willReturn('User ' . $uid);
		return $u;
	}

	private function group(string $gid, array $users): IGroup
	{
		$g = $this->createMock(IGroup::class);
		$g->method('getGID')->willReturn($gid);
		$g->method('getDisplayName')->willReturn('Team ' . $gid);
		$g->method('getUsers')->willReturn($users);
		return $g;
	}

	public function testRankOrdering(): void
	{
		$this->assertGreaterThan(
			EffectiveProjectRoleResolver::roleRank('Agent'),
			EffectiveProjectRoleResolver::roleRank('Admin'),
		);
		$this->assertGreaterThan(
			EffectiveProjectRoleResolver::roleRank('Support User'),
			EffectiveProjectRoleResolver::roleRank('Agent'),
		);
		$this->assertSame(0, EffectiveProjectRoleResolver::roleRank('bogus'));
	}

	public function testDirectRoleReturnedWithoutGroups(): void
	{
		$this->directRows = [['project_id' => 7, 'role' => 'Agent']];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturn($this->user('u1'));
		$this->groupManager->method('getUserGroupIds')->willReturn([]);

		$r = $this->resolver();
		$this->assertSame('Agent', $r->getEffectiveRole(7, 'u1'));
		$this->assertNull($r->getEffectiveRole(8, 'u1'));
		$this->assertSame([7 => 'Agent'], $r->getUserProjectRoles('u1'));
	}

	public function testMaxRankAcrossLegs(): void
	{
		$this->directRows = [['project_id' => 7, 'role' => 'Support User']];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturn($this->user('u1'));
		$this->groupManager->method('getUserGroupIds')->willReturn(['g1', 'g2']);
		$this->groupMapper->method('findByGroupIds')->willReturn([
			$this->link(7, 'g1', 'Agent'),
			$this->link(7, 'g2', 'Support User'),
			$this->link(9, 'g1', 'Admin'),
		]);

		$r = $this->resolver();
		$this->assertSame('Agent', $r->getEffectiveRole(7, 'u1'));
		$this->assertSame('Admin', $r->getEffectiveRole(9, 'u1'));
	}

	public function testDirectRoleWinsWhenHigher(): void
	{
		$this->directRows = [['project_id' => 7, 'role' => 'Admin']];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturn($this->user('u1'));
		$this->groupManager->method('getUserGroupIds')->willReturn(['g1']);
		$this->groupMapper->method('findByGroupIds')->willReturn([
			$this->link(7, 'g1', 'Support User'),
		]);

		$this->assertSame('Admin', $this->resolver()->getEffectiveRole(7, 'u1'));
	}

	public function testCustomerGetsNoEffectiveRole(): void
	{
		$this->directRows = [['project_id' => 7, 'role' => 'Admin']];
		$this->groupManager->method('isInGroup')
			->willReturnCallback(fn (string $uid, string $gid) => $gid === 'helpdesk_customers');
		$this->userManager->method('get')->willReturn($this->user('cust'));

		$r = $this->resolver();
		$this->assertNull($r->getEffectiveRole(7, 'cust'));
		$this->assertSame([], $r->getUserProjectRoles('cust'));
		$this->assertFalse($r->userHasAnyMembership('cust'));
	}

	public function testGroupBackendFailureFailsClosed(): void
	{
		$this->directRows = [['project_id' => 7, 'role' => 'Support User']];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturn($this->user('u1'));
		$this->groupManager->method('getUserGroupIds')
			->willThrowException(new \RuntimeException('LDAP gone'));
		$this->groupMapper->expects($this->never())->method('findByGroupIds');

		$r = $this->resolver();
		// Direct leg still applies, group legs denied — never granted.
		$this->assertSame('Support User', $r->getEffectiveRole(7, 'u1'));
		$this->assertNull($r->getEffectiveRole(9, 'u1'));
	}

	public function testDeletedUserHasNoGroupLegs(): void
	{
		$this->directRows = [];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturn(null);

		$r = $this->resolver();
		$this->assertSame([], $r->getUserProjectRoles('ghost'));
		$this->assertFalse($r->userHasAnyMembership('ghost'));
	}

	public function testMissingTableDegradesToDirectOnly(): void
	{
		$this->directRows = [['project_id' => 7, 'role' => 'Agent']];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturn($this->user('u1'));
		$this->groupManager->method('getUserGroupIds')->willReturn(['g1']);
		// OCP\DB\Exception::getReason() is null on the base class; the real
		// DbalException derives it — pin it so isMissingSchemaObject fires.
		$this->groupMapper->method('findByGroupIds')
			->willThrowException(new class('table missing', \OCP\DB\Exception::REASON_DATABASE_OBJECT_NOT_FOUND) extends \OCP\DB\Exception {
				public function __construct(string $message, private int $reason)
				{
					parent::__construct($message);
				}
				public function getReason(): ?int
				{
					return $this->reason;
				}
			});

		$this->assertSame('Agent', $this->resolver()->getEffectiveRole(7, 'u1'));
	}

	public function testLinkRowsFlagStaleGroups(): void
	{
		$this->groupMapper->method('findByProjectId')->willReturn([
			$this->link(7, 'live', 'Agent'),
			$this->link(7, 'gone', 'Support User'),
		]);
		$this->groupManager->method('get')->willReturnCallback(
			fn (string $gid) => $gid === 'live' ? $this->group('live', []) : null
		);

		$rows = $this->resolver()->getProjectGroupLinks(7);
		$this->assertCount(2, $rows);
		$this->assertFalse($rows[0]['missing']);
		$this->assertSame('Team live', $rows[0]['display_name']);
		$this->assertTrue($rows[1]['missing']);
		$this->assertSame('gone', $rows[1]['display_name']);
		$this->assertNull($rows[1]['member_count']);
	}

	public function testEffectiveMembersUnionAndCaps(): void
	{
		$this->directRows = []; // direct member listing also uses the qb mock
		// getEffectiveMembers first queries direct rows for the project.
		$this->directRows = [['id' => 5, 'user_id' => 'direct1', 'role' => 'Support User']];

		$groupOnly = $this->user('group1');
		$disabled = $this->user('off', false);
		$customer = $this->user('cust');
		$shared = $this->user('direct1');
		$group = $this->group('g1', [$groupOnly, $disabled, $customer, $shared]);

		$this->groupMapper->method('findByProjectId')->willReturn([
			$this->link(7, 'g1', 'Agent'),
		]);
		$this->groupManager->method('get')->willReturn($group);
		$this->groupManager->method('isInGroup')->willReturnCallback(
			fn (string $uid, string $gid) => $gid === 'helpdesk_customers' && $uid === 'cust'
		);
		$this->userManager->method('get')->willReturnCallback(
			fn (string $uid) => $this->user($uid)
		);

		$members = $this->resolver()->getEffectiveMembers(7);
		$byUid = array_column($members, null, 'user_id');

		// disabled + customer filtered; shared upgraded to max-rank role.
		$this->assertArrayNotHasKey('off', $byUid);
		$this->assertArrayNotHasKey('cust', $byUid);
		$this->assertSame('Agent', $byUid['direct1']['role']);
		$this->assertSame('direct+groups', $byUid['direct1']['via']);
		$this->assertSame(['g1'], $byUid['direct1']['via_group_ids']);
		$this->assertSame(['Team g1'], $byUid['direct1']['via_group_names']);
		// Group-only row: no fabricated member id.
		$this->assertSame('groups', $byUid['group1']['via']);
		$this->assertNull($byUid['group1']['id']);
		$this->assertSame('Agent', $byUid['group1']['role']);
	}

	public function testStaleLinkContributesNoMembers(): void
	{
		$this->directRows = [];
		$this->groupMapper->method('findByProjectId')->willReturn([
			$this->link(7, 'gone', 'Admin'),
		]);
		$this->groupManager->method('get')->willReturn(null);

		$this->assertSame([], $this->resolver()->getEffectiveMembers(7));
	}

	public function testGroupMapBackendErrorFailsClosed(): void
	{
		// Non-schema backend failure on the link map (spec §9.4): group
		// legs denied, direct rows still apply, one warn — never a 500.
		$this->directRows = [['project_id' => 7, 'role' => 'Agent']];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturn($this->user('u1'));
		$this->groupManager->method('getUserGroupIds')->willReturn(['g1']);
		$this->groupMapper->method('findByGroupIds')
			->willThrowException(new \RuntimeException('backend hiccup'));

		$r = $this->resolver();
		$this->assertSame('Agent', $r->getEffectiveRole(7, 'u1'));
		$this->assertSame([7 => 'Agent'], $r->getUserProjectRoles('u1'));
	}

	public function testExpansionCapsAtLimit(): void
	{
		$this->directRows = [];
		$users = [];
		for ($i = 0; $i < EffectiveProjectRoleResolver::EXPANSION_CAP + 50; $i++) {
			$users[] = $this->user('u' . $i);
		}
		$this->groupMapper->method('findByProjectId')->willReturn([
			$this->link(7, 'big', 'Agent'),
		]);
		$this->groupManager->method('get')->willReturn($this->group('big', $users));
		$this->groupManager->method('isInGroup')->willReturn(false);
		$this->userManager->method('get')->willReturnCallback(
			fn (string $uid) => $this->user($uid)
		);

		$members = $this->resolver()->getEffectiveMembers(7);
		$this->assertCount(EffectiveProjectRoleResolver::EXPANSION_CAP, $members);
		// Deterministic truncation: the same call yields the same set.
		$this->assertSame(
			array_column($members, 'user_id'),
			array_column($this->resolver()->getEffectiveMembers(7), 'user_id')
		);
	}

	public function testInvalidateRoleMapsRefetchesLinks(): void
	{
		// The uid's NC group ids are request-stable, so they stay cached
		// across invalidation; the LINK rows are what link/unlink mutates.
		$this->directRows = [['project_id' => 7, 'role' => 'Support User']];
		$this->groupManager->method('isInGroup')->willReturn(false);
		$user = $this->user('u1');
		$this->userManager->method('get')->willReturn($user);
		$this->groupManager->expects($this->once())
			->method('getUserGroupIds')
			->willReturn(['g1']);
		$this->groupMapper->expects($this->exactly(2))
			->method('findByGroupIds')
			->willReturnOnConsecutiveCalls(
				[],
				[$this->link(7, 'g1', 'Admin')],
			);

		$r = $this->resolver();
		$this->assertSame('Support User', $r->getEffectiveRole(7, 'u1'));
		$r->invalidateRoleMaps();
		$this->directRows = [['project_id' => 7, 'role' => 'Support User']];
		$this->assertSame('Admin', $r->getEffectiveRole(7, 'u1'));
	}
}
