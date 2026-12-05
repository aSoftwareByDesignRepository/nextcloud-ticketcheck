<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TcTimeCaptureSegments> */
class TcTimeCaptureSegmentMapper extends QBMapper
{
    public function __construct(IDBConnection $db)
    {
        parent::__construct($db, TcTimeCaptureSegments::TABLE_NAME, TcTimeCaptureSegments::class);
    }

    /** @return TcTimeCaptureSegments[] */
    public function findByCaptureId(int $captureId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('capture_id', $qb->createNamedParameter($captureId, IQueryBuilder::PARAM_INT)))
            ->orderBy('started_at', 'ASC')
            ->addOrderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    public function findOpenByCaptureId(int $captureId): ?TcTimeCaptureSegments
    {
        $rows = $this->findOpenRowsByCaptureIds([$captureId]);
        return $rows[$captureId] ?? null;
    }

    /**
     * @param int[] $captureIds
     * @return array<int,TcTimeCaptureSegments> keyed by capture id
     */
    public function findOpenRowsByCaptureIds(array $captureIds): array
    {
        $captureIds = array_values(array_unique(array_filter(array_map('intval', $captureIds), static fn(int $id): bool => $id > 0)));
        if ($captureIds === []) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->in('capture_id', $qb->createNamedParameter($captureIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->isNull('ended_at'))
            ->orderBy('capture_id', 'ASC')
            ->addOrderBy('id', 'ASC');
        $out = [];
        foreach ($this->findEntities($qb) as $segment) {
            // Corrupt multi-open rows collapse to the first row; closeSegments picks up every row by capture.
            $out[(int)$segment->getCaptureId()] ??= $segment;
        }
        return $out;
    }

    public function countOpenByCaptureId(int $captureId): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->selectAlias($qb->func()->count('id'), 'cnt')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('capture_id', $qb->createNamedParameter($captureId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNull('ended_at'));
        $row = $qb->executeQuery()->fetch();
        return $row === false ? 0 : (int)$row['cnt'];
    }

    /** Close every open segment for a capture; returns affected rows. */
    public function closeOpenSegments(int $captureId, string $endedAt): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('ended_at', $qb->createNamedParameter($endedAt))
            ->where($qb->expr()->eq('capture_id', $qb->createNamedParameter($captureId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNull('ended_at'));
        return $qb->executeStatement();
    }

    public function deleteByCaptureId(int $captureId): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('capture_id', $qb->createNamedParameter($captureId, IQueryBuilder::PARAM_INT)));
        return $qb->executeStatement();
    }
}
