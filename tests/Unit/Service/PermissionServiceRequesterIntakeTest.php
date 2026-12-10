<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\GuestProjectAccessMapper;
use OCA\Ticketcheck\Db\HelpdeskProject;
use OCA\Ticketcheck\Db\HelpdeskProjectMapper;
use OCA\Ticketcheck\Db\ProjectRequesterGroup;
use OCA\Ticketcheck\Db\ProjectRequesterGroupMapper;
use OCA\Ticketcheck\Service\PermissionService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Requester-intake access predicates (spec requester-intake-2026-12-09
 * FM-03): the uid × mode matrix, the fail-closed group backend, the
 * unknown-enum posture, and the NN-01 isolation guarantee (intake never
 * becomes project access). Also pins the submittable-set union with the
 * NH-05 guest-access grants.
 */
final class PermissionServiceRequesterIntakeTest extends TestCase
{
	private const CFG_BASE = [
		'app_access_helpdesk_admins' => 'yes',
		'app_access_helpdesk_agents' => 'yes',
		'app_access_helpdesk_customers' => 'yes',
		'app_access_helpdesk_requesters' => 'yes',
		'app_access_requester_groups' => '[]',
		'app_access_extra_groups' => '',
		'access_restriction_enabled' => '0',
		'access_allowed_user_ids' => '[]',
		'app_admin_user_ids' => '[]',
	];

	private GuestProjectAccessMapper $grants;
	private ProjectRequesterGroupMapper $links;
	private HelpdeskProjectMapper $projects;
	/** @var array<int, string> */
	private array $modes = [];
	/** @var list<array{0:int,1:string}> */
	private array $linkRows = [];
	/** @var list<int> */
	private array $grantedProjectIds = [];
	/** @var array<string, list<string>> */
	private array $groupsOf = [];
	private bool $groupBackendThrows = false;
	private int $projectMemberCount = 0;

	protected function setUp(): void
	{
		$this->grants = $this->createMock(GuestProjectAccessMapper::class);
		$this->links = $this->createMock(ProjectRequesterGroupMapper::class);
		$this->projects = $this->createMock(HelpdeskProjectMapper::class);
		$this->modes = [];
		$this->linkRows = [];
		$this->grantedProjectIds = [];
		$this->groupsOf = [];
		$this->groupBackendThrows = false;
		$this->projectMemberCount = 0;
	}

	// ── requesterIntakeAccessForUid: uid × mode matrix ────────────────────

