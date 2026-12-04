<?php

declare(strict_types=1);

/**
 * TicketCheck TimeCapture schema (spec: ticket-timecapture-projectcheck-2026-12-04 §FM-01).
 *
 * Creates oc_tc_time_captures (tc_time_captures) and
 * oc_tc_time_capture_segments (tc_time_capture_segments).
 *
 * Idempotent (hasTable guard); uninstall drops both tables via UninstallDropTables.
 *
 * @copyright Copyright (c) 2026, Nextcloud DB-Standards
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version4225Date202612040000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// --- tc_time_captures (oc_tc_time_captures) ---
		if (!$schema->hasTable('tc_time_captures')) {
			$table = $schema->createTable('tc_time_captures');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('uuid', Types::STRING, [
				'notnull' => true,
				'length' => 36,
				'unique' => true,
			]);
			$table->addColumn('create_payload_hash', Types::STRING, [
				'length' => 64,
				'nullable' => true,
			]);
			$table->addColumn('ticket_id', Types::BIGINT, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('ticket_number', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('user_id', Types::STRING, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('state', Types::STRING, [
				'notnull' => true,
				'length' => 16,
			]);
			$table->addColumn('started_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('accumulated_seconds', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('stopped_at', Types::DATETIME, [
				'nullable' => true,
			]);
			$table->addColumn('work_date', Types::STRING, [
				'length' => 10,
				'nullable' => true,
			]);
			$table->addColumn('duration_minutes', Types::INTEGER, [
				'nullable' => true,
				'unsigned' => true,
			]);
			$table->addColumn('description', Types::TEXT, [
				'nullable' => true,
			]);
			$table->addColumn('pc_project_id', Types::BIGINT, [
				'nullable' => true,
				'unsigned' => true,
			]);
			$table->addColumn('pc_time_entry_id', Types::BIGINT, [
				'nullable' => true,
				'unsigned' => true,
			]);
			$table->addColumn('sync_state', Types::STRING, [
				'notnull' => true,
				'length' => 16,
				'default' => 'none',
			]);
			$table->addColumn('sync_error', Types::STRING, [
				'length' => 64,
				'nullable' => true,
			]);
			$table->addColumn('sync_attempts', Types::INTEGER, [
				'notnull' => true,
				'default' => 0,
				'unsigned' => true,
			]);
			$table->addColumn('sync_next_at', Types::DATETIME, [
				'nullable' => true,
			]);
			$table->addColumn('created_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('updated_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->setPrimaryKey(['id'], 'tc_tcapt_pk');
			$table->addUniqueIndex(['uuid'], 'tc_tcapt_uuid_uq');
			$table->addIndex(['ticket_id'], 'tc_tcapt_ticket_idx');
			$table->addIndex(['user_id', 'state'], 'tc_tcapt_userstate_idx');
			$table->addIndex(['sync_state', 'sync_next_at'], 'tc_tcapt_sync_idx');
			$output->info('ticketcheck: created tc_time_captures');
		}

		// --- tc_time_capture_segments (oc_tc_time_capture_segments) ---
		if (!$schema->hasTable('tc_time_capture_segments')) {
			$table = $schema->createTable('tc_time_capture_segments');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('capture_id', Types::BIGINT, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('started_at', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('ended_at', Types::DATETIME, [
				'nullable' => true,
			]);
			$table->setPrimaryKey(['id'], 'tc_tcseg_pk');
			$table->addIndex(['capture_id'], 'tc_tcseg_capture_idx');
			$output->info('ticketcheck: created tc_time_capture_segments');
		}

		return $schema;
	}
}