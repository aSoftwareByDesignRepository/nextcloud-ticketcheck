<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @template-extends QBMapper<TcRateBucket> */
class TcRateBucketMapper extends QBMapper
{
	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, 'tc_rate_bucket', TcRateBucket::class);
	}

	public function insertBucket(string $bucket, int $windowStart): void
	{
		$row = new TcRateBucket();
		$row->setBucket($bucket);
		$row->setWindowStart($windowStart);
		$row->setCnt(1);
		$this->insert($row);
	}


	/**
	 * Portable atomic fixed-window increment. The row is locked before incrementing;
	 * the first-insert unique race retries once and converges on the winner row.
	 */
	public function incrementAndGet(string $bucket, int $windowStart): int
	{
		for ($attempt = 0; $attempt < 2; $attempt++) {
			$this->db->beginTransaction();
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->select('cnt')
					->from($this->getTableName())
					->where($qb->expr()->eq('bucket', $qb->createNamedParameter($bucket)))
					->andWhere($qb->expr()->eq('window_start', $qb->createNamedParameter($windowStart, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
					->forUpdate()
					->setMaxResults(1);
				$row = $qb->executeQuery()->fetch();
				if ($row === false) {
					$this->insertBucket($bucket, $windowStart);
					$this->db->commit();
					return 1;
				}

				$count = (int)$row['cnt'] + 1;
				$upd = $this->db->getQueryBuilder();
				$upd->update($this->getTableName())
					->set('cnt', $upd->createNamedParameter($count, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
					->where($upd->expr()->eq('bucket', $upd->createNamedParameter($bucket)))
					->andWhere($upd->expr()->eq('window_start', $upd->createNamedParameter($windowStart, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
				$upd->executeStatement();
				$this->db->commit();
				return $count;
			} catch (\OCP\DB\Exception $e) {
				$this->db->rollBack();
				if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION && $attempt === 0) {
					continue;
				}
				throw $e;
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		}
		throw new \RuntimeException('rate bucket increment did not converge');
	}

	public function increment(string $bucket, int $windowStart): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('cnt', $qb->createFunction('cnt + 1'))
			->where($qb->expr()->eq('bucket', $qb->createNamedParameter($bucket)))
			->andWhere($qb->expr()->eq('window_start', $qb->createNamedParameter($windowStart, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function count(string $bucket, int $windowStart): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('cnt')
			->from($this->getTableName())
			->where($qb->expr()->eq('bucket', $qb->createNamedParameter($bucket)))
			->andWhere($qb->expr()->eq('window_start', $qb->createNamedParameter($windowStart, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		return $row === false ? 0 : (int)$row['cnt'];
	}

	public function purgeOlderThan(int $windowStart): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('window_start', $qb->createNamedParameter($windowStart, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
