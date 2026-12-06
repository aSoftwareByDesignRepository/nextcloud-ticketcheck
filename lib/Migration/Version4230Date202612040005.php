<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * FM-01: dynamic ticket status registry.
 * Inline builtin keys only (upgrade-symbol-skew rule).
 */
class Version4230Date202612040005 extends SimpleMigrationStep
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

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable(self::TABLE)) {
			$table = $schema->createTable(self::TABLE);
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('status_key', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('labels', Types::TEXT, ['notnull' => false, 'default' => null]);
			$table->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('state_class', Types::STRING, ['notnull' => true, 'length' => 16]);
			// notnull=false for Oracle (project convention)
			$table->addColumn('builtin', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$table->addColumn('is_enabled', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$table->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$table->setPrimaryKey(['id'], 'hts_pk');
			$table->addUniqueIndex(['status_key'], 'hts_key_uq');
			$table->addIndex(['position', 'status_key'], 'hts_pos_idx');
			$output->info('ticketcheck: created ' . self::TABLE);
		} else {
			$output->info('ticketcheck: ' . self::TABLE . ' already exists');
		}

		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		$now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
		foreach (self::BUILTINS as $builtin) {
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
			try {
				$insert->executeStatement();
				$output->info('ticketcheck: seeded builtin status ' . $builtin['status_key']);
			} catch (\Throwable $e) {
				// best-effort: unique race or concurrent seeder; the row-level existence precheck makes seeding idempotent.
				$output->info('ticketcheck: builtin status seed skipped for ' . $builtin['status_key'] . ' (' . $e::class . ')');
			}
		}
	}
}
