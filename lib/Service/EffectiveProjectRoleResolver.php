<?php

declare(strict_types=1);

/**
 * Single authority for effective project membership (spec §9.4, NN-08).
 *
 * "Effective" = direct hd_proj_members rows ∪ hd_proj_groups link legs,
 * merged by max role rank (Admin:3 > Agent:2 > Support User:1).
 *
 * Hard rules:
 * - Bulk maps, never per-project group queries: directRoles(uid) and
 *   groupRoles(uid) are each one indexed query, cached per request.
 * - Fail-closed: any group-backend exception yields an empty group map
 *   (direct rows still apply) plus one warn log — never a 500, never a
 *   widened grant.
 * - helpdesk_customers are excluded from resolution AND expansion (NN-02).
 * - Missing hd_proj_groups (upgrade window) degrades to direct-only via
 *   DbQueryGuard::isMissingSchemaObject — no 500.
 * - Stale links (group deleted upstream) contribute nothing; rows are
 *   kept and flagged for the UI badge (NN-06: never auto-delete).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\DbQueryGuard;
use OCA\Ticketcheck\Db\ProjectGroup;
use OCA\Ticketcheck\Db\ProjectGroupMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class EffectiveProjectRoleResolver
{
	private const TABLE_PROJECT_MEMBERS = 'hd_proj_members';
	public const CUSTOMER_GROUP = 'helpdesk_customers';

	/** Hard cap on expanded effective members per project per operation (FM-04). */
	public const EXPANSION_CAP = 500;

	private const ROLE_RANK = [
		'Support User' => 1,
		'Agent' => 2,
		'Admin' => 3,
	];

	private IDBConnection $db;
	private IGroupManager $groupManager;
	private IUserManager $userManager;
	private ProjectGroupMapper $groupMapper;
	private ?LoggerInterface $logger;

	/** @var array<string, array<int, string>> uid => (projectId => effective role) */
	private array $roleMapCache = [];
	/** @var array<string, list<string>> uid => group ids; [] also means "backend failed" (fail-closed) */
	private array $userGidsCache = [];
	/** @var array<string, bool> uid => is helpdesk customer */
	private array $customerCache = [];
	/** @var array<int, list<array{id:int,project_id:int,group_id:string,role:string,added_at:mixed,added_by:string,display_name:string,member_count:?int,missing:bool}>> */
	private array $linkRowsCache = [];

	public function __construct(
		IDBConnection $db,
		IGroupManager $groupManager,
		IUserManager $userManager,
		ProjectGroupMapper $groupMapper,
		?LoggerInterface $logger = null
	) {
		$this->db = $db;
		$this->groupManager = $groupManager;
		$this->userManager = $userManager;
		$this->groupMapper = $groupMapper;
		$this->logger = $logger;
	}

	public static function roleRank(string $role): int
	{
		return self::ROLE_RANK[$role] ?? 0;
	}

	/**
	 * Effective role for one project/user pair, or null when the user has
	 * no membership leg. O(1) after the first call per uid per request.
	 */
	public function getEffectiveRole(int $projectId, string $userId): ?string
	{
		if ($projectId <= 0 || $userId === '') {
			return null;
		}
		$map = $this->getUserProjectRoles($userId);
		return $map[$projectId] ?? null;
	}

	/**
	 * Full effective map for a uid: project_id => role.
	 *
	 * @return array<int, string>
	 */
	public function getUserProjectRoles(string $userId): array
	{
		if ($userId === '') {
			return [];
		}
		if (!array_key_exists($userId, $this->roleMapCache)) {
			$this->roleMapCache[$userId] = $this->buildUserProjectRoles($userId);
		}
		return $this->roleMapCache[$userId];
	}

	/**
	 * directRoles ∪ groupRoles non-empty — feeds hasProjectMembership so a
	 * group-linked user passes staff-scope gates.
	 */
	public function userHasAnyMembership(string $userId): bool
	{
		return $this->getUserProjectRoles($userId) !== [];
	}

	/**
	 * Any effective Admin role anywhere — feeds canBulkDeleteTickets.
	 */
	public function userHasAdminMembership(string $userId): bool
	{
		foreach ($this->getUserProjectRoles($userId) as $role) {
			if ($role === 'Admin') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Link rows for a project, decorated for the API/UI: display_name,
	 * member_count, missing flag. Stale rows are returned, never dropped.
	 *
	 * @return list<array{id:int,project_id:int,group_id:string,role:string,added_at:mixed,added_by:string,display_name:string,member_count:?int,missing:bool}>
	 */
	public function getProjectGroupLinks(int $projectId): array
	{
		if (!array_key_exists($projectId, $this->linkRowsCache)) {
			$this->linkRowsCache[$projectId] = $this->buildLinkRows($projectId);
		}
		return $this->linkRowsCache[$projectId];
	}

	/**
	 * Drop cached link rows for a project after a mutation so subsequent
	 * reads in the same request see the new state.
	 */
	public function invalidateProjectLinks(int $projectId): void
	{
		unset($this->linkRowsCache[$projectId]);
	}

	/**
	 * Drop all cached role maps — called after link mutations so the same
	 * request cannot serve a pre-mutation effective role.
	 */
	public function invalidateRoleMaps(): void
	{
		$this->roleMapCache = [];
	}

	/**
	 * Effective member roster: direct members plus group-derived users,
	 * deduplicated by uid with max-rank roles and provenance. Customers and
	 * disabled users never appear; the set is capped at EXPANSION_CAP with
	 * deterministic ordering so truncation is stable across calls.
	 *
	 * @return list<array{id:?int,user_id:string,user_name:string,user_email:string,role:string,via:string,via_group_ids:list<string>,via_group_names:list<string>}>
	 */
	public function getEffectiveMembers(int $projectId): array
	{
		if ($projectId <= 0) {
			return [];
		}

		/** @var array<string, array{id:?int,user_id:string,user_name:string,user_email:string,role:string,via:string,via_group_ids:list<string>,via_group_names:list<string>}> $members */
		$members = [];

		foreach ($this->loadDirectMemberRows($projectId) as $row) {
			$uid = (string)$row['user_id'];
			if ($uid === '') {
				continue;
			}
			$user = $this->userManager->get($uid);
			$members[$uid] = [
				'id' => isset($row['id']) ? (int)$row['id'] : null,
				'user_id' => $uid,
				'user_name' => $user !== null ? (string)$user->getDisplayName() : $uid,
				'user_email' => $user !== null ? (string)($user->getEMailAddress() ?? '') : '',
				'role' => (string)$row['role'],
				'via' => 'direct',
				'via_group_ids' => [],
				'via_group_names' => [],
			];
		}

		foreach ($this->getProjectGroupLinks($projectId) as $link) {
			if ($link['missing']) {
				continue; // stale link — row kept, contributes nothing
			}
			$gid = $link['group_id'];
			try {
				$group = $this->groupManager->get($gid);
			} catch (\Throwable $e) {
				$this->warnOnce('expand-group', $gid, 'group lookup failed during expansion', $e);
				continue;
			}
			if ($group === null) {
				continue;
			}
			try {
				$users = $group->getUsers();
			} catch (\Throwable $e) {
				$this->warnOnce('expand-users', $gid, 'group member listing failed during expansion', $e);
				continue;
			}
			foreach ($users as $user) {
				if (!$user instanceof IUser) {
					continue;
				}
				$uid = (string)$user->getUID();
				if ($uid === '' || $this->isCustomer($uid) || !$this->isEnabled($user)) {
					continue;
				}
				if (isset($members[$uid])) {
					$existing = &$members[$uid];
					if (self::roleRank($link['role']) > self::roleRank($existing['role'])) {
						$existing['role'] = $link['role'];
					}
					if (!in_array($gid, $existing['via_group_ids'], true)) {
						$existing['via_group_ids'][] = $gid;
						$existing['via_group_names'][] = $link['display_name'];
					}
					$existing['via'] = $existing['id'] !== null ? 'direct+groups' : 'groups';
					continue;
				}
				if (count($members) >= self::EXPANSION_CAP) {
					$this->warnOnce('expand-cap', (string)$projectId, 'effective member expansion truncated at ' . self::EXPANSION_CAP . ' users', null);
					break 2;
				}
				$members[$uid] = [
					'id' => null,
					'user_id' => $uid,
					'user_name' => (string)$user->getDisplayName(),
					'user_email' => (string)($user->getEMailAddress() ?? ''),
					'role' => $link['role'],
					'via' => 'groups',
					'via_group_ids' => [$gid],
					'via_group_names' => [$link['display_name']],
				];
			}
		}

		// Deterministic order: role rank desc, then uid asc — truncation and
		// UI rendering are stable across calls and processes.
		$rows = array_values($members);
		usort($rows, static function (array $a, array $b): int {
			$rankCmp = self::roleRank($b['role']) <=> self::roleRank($a['role']);
			if ($rankCmp !== 0) {
				return $rankCmp;
			}
			return strcmp((string)$a['user_id'], (string)$b['user_id']);
		});
		return $rows;
	}

	// ── internals ─────────────────────────────────────────────────────────

	/**
	 * @return array<int, string> projectId => effective role
	 */
	private function buildUserProjectRoles(string $userId): array
	{
		// Customers never hold an effective role — resolution AND expansion
		// exclude them entirely (NN-02). Group-backend failure on the
		// containment check degrades to non-customer so direct rows still
		// apply (LDAP outage → direct-only, never a lockout of staff).
		if ($this->isCustomer($userId)) {
			return [];
		}

		$map = $this->loadDirectRoleMap($userId);

		foreach ($this->loadGroupLinkRows($userId) as $row) {
			$pid = (int)$row['project_id'];
			$role = (string)$row['role'];
			if (!isset($map[$pid]) || self::roleRank($role) > self::roleRank($map[$pid])) {
				$map[$pid] = $role;
			}
		}
		return $map;
	}

	/**
	 * @return array<int, string> projectId => direct role
	 */
	private function loadDirectRoleMap(string $userId): array
	{
		$map = [];
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('project_id', 'role')
				->from(self::TABLE_PROJECT_MEMBERS)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$pid = (int)$row['project_id'];
				$role = (string)$row['role'];
				if (!isset($map[$pid]) || self::roleRank($role) > self::roleRank($map[$pid])) {
					$map[$pid] = $role;
				}
			}
			$result->closeCursor();
		} catch (\Throwable $e) {
			if (!DbQueryGuard::isMissingSchemaObject($e)) {
				throw $e;
			}
		}
		return $map;
	}

	/**
	 * Raw link rows joined on the uid's live NC group ids. Fail-closed:
	 * backend outage → []; missing table → [] (upgrade window).
	 *
	 * @return list<array{project_id:int,role:string,group_id:string}>
	 */
	private function loadGroupLinkRows(string $userId): array
	{
		$gids = $this->getUserGroupIds($userId);
		if ($gids === []) {
			return [];
		}
		try {
			$rows = [];
			foreach ($this->groupMapper->findByGroupIds($gids) as $link) {
				$rows[] = [
					'project_id' => (int)$link->getProjectId(),
					'role' => (string)$link->getRole(),
					'group_id' => (string)$link->getGroupId(),
				];
			}
			return $rows;
		} catch (\Throwable $e) {
			if (DbQueryGuard::isMissingSchemaObject($e)) {
				return [];
			}
			$this->warnOnce('group-map', $userId, 'project-group link map failed; group legs denied', $e);
			return [];
		}
	}

	/**
	 * @return list<array{id:int,project_id:int,group_id:string,role:string,added_at:mixed,added_by:string,display_name:string,member_count:?int,missing:bool}>
	 */
	private function buildLinkRows(int $projectId): array
	{
		try {
			$links = $this->groupMapper->findByProjectId($projectId);
		} catch (\Throwable $e) {
			if (DbQueryGuard::isMissingSchemaObject($e)) {
				return [];
			}
			$this->warnOnce('links', (string)$projectId, 'project-group link listing failed', $e);
			return [];
		}

		$rows = [];
		foreach ($links as $link) {
			$gid = (string)$link->getGroupId();
			[$displayName, $memberCount, $missing] = $this->describeGroup($gid);
			$rows[] = [
				'id' => (int)$link->getId(),
				'project_id' => (int)$link->getProjectId(),
				'group_id' => $gid,
				'role' => (string)$link->getRole(),
				'added_at' => $link->getAddedAt() instanceof \DateTimeInterface
					? $link->getAddedAt()->format(\DateTimeInterface::ATOM)
					: null,
				'added_by' => (string)$link->getAddedBy(),
				'display_name' => $displayName,
				'member_count' => $memberCount,
				'missing' => $missing,
			];
		}
		return $rows;
	}

	/**
	 * Resolve a gid to (display name, member count, stale flag). A deleted
	 * or unreachable group is "missing": name falls back to the raw gid,
	 * count is null. Never throws.
	 *
	 * @return array{0:string,1:?int,2:bool}
	 */
	private function describeGroup(string $gid): array
	{
		try {
			$group = $this->groupManager->get($gid);
		} catch (\Throwable $e) {
			$this->warnOnce('describe', $gid, 'group lookup failed; treating link as stale', $e);
			return [$gid, null, true];
		}
		if ($group === null) {
			return [$gid, null, true];
		}
		$displayName = (string)$group->getDisplayName();
		if ($displayName === '') {
			$displayName = $gid;
		}
		try {
			$memberCount = count($group->getUsers());
		} catch (\Throwable $e) {
			$memberCount = null;
			$this->warnOnce('describe-count', $gid, 'group member count failed', $e);
		}
		return [$displayName, $memberCount, false];
	}

	private function isCustomer(string $userId): bool
	{
		if (!array_key_exists($userId, $this->customerCache)) {
			try {
				$this->customerCache[$userId] = (bool)$this->groupManager->isInGroup($userId, self::CUSTOMER_GROUP);
			} catch (\Throwable $e) {
				$this->warnOnce('customer', $userId, 'customer containment check failed; assuming non-customer', $e);
				$this->customerCache[$userId] = false;
			}
		}
		return $this->customerCache[$userId];
	}

	private function isEnabled(IUser $user): bool
	{
		try {
			return $user->isEnabled();
		} catch (\Throwable $e) {
			return true;
		}
	}

	/**
	 * getUserGroupIds takes IUser, never a uid string (spec §9.4). Backend
	 * failures → [] + one warn: group legs are denied, direct rows apply.
	 *
	 * @return list<string>
	 */
	private function getUserGroupIds(string $userId): array
	{
		if (!array_key_exists($userId, $this->userGidsCache)) {
			try {
				$user = $this->userManager->get($userId);
				$this->userGidsCache[$userId] = $user === null
					? []
					: array_values(array_map('strval', $this->groupManager->getUserGroupIds($user)));
			} catch (\Throwable $e) {
				$this->userGidsCache[$userId] = [];
				$this->warnOnce('gids', $userId, 'group backend failed; project-group legs denied', $e);
			}
		}
		return $this->userGidsCache[$userId];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function loadDirectMemberRows(int $projectId): array
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'user_id', 'role')
				->from(self::TABLE_PROJECT_MEMBERS)
				->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
			$result = $qb->executeQuery();
			$rows = [];
			while ($row = $result->fetch()) {
				$rows[] = $row;
			}
			$result->closeCursor();
			return $rows;
		} catch (\Throwable $e) {
			if (DbQueryGuard::isMissingSchemaObject($e)) {
				return [];
			}
			throw $e;
		}
	}

	/** @var array<string, bool> */
	private array $warnedKeys = [];

	private function warnOnce(string $scope, string $subject, string $message, ?\Throwable $e): void
	{
		$key = $scope . ':' . $subject;
		if (isset($this->warnedKeys[$key])) {
			return;
		}
		$this->warnedKeys[$key] = true;
		$context = ['app' => 'ticketcheck', 'subject' => $subject];
		if ($e !== null) {
			$context['exception'] = $e;
		}
		$this->logger?->warning('[project-groups] ' . $message, $context);
	}
}