	public function testModeAllGrantsRequester(): void
	{
		$this->modes[7] = 'all';
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);
		self::assertTrue($svc->requesterIntakeAccessForUid('req1', 7));
	}

	public function testModeAllDoesNotGrantNonRequester(): void
	{
		$this->modes[7] = 'all';
		$svc = $this->service('agent1', ['agent1' => ['helpdesk_agents']]);
		self::assertFalse($svc->requesterIntakeAccessForUid('agent1', 7));
	}

	public function testModeClosedNeverGrants(): void
	{
		$this->modes[7] = 'closed';
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);
		self::assertFalse($svc->requesterIntakeAccessForUid('req1', 7));
	}

	public function testModeGroupsGrantsLinkedMember(): void
	{
		$this->modes[7] = 'groups';
		$this->linkRows = [[7, 'teachers']];
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters', 'teachers']]);
		self::assertTrue($svc->requesterIntakeAccessForUid('req1', 7));
	}

	public function testModeGroupsDeniesUnlinkedMember(): void
	{
		$this->modes[7] = 'groups';
		$this->linkRows = [[7, 'teachers']];
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters', 'office']]);
		self::assertFalse($svc->requesterIntakeAccessForUid('req1', 7));
	}

	public function testUnknownEnumIsTreatedAsClosed(): void
	{
		$this->modes[7] = 'bogus';
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);
		self::assertFalse($svc->requesterIntakeAccessForUid('req1', 7));
	}

	public function testMissingProjectIsClosed(): void
	{
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);
		self::assertFalse($svc->requesterIntakeAccessForUid('req1', 999));
	}

	public function testGroupBackendExceptionDeniesNeverThrows(): void
	{
		$this->modes[7] = 'groups';
		$this->linkRows = [[7, 'teachers']];
		$this->groupBackendThrows = true;
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters', 'teachers']]);
		self::assertFalse($svc->requesterIntakeAccessForUid('req1', 7));
	}

	public function testIdentityActorIsNeverARequester(): void
	{
		$this->modes[7] = 'all';
		$svc = $this->service(null, []);
		self::assertFalse($svc->requesterIntakeAccessForUid('portal:42', 7));
	}

	public function testMasterToggleOffDeniesEvenForGroupMember(): void
	{
		$this->modes[7] = 'all';
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']], [
			'app_access_helpdesk_requesters' => 'no',
		]);
		self::assertFalse($svc->requesterIntakeAccessForUid('req1', 7));
	}

	// ── NN-01 isolation ──────────────────────────────────────────────────

	public function testIntakeNeverLeaksIntoCanAccessProject(): void
	{
		// Dual-role: requester-group member only (no staff leg, no project
		// membership). Intake 'all' on project 7 must not become project
		// access on staff surfaces.
		$this->modes[7] = 'all';
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);
		self::assertTrue($svc->requesterIntakeAccessForUid('req1', 7));
		self::assertFalse($svc->canAccessProject(7));
	}

	public function testDualRoleStaffSeesOwnTicketButNotStaffQueue(): void
	{
		$this->modes[7] = 'all';
		$this->groupsOf = [
			'req1' => ['helpdesk_requesters'],
			'agent1' => ['helpdesk_agents'],
		];
		$svc = $this->service('req1', $this->groupsOf);
		$ticket = $this->ticket('agent1', 'shared@x.io', 7);
		self::assertTrue($svc->isRequesterScopedTicket($ticket, 'req1', 'shared@x.io'));
		self::assertFalse($svc->canAccessProject(7));
	}

	public function testStaffFiledTicketWithoutIntakeStillDenied(): void
	{
		$this->modes[7] = 'closed';
		$this->groupsOf = [
			'req1' => ['helpdesk_requesters'],
			'agent1' => ['helpdesk_agents'],
		];
		$svc = $this->service('req1', $this->groupsOf);
		$ticket = $this->ticket('agent1', 'shared@x.io', 7);
		self::assertFalse($svc->isRequesterScopedTicket($ticket, 'req1', 'shared@x.io'));
	}

	public function testDanglingGroupLinkGrantsNothing(): void
	{
		// Dangling gid: the link row survives a group deletion and can never
		// match a member (FM-04); access stays closed.
		$this->linkRows = [[7, 'deleted-team']];
		$this->modes[7] = 'groups';
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);

		self::assertFalse($svc->requesterIntakeAccessForUid('req1', 7));
	}

	public function testGuestGroupMemberNeverGainsIntake(): void
	{
		// NN-03: the guest scope (helpdesk_customers) is not the requester
		// scope; intake must not widen it even in 'all' mode.
		$this->modes[7] = 'all';
		$svc = $this->service('guest1', ['guest1' => ['helpdesk_customers']]);
		self::assertFalse($svc->requesterIntakeAccessForUid('guest1', 7));
	}

	// ── getRequesterSubmittableProjectIds ────────────────────────────────

	public function testSubmittableUnionOfAllGroupsAndGrants(): void
	{
		$this->projects->method('findIntakeEnabled')->willReturn([
			1 => 'all',
			2 => 'groups',
			3 => 'closed',
		]);
		$this->links->method('findByProjectIds')->willReturn([
			$this->link(2, 'teachers'),
		]);
		$this->grantedProjectIds = [9];
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters', 'teachers']], [
			'app_access_requester_project_access' => 'yes',
		]);

		self::assertSame([1, 2, 9], $svc->getRequesterSubmittableProjectIds('req1'));
	}

	public function testSubmittableWithoutGrantsToggleExcludesGrantRows(): void
	{
		$this->projects->method('findIntakeEnabled')->willReturn([1 => 'all']);
		$this->grantedProjectIds = [9];
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);

		self::assertSame([1], $svc->getRequesterSubmittableProjectIds('req1'));
	}

	public function testSubmittableEmptyForNonRequester(): void
	{
		$this->projects->method('findIntakeEnabled')->willReturn([1 => 'all']);
		$svc = $this->service('agent1', ['agent1' => ['helpdesk_agents']]);
		self::assertSame([], $svc->getRequesterSubmittableProjectIds('agent1'));
	}

	public function testSubmittableIsMemoizedPerRequest(): void
	{
		$this->projects->expects($this->once())->method('findIntakeEnabled')->willReturn([1 => 'all']);
		$svc = $this->service('req1', ['req1' => ['helpdesk_requesters']]);
		self::assertSame([1], $svc->getRequesterSubmittableProjectIds('req1'));
		self::assertSame([1], $svc->getRequesterSubmittableProjectIds('req1'));
	}

	// ── Helpers ─────────────────────────────────────────────────────────

	private function service(string|null $uid, array $groupsOf, array $config = []): PermissionService
	{
		$this->groupsOf = $groupsOf + $this->groupsOf;

		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('getEMailAddress')->willReturn($uid . '@x.io');
		}

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(false);
		$groupManager->method('isInGroup')->willReturnCallback(
			function (string $subject, string $gid): bool {
				if ($this->groupBackendThrows) {
					throw new \RuntimeException('LDAP down');
				}
				return in_array($gid, $this->groupsOf[$subject] ?? [], true);
			}
		);

		$merged = $config + self::CFG_BASE;
		$cfg = $this->createMock(IConfig::class);
		$cfg->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use ($merged): string {
				return $merged[$key] ?? $default;
			}
		);

		$this->grants->method('getProjectsForUser')->willReturnCallback(
			fn (): array => $this->grantedProjectIds
		);

		$this->projects->method('find')->willReturnCallback(
			function (int $id): HelpdeskProject {
				if (!isset($this->modes[$id])) {
					throw new \RuntimeException('missing project');
				}
				$p = new HelpdeskProject();
				$p->setId($id);
				$p->setRequesterIntake($this->modes[$id]);
				return $p;
			}
		);

		$this->links->method('findByProjectIds')->willReturnCallback(
			function (array $ids): array {
				$out = [];
				foreach ($this->linkRows as [$projectId, $gid]) {
					if (in_array($projectId, $ids, true)) {
						$out[] = $this->link($projectId, $gid);
					}
				}
				return $out;
			}
		);

		$result = $this->createMock(IResult::class);
		$result->method('fetchOne')->willReturn($this->projectMemberCount);
		$result->method('fetch')->willReturn(false);
		$expr = $this->createMock(IExpressionBuilder::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->method('executeQuery')->willReturn($result);
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return new PermissionService(
			$session,
			$groupManager,
			$cfg,
			$this->grants,
			$db,
			null,
			null,
			null,
			null,
			null,
			$this->links,
			$this->projects,
		);
	}

	private function link(int $projectId, string $gid): ProjectRequesterGroup
	{
		$link = new ProjectRequesterGroup();
		$link->setProjectId($projectId);
		$link->setGroupId($gid);
		return $link;
	}

	private function ticket(string $createdBy, string $customerEmail, ?int $projectId = null): object
	{
		return new class($createdBy, $customerEmail, $projectId) {
			public function __construct(
				private readonly string $createdBy,
				private readonly string $customerEmail,
				private readonly ?int $projectId,
			) {}
			public function getCreatedBy(): string { return $this->createdBy; }
			public function getCustomerEmail(): string { return $this->customerEmail; }
			public function getProjectId(): ?int { return $this->projectId; }
		};
	}
}
