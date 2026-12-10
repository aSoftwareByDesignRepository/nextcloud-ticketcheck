<?php

declare(strict_types=1);

/**
 * Per-project requester intake (spec: requester-intake-2026-12-09 FM-01).
 *
 * Adds `helpdesk_projects.requester_intake` (closed|all|groups, default
 * 'closed' so existing installs see zero behavior change) and the link
 * table `hd_proj_req_groups` (project ↔ group, intake scope only — no role
 * column, so it can never flow through the staff role resolver).
 *
 * Idempotent (hasTable/hasColumn guards); uninstall-clean via
 * UninstallDropTables. Table/index names are inline literals — this file
 * must not reference constants or helpers added to pre-existing classes in
 * the same release (upgrade-path symbol skew would stall `occ upgrade`).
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

class Version4231Date202612090000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('helpdesk_projects')) {
			$projects = $schema->getTable('helpdesk_projects');
			if (!$projects->hasColumn('requester_intake')) {
				$projects->addColumn('requester_intake', Types::STRING, [
					'notnull' => true,
					'length' => 16,
					'default' => 'closed',
				]);
				$output->info('ticketcheck: added helpdesk_projects.requester_intake');
			}
		}

		if (!$schema->hasTable('hd_proj_req_groups')) {
			$table = $schema->createTable('hd_proj_req_groups');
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
			$table->addColumn('added_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('added_by', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->setPrimaryKey(['id'], 'hd_prg_pk');
			$table->addUniqueIndex(['project_id', 'group_id'], 'hd_prg_unique');
			$table->addIndex(['project_id'], 'hd_prg_proj_idx');
			$table->addIndex(['group_id'], 'hd_prg_group_idx');
			$output->info('ticketcheck: created hd_proj_req_groups');
		}

		return $schema;
	}
}
