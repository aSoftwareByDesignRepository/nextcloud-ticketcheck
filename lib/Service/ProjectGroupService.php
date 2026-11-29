<?php

declare(strict_types=1);

/**
 * Project ↔ group link management (spec: project-group-membership-2026-11-29).
 *
 * Management-plane CRUD for hd_proj_groups. All mutations serialize on the
 * SAME workflow lock as project-member writes (projectMembersLockKey) so
 * member and link operations can never interleave (FM-06).
 *
 * Semantics: link POST is an idempotent upsert — an existing
 * (project_id, group_id) pair returns the stored row, never an error.
 * Reserved groups and unknown gids are rejected before the limit check so
 * the 422 vocabulary stays precise.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\DbQueryGuard;
use OCA\Ticketcheck\Db\ProjectGroup;
use OCA\Ticketcheck\Db\ProjectGroupMapper;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ProjectGroupService
{
	private const GROUP_HELPDESK_CUSTOMERS = 'helpdesk_customers';
	private const ROLE_ADMIN = 'Admin';
	private const ROLE_AGENT = 'Agent';
	private const ROLE_SUPPORT = 'Support User';
	private const VALID_ROLES = [self::ROLE_ADMIN, self::ROLE_AGENT, self::ROLE_SUPPORT];

	/** Links per project (mirrors PermissionService::REQUESTER_GROUPS_LIMIT). */
	public const MAX_LINKS_PER_PROJECT = 50;

	/**
	 * Groups that may never be linked (NN-04): linking them would amplify
	 * app-wide scope into per-project grants — the member plane must stay
	 * a narrower grant than the group itself. 'admin' is the NC built-in.
	 */
	private const RESERVED_GROUP_IDS = [
		'admin',
		'helpdesk_admins',
		'helpdesk_agents',
		'helpdesk_customers',
	];

	private IDBConnection $db;
	private IGroupManager $groupManager;
	private IUserSession $userSession;
	private PermissionService $permissionService;
	private TicketWorkflowLock $workflowLock;
	private ProjectGroupMapper $groupMapper;
	private EffectiveProjectRoleResolver $roleResolver;
	private ?LoggerInterface $logger;

	public function __construct(
		IDBConnection $db,
		IGroupManager $groupManager,
		IUserSession $userSession,
		PermissionService $permissionService,
		TicketWorkflowLock $workflowLock,
		ProjectGroupMapper $groupMapper,
		EffectiveProjectRoleResolver $roleResolver,
		?LoggerInterface $logger = null
	) {
		$this->db = $db;
		$this->groupManager = $groupManager;
		$this->userSession = $userSession;
		$this->permissionService = $permissionService;
		$this->workflowLock = $workflowLock;
		$this->groupMapper = $groupMapper;
		$this->roleResolver = $roleResolver;
		$this->logger = $logger;
	}

	/**
	 * Gids an admin must never link (NN-04). Exposed for unit tests/UI.
	 *
	 * @return list<string>
	 */
	public static function reservedGroupIds(): array
	{
		return self::RESERVED_GROUP_IDS;
	}

	/**
	 * Decorated link rows for the roster card / GET endpoint.
	 *
	 * @return list<array{id:int,project_id:int,group_id:string,role:string,added_at:mixed,added_by:string,display_name:string,member_count:?int,missing:bool}>
	 */
	public function getProjectGroupLinks(int $projectId): array
	{
		return $this->roleResolver->getProjectGroupLinks($projectId);
	}

	/**
	 * Effective member roster (direct ∪ group legs), deduped and capped.
	 *
	 * @return list<array{id:?int,user_id:string,user_name:string,user_email:string,role:string,via:string,via_group_ids:list<string>,via_group_names:list<string>}>
	 */
	public function getEffectiveMembers(int $projectId): array
	{
		return $this->roleResolver->getEffectiveMembers($projectId);
	}

	/**
	 * Search groups linkable to this project. Mirrors the settings picker
	 * payload ({id, displayName}) plus member_count for the volume hint.
	 * Already-linked and reserved groups stay visible — POST produces the
	 * precise 422 vocabulary instead of hiding candidates silently.
	 *
	 * @return list<array{id:string,displayName:string,member_count:?int}>
	 */
	public function searchGroups(string $query, int $limit = 20, int $offset = 0): array
	{
		$query = trim($query);
		if (mb_strlen($query) < 2) {
			return [];
		}
		$limit = max(1, min(50, $limit));
		$results = [];
		try {
			$groups = $this->groupManager->search($query, $limit, $offset);
		} catch (\Throwable $e) {
			$this->logWarning('group search failed; returning empty result set', $e);
			return [];
		}
		foreach ($groups as $group) {
			$gid = (string)$group->getGID();
			$displayName = (string)$group->getDisplayName();
			try {
				$memberCount = count($group->getUsers());
			} catch (\Throwable $e) {
				$memberCount = null;
			}
			$results[] = [
				'id' => $gid,
				'displayName' => $displayName !== '' ? $displayName : $gid,
				'member_count' => $memberCount,
			];
		}
		return $results;
	}

	/**
	 * Link a Nextcloud group to a project (idempotent upsert).
	 *
	 * @return array{id:int,project_id:int,group_id:string,role:string,added_at:mixed,added_by:string}
	 * @throws \Exception on validation/gate failures (message drives the
	 *         controller's error-code mapping)
	 */
	public function linkGroup(int $projectId, string $groupId, string $role = 'Support User'): array
	{
		$groupId = trim($groupId);
		$role = $this->normalizeRole($role);
		$this->assertLinkableGroupId($groupId);

		return $this->workflowLock->withExclusiveKey(
			$this->projectMembersLockKey($projectId),
			function () use ($projectId, $groupId, $role): array {
				$this->assertProjectExists($projectId);
				$this->assertActorMayChangeLink($projectId, $role, $role);
				$this->assertGroupExists($groupId);

				$existing = $this->groupMapper->findLink($projectId, $groupId);
				if ($existing !== null) {
					return $this->linkRow($existing);
				}

				if ($this->groupMapper->countByProjectId($projectId) >= self::MAX_LINKS_PER_PROJECT) {
					throw new \Exception('Group link limit reached');
				}

				$actor = $this->userSession->getUser();
				if ($actor === null) {
					throw new \Exception('User not authenticated');
				}

				$link = new ProjectGroup();
				$link->setProjectId($projectId);
				$link->setGroupId($groupId);
				$link->setRole($role);
				$link->setAddedAt(new \DateTime());
				$link->setAddedBy((string)$actor->getUID());

				try {
					$link = $this->groupMapper->insert($link);
				} catch (DbException $e) {
					// Lost the same-request race inside the lock: another
					// transaction committed the pair first — return it (NN-09).
					if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
						$existing = $this->groupMapper->findLink($projectId, $groupId);
						if ($existing !== null) {
							return $this->linkRow($existing);
						}
					}
					throw $e;
				}

				$this->roleResolver->invalidateProjectLinks($projectId);
				$this->roleResolver->invalidateRoleMaps();
				return $this->linkRow($link);
			},
			'Project group link'
		);
	}

	/**
	 * Remove a link. Stale links unlink cleanly (NN-06: rows are never
	 * auto-deleted — only an explicit unlink removes them).
	 *
	 * @throws \Exception
	 */
	public function unlinkGroup(int $projectId, string $groupId): bool
	{
		$groupId = trim($groupId);

		return $this->workflowLock->withExclusiveKey(
			$this->projectMembersLockKey($projectId),
			function () use ($projectId, $groupId): bool {
				$link = $this->groupMapper->findLink($projectId, $groupId);
				if ($link === null) {
					throw new \Exception('Group link not found');
				}
				$this->assertActorMayChangeLink($projectId, (string)$link->getRole(), null);

				$this->groupMapper->deleteByProjectAndGroup($projectId, $groupId);
				$this->roleResolver->invalidateProjectLinks($projectId);
				$this->roleResolver->invalidateRoleMaps();
				return true;
			},
			'Project group unlink'
		);
	}

	/**
	 * Change a link's role. Rank-gated against BOTH the current and the
	 * target role (mirrors assertActorMayChangeRole in the member plane).
	 *
	 * @return array{id:int,project_id:int,group_id:string,role:string,added_at:mixed,added_by:string}
	 * @throws \Exception
	 */
	public function updateLinkRole(int $projectId, string $groupId, string $newRole): array
	{
		$groupId = trim($groupId);
		$newRole = $this->normalizeRole($newRole);

		return $this->workflowLock->withExclusiveKey(
			$this->projectMembersLockKey($projectId),
			function () use ($projectId, $groupId, $newRole): array {
				$link = $this->groupMapper->findLink($projectId, $groupId);
				if ($link === null) {
					throw new \Exception('Group link not found');
				}
				$currentRole = (string)$link->getRole();
				$this->assertActorMayChangeLink($projectId, $currentRole, $newRole);

				if ($currentRole === $newRole) {
					return $this->linkRow($link);
				}

				$link->setRole($newRole);
				$this->groupMapper->update($link);
				$this->roleResolver->invalidateProjectLinks($projectId);
				$this->roleResolver->invalidateRoleMaps();
				return $this->linkRow($link);
			},
			'Project group role change'
		);
	}

	/**
	 * @return array{id:int,project_id:int,group_id:string,role:string,added_at:mixed,added_by:string}
	 */
	private function linkRow(ProjectGroup $link): array
	{
		$addedAt = $link->getAddedAt();
		return [
			'id' => (int)$link->getId(),
			'project_id' => (int)$link->getProjectId(),
			'group_id' => (string)$link->getGroupId(),
			'role' => (string)$link->getRole(),
			'added_at' => $addedAt instanceof \DateTimeInterface
				? $addedAt->format(\DateTimeInterface::ATOM)
				: null,
			'added_by' => (string)$link->getAddedBy(),
		];
	}

	private function normalizeRole(string $role): string
	{
		$role = trim($role);
		if (!in_array($role, self::VALID_ROLES, true)) {
			throw new \Exception('Invalid role. Must be: Admin, Agent, or Support User');
		}
		return $role;
	}

	/**
	 * gid sanity + reserved-set rejection — runs BEFORE the lock so junk
	 * gids never serialize against real writes.
	 */
	private function assertLinkableGroupId(string $groupId): void
	{
		if ($groupId === '' || strlen($groupId) > 64 || str_contains($groupId, "\0")) {
			throw new \Exception('Invalid group id');
		}
		if (in_array($groupId, self::RESERVED_GROUP_IDS, true)) {
			throw new \Exception('Group is reserved and cannot be linked');
		}
	}

	private function assertGroupExists(string $groupId): void
	{
		try {
			$group = $this->groupManager->get($groupId);
		} catch (\Throwable $e) {
			// Backend hiccup must not mint a link for an unverifiable gid.
			$this->logWarning('group backend failed while linking; rejecting', $e);
			throw new \Exception('Group not found');
		}
		if ($group === null) {
			throw new \Exception('Group not found');
		}
	}

	private function assertProjectExists(int $projectId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('helpdesk_projects')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false || $row === null) {
			throw new \Exception('Project not found');
		}
	}

	/**
	 * Mirrors the member-plane rank gate: actor must be an app admin or a
	 * project Admin whose rank covers BOTH the link's current role and the
	 * requested role. Effective roles count — a group-derived Admin may
	 * manage links (spec §9.5 "Group-derived Admin").
	 */
	private function assertActorMayChangeLink(int $projectId, string $currentRole, ?string $targetRole): void
	{
		$actor = $this->userSession->getUser();
		if ($actor === null) {
			throw new \Exception('User not authenticated');
		}
		$actorId = (string)$actor->getUID();

		if ($this->permissionService->isGuest()) {
			throw new \Exception('Access denied');
		}

		if ($this->permissionService->isAppAdmin($actorId)) {
			return;
		}

		if (!$this->permissionService->canManageProjectMembers($projectId)) {
			throw new \Exception('Access denied');
		}

		$actorRole = $this->permissionService->getUserProjectRole($projectId, $actorId);
		if ($actorRole === self::ROLE_ADMIN) {
			if (EffectiveProjectRoleResolver::roleRank($currentRole) > EffectiveProjectRoleResolver::roleRank($actorRole)
				|| ($targetRole !== null && EffectiveProjectRoleResolver::roleRank($targetRole) > EffectiveProjectRoleResolver::roleRank($actorRole))) {
				throw new \Exception('Cannot change a group link with a higher role');
			}
			return;
		}

		throw new \Exception('Only project or app administrators can change group links');
	}

	private function projectMembersLockKey(int $projectId): string
	{
		return 'ticketcheck_proj_members_' . $projectId;
	}

	private function logWarning(string $message, \Throwable $e): void
	{
		try {
			$this->logger?->warning('[project-groups] ' . $message, ['exception' => $e]);
		} catch (\Throwable $ignored) {
		}
	}
}
