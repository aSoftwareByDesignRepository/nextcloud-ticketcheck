<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Drops the never-released pre-spec tc_ticket_billing table after tc_ticket_pc_project exists. */
final class Version4227Date202612040002 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('tc_ticket_pc_project')) {
            $table = $schema->createTable('tc_ticket_pc_project');
            $table->addColumn('id', \OCP\DB\Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $table->addColumn('ticket_id', \OCP\DB\Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('pc_project_id', \OCP\DB\Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $table->addColumn('updated_by', \OCP\DB\Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('created_at', \OCP\DB\Types::DATETIME, ['notnull' => true]);
            $table->addColumn('updated_at', \OCP\DB\Types::DATETIME, ['notnull' => true]);
            $table->setPrimaryKey(['id'], 'tc_tppc_pk');
            $table->addUniqueIndex(['ticket_id'], 'tc_tppc_ticket_uq');
            $table->addIndex(['pc_project_id'], 'tc_tppc_project_idx');
            $output->info('ticketcheck: created tc_ticket_pc_project');
        }

        if ($schema->hasTable('tc_ticket_billing')) {
            $schema->dropTable('tc_ticket_billing');
            $output->info('ticketcheck: dropped superseded pre-release tc_ticket_billing table');
        }
        return $schema;
    }
}
