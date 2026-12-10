<?php

declare(strict_types=1);

/**
 * Per-project requester-intake management (spec: requester-intake-2026-12-09
 * FM-04). Management-plane CRUD for helpdesk_projects.requester_intake and
 * hd_proj_req_groups.
 *
 * Mutations serialize on the same project-members workflow lock as
 * hd_proj_groups writes. Unlike the staff link plane, a duplicate intake
 * link is NOT idempotent: it is a configuration collision the admin UI
 * surfaces as `group_link_exists` (FM-04 AC-3).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\ProjectRequesterGroup;
use OCA\Ticketcheck\Db\ProjectRequesterGroupMapper;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ProjectRequesterIntakeService
{
	/** Mode vocabulary (matches the column enum). */
	public const MODE_CLOSED = 'closed';
	public const MODE_ALL = 'all';
	public const MODE_GROUPS = 'groups';
	public const VALID_MODES = [self::MODE_CLOSED, self::MODE_ALL, self::MODE_GROUPS];

	private IGroupManager $groupManager;
	private IUserSession $userSession;
	private PermissionService $permissionService;
	private TicketWorkflowLock $workflowLock;
	private ProjectRequesterGroupMapper $linkMapper;
	private ProjectService $projectService;
	private IDBConnection $db;
	private ?LoggerInterface $logger;

	public function __construct(
		IGroupManager $groupManager,
		IUserSession $userSession,
		PermissionService $permissionService,
		TicketWorkflowLock $workflowLock,
		ProjectRequesterGroupMapper $linkMapper,
		ProjectService $projectService,
		IDBConnection $db,
		?LoggerInterface $logger = null
	) {
		$this->groupManager = $groupManager;
		$this->userSession = $userSession;
		$this->permissionService = $permissionService;
		$this->workflowLock = $workflowLock;
		$this->linkMapper = $linkMapper;
		$this->projectService = $projectService;
		$this->db = $db;
		$this->logger = $logger;
	}

	/**
	 * Current intake mode for the project (unknown values → closed).
	 */
	public function getProjectIntakeMode(int $projectId): string
	{
		$project = $this->projectService->getProject($projectId);
		if ($project === null) {
			throw new \Exception('Project not found');
		}
		$mode = strtolower(trim((string)($project['requester_intake'] ?? self::MODE_CLOSED)));
		return in_array($mode, self::VALID_MODES, true) ? $mode : self::MODE_CLOSED;
	}

	/**
	 * Set the project's intake mode.
	 *
	 * @throws \Exception 'Invalid intake mode' | 'Project not found' |
	 *         'Access denied'
	 */
	public function updateProjectIntake(int $projectId, string $mode): string
	{
		$mode = strtolower(trim($mode));
		if (!in_array($mode, self::VALID_MODES, true)) {
			throw new \Exception('Invalid intake mode');
		}

		return $this->workflowLock->withExclusiveKey(
			$this->projectMembersLockKey($projectId),
			function () use ($projectId, $mode): string {
				$this->assertProjectExists($projectId);
				$this->assertActorMayManage($projectId);

				$qb = $this->db->getQueryBuilder();
				$qb->update('helpdesk_projects')
					->set('requester_intake', $qb->createNamedParameter($mode))
					->set('updated_at', $qb->createNamedParameter(new \DateTime(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_DATE))
					->where($qb->expr()->eq('id', $qb->createNamedParameter($projectId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
				$qb->executeStatement();

				return $mode;
			},
			'Project requester intake mode'
		);
	}

	/**
	 * Decorated intake link rows for the card / GET endpoint.
	 *
	 * @return list<array{id:int,project_id:int,group_id:string,display_name:string,member_count:?int,missing:bool,added_at:mixed,added_by:string}>
	 */
	public function getRequesterGroupLinks(int $projectId): array
	{
		$rows = [];
		foreach ($this->linkMapper->findByProjectId($projectId) as $link) {
			$rows[] = $this->decorateLink($link);
		}
		return $rows;
	}

	/**
	 * Link a Nextcloud group to the project's requester intake.
	 *
	 * @return array{id:int,project_id:int,group_id:string,display_name:string,member_count:?int,missing:bool,added_at:mixed,added_by:string}
	 * @throws \Exception validation/gate failures (message drives the
	 *         controller's error-code map)
	 */
	public function linkGroup(int $projectId, string $groupId): array
	{
		$groupId = trim($groupId);
		$this->assertLinkableGroupId($groupId);

		return $this->workflowLock->withExclusiveKey(
			$this->projectMembersLockKey($projectId),
			function () use ($projectId, $groupId): array {
				$this->assertProjectExists($projectId);
				$this->assertActorMayManage($projectId);
				$this->assertGroupExists($groupId);

				if ($this->linkMapper->findLink($projectId, $groupId) !== null) {
					throw new \Exception('Group link exists');
				}
				if ($this->linkMapper->countByProjectId($projectId) >= ProjectGroupService::MAX_LINKS_PER_PROJECT) {
					throw new \Exception('Group link limit reached');
				}

				$actor = $this->userSession->getUser();
				if ($actor === null) {
					throw new \Exception('User not authenticated');
				}

				$link = new ProjectRequesterGroup();
				$link->setProjectId($projectId);
				$link->setGroupId($groupId);
				$link->setAddedAt(new \DateTime());
				$link->setAddedBy((string)$actor->getUID());

				try {
					$link = $this->linkMapper->insert($link);
				} catch (DbException $e) {
					if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
						// Lost the unique-key race: report the collision, never
						// silently return the existing row (FM-04 AC-3).
						throw new \Exception('Group link exists');
					}
					throw $e;
				}

				return $this->decorateLink($link);
			},
			'Project requester intake link'
		);
	}

	/**
	 * Remove an intake link. Missing link → 'Group link not found'.
	 *
	 * @throws \Exception
	 */
	public function unlinkGroup(int $projectId, string $groupId): bool
	{
		$groupId = trim($groupId);

		return $this->workflowLock->withExclusiveKey(
			$this->projectMembersLockKey($projectId),
			function () use ($projectId, $groupId): bool {
				$this->assertProjectExists($projectId);
				$this->assertActorMayManage($projectId);
				if ($this->linkMapper->findLink($projectId, $groupId) === null) {
					throw new \Exception('Group link not found');
				}
				$this->linkMapper->deleteByProjectAndGroup($projectId, $groupId);
				return true;
			},
			'Project requester intake unlink'
		);
	}

	/**
	 * @return array{id:int,project_id:int,group_id:string,display_name:string,member_count:?int,missing:bool,added_at:mixed,added_by:string}
	 */
	private function decorateLink(ProjectRequesterGroup $link): array
	{
		$gid = (string)$link->getGroupId();
		$displayName = $gid;
		$memberCount = null;
		$missing = false;
		try {
			$group = $this->groupManager->get($gid);
			if ($group === null) {
				$missing = true;
			} else {
				$displayName = (string)$group->getDisplayName();
				if ($displayName === '') {
					$displayName = $gid;
				}
				$memberCount = count($group->getUsers());
			}
		} catch (\Throwable $e) {
			$missing = true;
			$this->logWarning('group lookup failed while decorating intake link', $e);
		}

		$addedAt = $link->getAddedAt();
		return [
			'id' => (int)$link->getId(),
			'project_id' => (int)$link->getProjectId(),
			'group_id' => $gid,
			'display_name' => $displayName,
			'member_count' => $memberCount,
			'missing' => $missing,
			'added_at' => $addedAt instanceof \DateTimeInterface
				? $addedAt->format(\DateTimeInterface::ATOM)
				: null,
			'added_by' => (string)$link->getAddedBy(),
		];
	}

	/**
	 * gid sanity + reserved-set rejection — runs before the lock so junk
	 * gids never serialize against real writes. helpdesk_requesters stays
	 * linkable (D-05).
	 */
	private function assertLinkableGroupId(string $groupId): void
	{
		if ($groupId === '' || strlen($groupId) > 64 || str_contains($groupId, "\0")) {
			throw new \Exception('Invalid group id');
		}
		if (in_array($groupId, ProjectGroupService::reservedGroupIds(), true)) {
			throw new \Exception('Group is reserved and cannot be linked');
		}
	}

	private function assertGroupExists(string $groupId): void
	{
		try {
			$group = $this->groupManager->get($groupId);
		} catch (\Throwable $e) {
			$this->logWarning('group backend failed while linking intake group; rejecting', $e);
			throw new \Exception('Group not found');
		}
		if ($group === null) {
			throw new \Exception('Group not found');
		}
	}

	private function assertProjectExists(int $projectId): void
	{
		if ($this->projectService->getProject($projectId) === null) {
			throw new \Exception('Project not found');
		}
	}

	private function assertActorMayManage(int $projectId): void
	{
		$actor = $this->userSession->getUser();
		if ($actor === null) {
			throw new \Exception('User not authenticated');
		}
		if ($this->permissionService->isGuest()) {
			throw new \Exception('Access denied');
		}
		if (!$this->permissionService->canManageProjectMembers($projectId)) {
			throw new \Exception('Access denied');
		}
	}

	private function projectMembersLockKey(int $projectId): string
	{
		return 'ticketcheck_proj_members_' . $projectId;
	}

	private function logWarning(string $message, \Throwable $e): void
	{
		try {
			$this->logger?->warning('[project-intake] ' . $message, ['exception' => $e]);
		} catch (\Throwable $ignored) {
		}
	}
}
