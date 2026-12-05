<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Converts capture booking dates to the portable date type required by the feature contract. */
final class Version4228Date202612040003 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if ($schema->hasTable('tc_time_captures')) {
            $table = $schema->getTable('tc_time_captures');
            if ($table->hasColumn('work_date')) {
                $column = $table->getColumn('work_date');
                if ((string)$column->getType()->getName() !== 'date') {
                    $table->changeColumn('work_date', [
                        'type' => \Doctrine\DBAL\Types\Type::getType(Types::DATE),
                        'notnull' => false,
                    ]);
                    $output->info('ticketcheck: converted tc_time_captures.work_date to date');
                }
            }
        }
        return $schema;
    }
}
