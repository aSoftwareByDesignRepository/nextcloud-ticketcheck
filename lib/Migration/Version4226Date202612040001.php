<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Completes the TimeCapture schema for installs that already ran the first,
 * incomplete capture migration: ticket billing defaults plus nullable capture columns.
 */
final class Version4226Date202612040001 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('tc_ticket_pc_project')) {
            $table = $schema->createTable('tc_ticket_pc_project');
            $table->addColumn('id', Types::BIGINT, [
                'autoincrement' => true,
                'notnull' => true,
                'unsigned' => true,
            ]);
            $table->addColumn('ticket_id', Types::BIGINT, [
                'notnull' => true,
                'unsigned' => true,
            ]);
            $table->addColumn('pc_project_id', Types::BIGINT, [
                'notnull' => true,
                'unsigned' => true,
            ]);
            $table->addColumn('updated_by', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
            $table->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
            $table->setPrimaryKey(['id'], 'tc_tppc_pk');
            $table->addUniqueIndex(['ticket_id'], 'tc_tppc_ticket_uq');
            $table->addIndex(['pc_project_id'], 'tc_tppc_project_idx');
            $output->info('ticketcheck: created tc_ticket_pc_project');
        }

        if ($schema->hasTable('tc_time_captures')) {
            $table = $schema->getTable('tc_time_captures');
            foreach (['create_payload_hash', 'stopped_at', 'work_date', 'duration_minutes', 'description', 'pc_project_id', 'pc_time_entry_id', 'sync_error', 'sync_next_at'] as $column) {
                if ($table->hasColumn($column)) {
                    $table->changeColumn($column, ['notnull' => false]);
                }
            }
        }
        if ($schema->hasTable('tc_time_capture_segments')) {
            $table = $schema->getTable('tc_time_capture_segments');
            if ($table->hasColumn('ended_at')) {
                $table->changeColumn('ended_at', ['notnull' => false]);
            }
        }

        return $schema;
    }
}
