<?php

declare(strict_types=1);

/**
 * Mapper for hd_req_templates (per-project requester presets).
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<RequestTemplate>
 */
class RequestTemplateMapper extends QBMapper
{
	public const TABLE_NAME = 'hd_req_templates';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE_NAME, RequestTemplate::class);
	}

	/**
	 * @return RequestTemplate[]
	 */
	public function findByProject(int $projectId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('sort_order', 'ASC')
			->addOrderBy('name', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @return RequestTemplate[]
	 */
	public function findActiveByProject(int $projectId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('sort_order', 'ASC')
			->addOrderBy('name', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Batch active load for the submittable-project delivery path.
	 *
	 * Fetched PER PROJECT in input order (audit SF4): a single global
	 * LIMIT in (project_id, sort_order, name) order starves projects
	 * the service would serve first (fetch order != input order) and
	 * wastes slots on rows past the service's per-project byte-budget
	 * break. Per-project fetches are tightly bounded by reality — the
	 * write path caps every project at 25 templates — and defensively
	 * by MAX_DELIVERED + 1 rows per project.
	 *
	 * @param int[] $projectIds
	 * @return RequestTemplate[] rows grouped in input project order
	 */
	public function findActiveByProjectIds(array $projectIds): array
	{
		$ids = $this->normalizeIds($projectIds);
		if ($ids === []) {
			return [];
		}
		$out = [];
		foreach ($ids as $projectId) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
				->orderBy('sort_order', 'ASC')
				->addOrderBy('name', 'ASC');
			// Service delivery keeps at most MAX_DELIVERED (50) rows in
			// total and inspects at most one extra breaker row per
			// project, so 51 rows per project always suffice.
			$qb->setMaxResults(51);
			foreach ($this->findEntities($qb) as $entity) {
				$out[] = $entity;
			}
		}
		return $out;
	}

	/**
	 * Active rows for one project, bounded (SF-3 lazy delivery): the
	 * service fetches project-by-project in input order and stops once
	 * the cumulative row/byte budget is reached, instead of loading
	 * 51×N rows upfront.
	 *
	 * @return RequestTemplate[]
	 */
	public function findActiveByProjectLimited(int $projectId, int $limit): array
	{
		if ($projectId <= 0 || $limit <= 0) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('sort_order', 'ASC')
			->addOrderBy('name', 'ASC');
		$qb->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findByProjectAndName(int $projectId, string $name): ?RequestTemplate
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('name', $qb->createNamedParameter($name)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findInProject(int $projectId, int $templateId): ?RequestTemplate
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function countByProject(int $projectId): int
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

	/**
	 * Cascade used by project deletion (no DB-level FK by design).
	 */
	public function deleteByProject(int $projectId): int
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
	 * @param int[] $projectIds
	 * @return int[]
	 */
	private function normalizeIds(array $projectIds): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $projectIds),
			static fn (int $id): bool => $id > 0
		)));
	}
}
