<?php

declare(strict_types=1);

/**
 * Shared project notification mailbox (spec: mail-and-access-controls-2026-12-13 FM-20).
 *
 * Adds `helpdesk_projects.notification_email` (nullable, the team's rota
 * inbox — never the linked customer's address) and
 * `helpdesk_projects.notification_delivery` ('none' default so existing
 * installs see zero behaviour change; 'only'|'plus_members' opt in).
 *
 * Idempotent (hasColumn guards, retry-safe after an interrupted upgrade);
 * uninstall-clean via UninstallDropTables. Column names are inline
 * literals — this file must not reference constants or helpers added to
 * pre-existing classes in the same release (upgrade-path symbol skew
 * would stall `occ upgrade`).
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

class Version4233Date202612130000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('helpdesk_projects')) {
			$projects = $schema->getTable('helpdesk_projects');
			if (!$projects->hasColumn('notification_email')) {
				$projects->addColumn('notification_email', Types::STRING, [
					'notnull' => false,
					'length' => 254,
					'default' => null,
				]);
				$output->info('ticketcheck: added helpdesk_projects.notification_email');
			}
			if (!$projects->hasColumn('notification_delivery')) {
				$projects->addColumn('notification_delivery', Types::STRING, [
					'notnull' => true,
					'length' => 16,
					'default' => 'none',
				]);
				$output->info('ticketcheck: added helpdesk_projects.notification_delivery');
			}
		}

		return $schema;
	}
}
