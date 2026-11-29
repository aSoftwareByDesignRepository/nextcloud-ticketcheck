<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\GuestProjectAccessMapper;
use OCA\Ticketcheck\Service\EffectiveProjectRoleResolver;
use OCA\Ticketcheck\Service\PermissionService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The access plane consults EffectiveProjectRoleResolver when present
 * (direct ∪ group legs) and keeps the legacy direct-row query only when
 * constructed without one (BC for hand-rolled instances).
 */
final class PermissionServiceEffectiveRoleTest extends TestCase
{
	private function db(array $rows): IDBConnection
	{
		$result = $this->createMock(IResult::class);
		$queue = $rows;
		$result->method('fetch')->willReturnCallback(function () use (&$queue) {
			return array_shift($queue) ?: false;
		});
		$result->method('fetchOne')->willReturn(0);
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$func = $this->createMock(IFunctionBuilder::class);
		$func->method('count')->willReturn(
			$this->createMock(\OCP\DB\QueryBuilder\IQueryFunction::class)
		);
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('setMaxResults')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('func')->willReturn($func);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->method('executeQuery')->willReturn($result);
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		return $db;
	}

	private function service(?EffectiveProjectRoleResolver $resolver, array $directRows = []): PermissionService
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('u1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isInGroup')->willReturn(false);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			fn (string $a, string $k, string $d = '') => $d
		);
		return new PermissionService(
			$session,
			$groupManager,
			$config,
			$this->createMock(GuestProjectAccessMapper::class),
			$this->db($directRows),
			null, null, null, null,
			$resolver,
		);
	}

	public function testResolverRoleWinsWithoutDirectRow(): void
	{
		$resolver = $this->createMock(EffectiveProjectRoleResolver::class);
		$resolver->method('getEffectiveRole')->with(7, 'u1')->willReturn('Admin');

		$svc = $this->service($resolver, []);
		$this->assertTrue($svc->isProjectAdmin(7, 'u1'));
		$this->assertSame('Admin', $svc->getUserProjectRole(7, 'u1'));
		$this->assertTrue($svc->isProjectMember(7, 'u1'));
	}

	public function testResolverNullDenies(): void
	{
		$resolver = $this->createMock(EffectiveProjectRoleResolver::class);
		$resolver->method('getEffectiveRole')->willReturn(null);

		$svc = $this->service($resolver, [['role' => 'Admin']]);
		// Resolver is authoritative — the stale direct row must NOT leak through.
		$this->assertFalse($svc->isProjectAdmin(7, 'u1'));
	}

	public function testLegacyFallbackWithoutResolver(): void
	{
		$svc = $this->service(null, [['role' => 'Agent']]);
		$this->assertSame('Agent', $svc->getUserProjectRole(7, 'u1'));
		$this->assertFalse($svc->isProjectAdmin(7, 'u1'));

		$none = $this->service(null, []);
		$this->assertFalse($none->isProjectMember(7, 'u1'));
	}

	public function testLinkedMembershipFeedsStaffScope(): void
	{
		// US-002 AC-7: a group-linked user with no direct row must still
		// satisfy the project-membership branch of the access gates —
		// hasEnabledHelpdeskScope reaches hasProjectMembership via the
		// resolver, not the legacy direct-only query.
		$resolver = $this->createMock(EffectiveProjectRoleResolver::class);
		$resolver->method('userHasAnyMembership')->with('u1')->willReturn(true);

		$this->assertTrue($this->service($resolver, [])->hasEnabledHelpdeskScope('u1'));
	}

	public function testNoMembershipLeavesStaffScopeClosed(): void
	{
		$resolver = $this->createMock(EffectiveProjectRoleResolver::class);
		$resolver->method('userHasAnyMembership')->willReturn(false);

		$this->assertFalse($this->service($resolver, [])->hasEnabledHelpdeskScope('u1'));
	}

	public function testLinkedAdminFeedsBulkDelete(): void
	{
		// A group-derived project Admin gets the bulk-delete affordance —
		// canBulkDeleteTickets reads the effective map, not direct rows.
		$resolver = $this->createMock(EffectiveProjectRoleResolver::class);
		$resolver->method('userHasAdminMembership')->with('u1')->willReturn(true);

		$this->assertTrue($this->service($resolver, [])->canBulkDeleteTickets());
	}
}
