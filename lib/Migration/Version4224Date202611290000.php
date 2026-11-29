<?php

declare(strict_types=1);

/**
 * Project group membership (spec: project-group-membership-2026-11-29 §9.1).
 *
 * Creates hd_proj_groups — one row per project ↔ Nextcloud-group link.
 * The unique (project_id, group_id) key is the idempotency anchor for
 * concurrent link POSTs; the group_id index feeds the per-request bulk
 * map used by the effective-role resolver.
 *
 * Idempotent (hasTable guard); uninstall-clean via UninstallDropTables.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version4224Date202611290000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('hd_proj_groups')) {
			$table = $schema->createTable('hd_proj_groups');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('project_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('group_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('role', Types::STRING, [
				'notnull' => true,
				'length' => 50,
				'default' => 'Support User',
			]);
			$table->addColumn('added_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('added_by', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->setPrimaryKey(['id'], 'hd_pg_pk');
			$table->addUniqueIndex(['project_id', 'group_id'], 'hd_pg_unique');
			$table->addIndex(['project_id'], 'hd_pg_proj_idx');
			$table->addIndex(['group_id'], 'hd_pg_group_idx');
			$output->info('ticketcheck: created hd_proj_groups');
		}

		return $schema;
	}
}
