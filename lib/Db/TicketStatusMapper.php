<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TicketStatus> */
class TicketStatusMapper extends QBMapper
{
	public const TABLE = 'helpdesk_ticket_statuses';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, TicketStatus::class);
	}

	/** @return TicketStatus[] */
	public function findAll(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('position', 'ASC')
			->addOrderBy('status_key', 'ASC');
		return $this->findEntities($qb);
	}

	/** @throws DoesNotExistException */
	public function findByKey(string $statusKey): TicketStatus
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status_key', $qb->createNamedParameter($statusKey)));
		return $this->findEntity($qb);
	}

	public function keyExists(string $statusKey): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName())
			->where($qb->expr()->eq('status_key', $qb->createNamedParameter($statusKey)));
		return (int)$qb->executeQuery()->fetchOne() > 0;
	}

	public function countAll(): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->getTableName());
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @return array<string, int> statusKey => ticket count (only keys with >0) */
	public function countTicketsGrouped(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->selectAlias($qb->func()->count('id'), 'cnt')
			->from('helpdesk_tickets')
			->groupBy('status');
		$out = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$out[(string)$row['status']] = (int)$row['cnt'];
		}
		$result->closeCursor();
		return $out;
	}
}
