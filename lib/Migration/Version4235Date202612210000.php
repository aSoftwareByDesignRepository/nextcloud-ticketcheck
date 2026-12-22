<?php

declare(strict_types=1);

/**
 * Sender-trust marker (W1 PM-01; spec:
 * planning/features/ticketcheck/sender-trust-2026-12-22/SPEC.md).
 *
 * `sender_unverified` records that an inbound create's From header was not
 * authenticated (no relay proof, no scoped DMARC pass, not the signed
 * webhook). The customer_id is then never bound to the claimed address.
 * Additive only: nullable boolean defaulting to false so existing rows are
 * never retroactively labeled. Idempotent (hasColumn guard); the column is
 * dropped with the table by UninstallDropTables.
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

class Version4235Date202612210000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('helpdesk_tickets')) {
			$tickets = $schema->getTable('helpdesk_tickets');
			if (!$tickets->hasColumn('sender_unverified')) {
				$tickets->addColumn('sender_unverified', Types::BOOLEAN, [
					'notnull' => false,
					'default' => false,
				]);
				$output->info('ticketcheck: added helpdesk_tickets.sender_unverified');
			}
		}

		return $schema;
	}
}
