<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TcTicketPcProject> */
class TcTicketPcProjectMapper extends QBMapper
{
    public function __construct(IDBConnection $db)
    {
        parent::__construct($db, TcTicketPcProject::TABLE_NAME, TcTicketPcProject::class);
    }

    public function findByTicketId(int $ticketId): ?TcTicketPcProject
    {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from($this->getTableName())
                ->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($ticketId, IQueryBuilder::PARAM_INT)));
            return $this->findEntity($qb);
        } catch (DoesNotExistException|MultipleObjectsReturnedException) {
            return null;
        }
    }

    public function deleteByTicketId(int $ticketId): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($ticketId, IQueryBuilder::PARAM_INT)));
        return $qb->executeStatement();
    }
}
