<?php

declare(strict_types=1);

/**
 * Effective customer address for inbound relay claims (spec:
 * trusted-relay-reply-to-2026-12-18, FM-07; issue #36).
 *
 * Adds `helpdesk_inbound_msgs.customer_addr` (nullable): the verified
 * Reply-To identity a trusted relay claimed. NULL = ordinary mail, and the
 * transport sender stays in from_addr for forensics. The cap query counts
 * `customer_addr = :addr OR (customer_addr IS NULL AND from_addr = :addr)`,
 * so no backfill is needed.
 *
 * Idempotent (hasColumn/hasIndex guards, retry-safe after an interrupted
 * upgrade); uninstall-clean via UninstallDropTables (whole table). Column and
 * index names are inline literals — this file must not reference constants or
 * helpers added to pre-existing classes in the same release (upgrade-path
 * symbol skew would stall `occ upgrade`).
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

class Version4234Date202612180000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('helpdesk_inbound_msgs')) {
			$table = $schema->getTable('helpdesk_inbound_msgs');
			if (!$table->hasColumn('customer_addr')) {
				$table->addColumn('customer_addr', Types::STRING, [
					'notnull' => false,
					'length' => 255,
					'default' => null,
				]);
				$output->info('ticketcheck: added helpdesk_inbound_msgs.customer_addr');
			}
			// Cap-query selectivity; identifier stays ≤30 chars (portable).
			if (!$table->hasIndex('hd_imsg_cust_idx')) {
				$table->addIndex(['customer_addr'], 'hd_imsg_cust_idx');
				$output->info('ticketcheck: added helpdesk_inbound_msgs index hd_imsg_cust_idx');
			}
		}

		return $schema;
	}
}
