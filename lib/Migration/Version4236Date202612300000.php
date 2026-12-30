<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Issue #39 repair: instances could have helpdesk_ticket_statuses created
 * but never seeded (or left with custom rows only). The service read overlay
 * already keeps the four builtins visible; this backfill restores the
 * registry invariant in the database itself so count/find/export paths see
 * the same rows.
 *
 * Insert-only and idempotent: each builtin is inserted only when its
 * status_key is absent. Existing rows (including admin customizations) are
 * never updated or deleted. Columns mirror Version4230Date202612040005.
 */
class Version4236Date202612300000 extends SimpleMigrationStep
{
	private const TABLE = 'helpdesk_ticket_statuses';

	/** @var list<array{status_key:string,position:int,state_class:string}> */
	private const BUILTINS = [
		['status_key' => 'new', 'position' => 0, 'state_class' => 'open'],
		['status_key' => 'in_progress', 'position' => 1, 'state_class' => 'open'],
		['status_key' => 'waiting', 'position' => 2, 'state_class' => 'waiting'],
		['status_key' => 'done', 'position' => 3, 'state_class' => 'closed'],
	];

	public function __construct(private readonly IDBConnection $connection)
	{
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		$now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
		foreach (self::BUILTINS as $builtin) {
			try {
				$qb = $this->connection->getQueryBuilder();
				$qb->select($qb->func()->count('id'))
					->from(self::TABLE)
					->where($qb->expr()->eq('status_key', $qb->createNamedParameter($builtin['status_key'])));
				$exists = (int)$qb->executeQuery()->fetchOne() > 0;
				if ($exists) {
					continue;
				}

				$insert = $this->connection->getQueryBuilder();
				$insert->insert(self::TABLE)
					->values([
						'status_key' => $insert->createNamedParameter($builtin['status_key']),
						'labels' => $insert->createNamedParameter(null),
						'position' => $insert->createNamedParameter($builtin['position'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
						'state_class' => $insert->createNamedParameter($builtin['state_class']),
						'builtin' => $insert->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
						'is_enabled' => $insert->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
						'created_at' => $insert->createNamedParameter($now),
						'updated_at' => $insert->createNamedParameter($now),
					]);
				$insert->executeStatement();
				$output->info('ticketcheck: backfilled builtin status ' . $builtin['status_key']);
			} catch (\Throwable $e) {
				// Best-effort: a concurrent seeder won the unique index, or
				// the table is unavailable. Re-running the migration/repair
				// retries; never fail the whole upgrade over seed data.
				$output->info('ticketcheck: builtin status backfill skipped for ' . $builtin['status_key'] . ' (' . $e::class . ')');
			}
		}
	}
}
