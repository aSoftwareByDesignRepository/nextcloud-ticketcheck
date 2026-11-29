<?php

declare(strict_types=1);

/**
 * Geo + source-ref consolidation (spec: geo-maps-report-consolidation-2026-12).
 *
 * helpdesk_tickets gains:
 * - geo_lat / geo_lng DECIMAL — optional location pair reported upstream
 *   (defectcheck location answer). Both NULL or both set; ranges enforced
 *   in Ticket::validate(), columns nullable for legacy rows.
 * - source_ref VARCHAR(64) — upstream reference code (e.g. defectcheck
 *   reference_code) used to link the ticket back to its source report.
 *
 * All columns are NULL-able, added idempotently; uninstall-clean because
 * they live on helpdesk_tickets which is dropped as a unit.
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

class Version4223Date202612030000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('helpdesk_tickets')) {
			$table = $schema->getTable('helpdesk_tickets');
			if (!$table->hasColumn('geo_lat')) {
				$table->addColumn('geo_lat', Types::DECIMAL, [
					'notnull' => false,
					'precision' => 10,
					'scale' => 7,
					'default' => null,
				]);
				$output->info('ticketcheck: added helpdesk_tickets.geo_lat');
			}
			if (!$table->hasColumn('geo_lng')) {
				$table->addColumn('geo_lng', Types::DECIMAL, [
					'notnull' => false,
					'precision' => 11,
					'scale' => 7,
					'default' => null,
				]);
				$output->info('ticketcheck: added helpdesk_tickets.geo_lng');
			}
			if (!$table->hasColumn('source_ref')) {
				$table->addColumn('source_ref', Types::STRING, [
					'notnull' => false,
					'length' => 64,
					'default' => null,
				]);
				$output->info('ticketcheck: added helpdesk_tickets.source_ref');
			}
		}

		return $schema;
	}
}
