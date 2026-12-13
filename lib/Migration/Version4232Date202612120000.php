<?php

declare(strict_types=1);

/**
 * Per-project request templates (spec: request-templates-2026-12-12 FM-01).
 *
 * Adds `hd_req_templates`: admin-authored, project-scoped requester
 * presets used for client-side prefill of the portal create form.
 *
 * Idempotent (hasTable guard); uninstall-clean via UninstallDropTables.
 * Table/index names are inline literals — this file must not reference
 * constants or helpers added to pre-existing classes in the same release
 * (upgrade-path symbol skew would stall `occ upgrade`).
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

class Version4232Date202612120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('hd_req_templates')) {
			$table = $schema->createTable('hd_req_templates');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('project_id', Types::BIGINT, [
				'notnull' => true,
			]);
			$table->addColumn('name', Types::STRING, [
				'notnull' => true,
				'length' => 100,
			]);
			$table->addColumn('hint', Types::STRING, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('subject', Types::STRING, [
				'notnull' => false,
				'length' => 255,
			]);
			$table->addColumn('body', Types::TEXT, [
				'notnull' => false,
				// 64 KiB cap (FM-03): explicit length picks MEDIUMTEXT
				// on MySQL DBALs that would otherwise emit TEXT (65535).
				'length' => 65536,
			]);
			$table->addColumn('category_key', Types::STRING, [
				'notnull' => false,
				'length' => 100,
			]);
			$table->addColumn('priority', Types::STRING, [
				'notnull' => false,
				'length' => 16,
			]);
			$table->addColumn('sort_order', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->addColumn('is_active', Types::INTEGER, [
				'notnull' => true,
				'length' => 1,
				'default' => 1,
			]);
			$table->addColumn('created_by', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('updated_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id'], 'hd_rqt_pk');
			$table->addUniqueIndex(['project_id', 'name'], 'hd_rqt_unique');
			$table->addIndex(['project_id'], 'hd_rqt_proj_idx');
			$output->info('ticketcheck: created hd_req_templates');
		}

		return $schema;
	}
}
