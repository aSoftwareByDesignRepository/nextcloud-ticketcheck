<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** DB-backed fixed-window rate buckets for companion time-capture mutations. */
final class Version4229Date202612040004 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('tc_rate_bucket')) {
			$t = $schema->createTable('tc_rate_bucket');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('bucket', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('window_start', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('cnt', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id'], 'tc_rate_pk');
			$t->addUniqueIndex(['bucket', 'window_start'], 'tc_rate_uq');
			$t->addIndex(['window_start'], 'tc_rate_win_idx');
			return $schema;
		}
		return null;
	}
}
