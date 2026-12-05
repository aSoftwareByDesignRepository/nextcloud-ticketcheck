<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TcTimeCaptures> */
class TcTimeCaptureMapper extends QBMapper
{
    public function __construct(IDBConnection $db)
    {
        parent::__construct($db, TcTimeCaptures::TABLE_NAME, TcTimeCaptures::class);
    }

    public function findById(int $id): ?TcTimeCaptures
    {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from($this->getTableName())
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
            return $this->findEntity($qb);
        } catch (DoesNotExistException|\OCP\AppFramework\Db\MultipleObjectsReturnedException) {
            return null;
        }
    }

    public function findByUuid(string $uuid): ?TcTimeCaptures
    {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from($this->getTableName())
                ->where($qb->expr()->eq('uuid', $qb->createNamedParameter($uuid)));
            return $this->findEntity($qb);
        } catch (DoesNotExistException|\OCP\AppFramework\Db\MultipleObjectsReturnedException) {
            return null;
        }
    }

    /** @return TcTimeCaptures[] */
    public function findByTicket(int $ticketId, int $limit = 50, int $offset = 0): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($ticketId, IQueryBuilder::PARAM_INT)))
            ->orderBy('created_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);
        return $this->findEntities($qb);
    }

    /** @return TcTimeCaptures[] */
    public function findRunningByUser(string $userId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(TcTimeCaptures::STATE_RUNNING)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /** @return TcTimeCaptures[] */
    public function findDueForSync(int $limit, string $now): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->in('sync_state', $qb->createNamedParameter([TcTimeCaptures::SYNC_PENDING], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('sync_next_at'),
                $qb->expr()->lte('sync_next_at', $qb->createNamedParameter($now))
            ))
            ->orderBy('id', 'ASC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    /** Most recently updated linked rows for bounded lazy/nightly reconciliation. @return TcTimeCaptures[] */
    public function findLinkedForReconciliation(int $limit = 500): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->isNotNull('pc_time_entry_id'))
            ->andWhere($qb->expr()->in('sync_state', $qb->createNamedParameter([TcTimeCaptures::SYNC_SYNCED, TcTimeCaptures::SYNC_BLOCKED], IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('updated_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults(max(1, min(500, $limit)));
        return $this->findEntities($qb);
    }

    /** @return TcTimeCaptures[] */
    public function findLocalOnlyStoppedOlderThan(string $before, int $limit = 200): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('sync_state', $qb->createNamedParameter(TcTimeCaptures::SYNC_NONE)))
            ->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(TcTimeCaptures::STATE_STOPPED)))
            ->andWhere($qb->expr()->lt('updated_at', $qb->createNamedParameter($before)))
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    /** Guarded update: state/updated_at predicates make optimistic concurrency fail closed. */
    public function updateGuarded(TcTimeCaptures $capture, string $expectedState, string $expectedUpdatedAt): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('state', $qb->createNamedParameter($capture->getState()))
            ->set('started_at', $qb->createNamedParameter($capture->getStartedAt()))
            ->set('accumulated_seconds', $qb->createNamedParameter($capture->getAccumulatedSeconds(), IQueryBuilder::PARAM_INT))
            ->set('stopped_at', $qb->createNamedParameter($capture->getStoppedAt()))
            ->set('work_date', $qb->createNamedParameter($capture->getWorkDate()))
            ->set('duration_minutes', $qb->createNamedParameter($capture->getDurationMinutes(), IQueryBuilder::PARAM_INT))
            ->set('description', $qb->createNamedParameter($capture->getDescription()))
            ->set('pc_project_id', $qb->createNamedParameter($capture->getPcProjectId(), IQueryBuilder::PARAM_INT))
            ->set('pc_time_entry_id', $qb->createNamedParameter($capture->getPcTimeEntryId(), IQueryBuilder::PARAM_INT))
            ->set('sync_state', $qb->createNamedParameter($capture->getSyncState()))
            ->set('sync_error', $qb->createNamedParameter($capture->getSyncError()))
            ->set('sync_attempts', $qb->createNamedParameter($capture->getSyncAttempts(), IQueryBuilder::PARAM_INT))
            ->set('sync_next_at', $qb->createNamedParameter($capture->getSyncNextAt()))
            ->set('updated_at', $qb->createNamedParameter($capture->getUpdatedAt()))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($capture->getId(), IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($expectedState)))
            ->andWhere($qb->expr()->eq('updated_at', $qb->createNamedParameter($expectedUpdatedAt)));
        return $qb->executeStatement();
    }

    public function updateSyncFieldsGuarded(int $id, string $expectedUpdatedAt, array $fields): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName());
        foreach (['pc_project_id' => IQueryBuilder::PARAM_INT, 'pc_time_entry_id' => IQueryBuilder::PARAM_INT, 'sync_attempts' => IQueryBuilder::PARAM_INT] as $field => $type) {
            if (array_key_exists($field, $fields)) {
                $qb->set($field, $qb->createNamedParameter($fields[$field], $type));
                unset($fields[$field]);
            }
        }
        foreach (['sync_state', 'sync_error', 'sync_next_at', 'updated_at'] as $field) {
            if (array_key_exists($field, $fields)) {
                $qb->set($field, $qb->createNamedParameter($fields[$field]));
                unset($fields[$field]);
            }
        }
        if ($fields !== []) {
            throw new \InvalidArgumentException('Unsupported capture sync fields: ' . implode(',', array_keys($fields)));
        }
        $qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('updated_at', $qb->createNamedParameter($expectedUpdatedAt)));
        return $qb->executeStatement();
    }

    /** Only local stopped captures may be tombstoned; syncable rows are never hard deleted. */
    public function deleteLocalStoppedGuarded(int $id, string $expectedUpdatedAt): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('state', $qb->createNamedParameter(TcTimeCaptures::STATE_STOPPED)))
            ->andWhere($qb->expr()->eq('sync_state', $qb->createNamedParameter(TcTimeCaptures::SYNC_NONE)))
            ->andWhere($qb->expr()->isNull('pc_time_entry_id'))
            ->andWhere($qb->expr()->eq('updated_at', $qb->createNamedParameter($expectedUpdatedAt)));
        return $qb->executeStatement();
    }
    /** @return TcTimeCaptures[] */
    public function findByTicketVisible(int $ticketId, string $actorUid, bool $includeTeam, int $limit, int $offset): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($ticketId, IQueryBuilder::PARAM_INT)))
            ->orderBy('created_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);
        if (!$includeTeam) {
            $qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($actorUid)));
        }
        return $this->findEntities($qb);
    }

    /** @return TcTimeCaptures[] unfiltered same-app lifecycle rows; callers must not expose them directly. */
    public function findAllByTicket(int $ticketId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($ticketId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    public function actorHasCaptureHistory(string $actorUid): bool
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($actorUid)))
            ->setMaxResults(1);
        return $qb->executeQuery()->fetch() !== false;
    }

    public function findRunningForUser(string $actorUid): ?TcTimeCaptures
    {
        $rows = $this->findRunningByUser($actorUid);
        return $rows[0] ?? null;
    }

    /** @return array<string,int> stable sync-state counts for admin diagnostics. */
    public function countBySyncState(): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('sync_state')->selectAlias($qb->func()->count('id'), 'cnt')
            ->from($this->getTableName())
            ->groupBy('sync_state');
        $out = ['none' => 0, 'pending' => 0, 'synced' => 0, 'failed' => 0, 'blocked' => 0];
        $rows = $qb->executeQuery();
        while (($row = $rows->fetch()) !== false) {
            $out[(string)$row['sync_state']] = (int)$row['cnt'];
        }
        return $out;
    }

    /** @return TcTimeCaptures[] rows whose ProjectCheck links should be lazily reconciled. */
    public function findRecentlyActiveLinked(int $limit, string $since): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->isNotNull('pc_time_entry_id'))
            ->andWhere($qb->expr()->gte('updated_at', $qb->createNamedParameter($since)))
            ->orderBy('updated_at', 'DESC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    public function moveUnbookedToTicket(int $sourceTicketId, int $targetTicketId): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('ticket_id', $qb->createNamedParameter($targetTicketId, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($sourceTicketId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->in('state', $qb->createNamedParameter([
                TcTimeCaptures::STATE_RUNNING,
                TcTimeCaptures::STATE_PAUSED,
                TcTimeCaptures::STATE_STOPPED,
            ], IQueryBuilder::PARAM_STR_ARRAY)));
        return $qb->executeStatement();
    }

}
