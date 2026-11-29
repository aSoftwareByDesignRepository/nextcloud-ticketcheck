<?php

declare(strict_types=1);

/**
 * Mapper for hd_proj_groups (project ↔ group links).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<ProjectGroup>
 */
class ProjectGroupMapper extends QBMapper
{
	public const TABLE_NAME = 'hd_proj_groups';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE_NAME, ProjectGroup::class);
	}

	/**
	 * @return ProjectGroup[]
	 */
	public function findByProjectId(int $projectId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('group_id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findLink(int $projectId, string $groupId): ?ProjectGroup
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));
		try {
			return $this->findEntity($qb);
		} catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
			return null;
		}
	}

	public function hasLink(int $projectId, string $groupId): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('1'))
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));
		$result = $qb->executeQuery();
		$exists = $result->fetchOne() !== false;
		$result->closeCursor();
		return $exists;
	}

	public function countByProjectId(int $projectId): int
	{
		if ($projectId <= 0) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('COUNT(*)'))
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	public function deleteByProjectAndGroup(int $projectId, string $groupId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));
		return $qb->executeStatement();
	}

	/**
	 * Cascade used by project deletion (no DB-level FK by design).
	 */
	public function deleteByProjectId(int $projectId): int
	{
		if ($projectId <= 0) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/**
	 * Bulk map for effective-role resolution: every link row whose group_id
	 * is in the given set. One indexed query regardless of link count.
	 *
	 * @param string[] $groupIds
	 * @return ProjectGroup[]
	 */
	public function findByGroupIds(array $groupIds): array
	{
		$gids = array_values(array_unique(array_filter(
			array_map('strval', $groupIds),
			static fn (string $g): bool => $g !== ''
		)));
		if ($gids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('group_id', $qb->createNamedParameter($gids, IQueryBuilder::PARAM_STR_ARRAY)));
		return $this->findEntities($qb);
	}
}
