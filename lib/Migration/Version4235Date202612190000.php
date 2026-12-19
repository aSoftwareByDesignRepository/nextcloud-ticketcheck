<?php

declare(strict_types=1);

/**
 * Inbound effects ledger (ATLAS ARCH-01; spec:
 * trusted-relay-reply-to-2026-12-18 follow-up).
 *
 * `helpdesk_inbound_msgs` is claimed before the side effect and finished
 * after it. If the process dies in between, the stale reclaim would
 * reprocess the same mail and could create a second ticket/comment. The
 * inbound dedupe hash is therefore stored on the created object itself
 * under a unique index: the insert and the marker are one atomic DB write,
 * so a retried attempt collides and the processor recovers the existing
 * object instead of duplicating it.
 *
 * Both columns are nullable (ordinary portal/agent-created rows keep NULL,
 * and unique indexes allow many NULLs on every supported DB). Idempotent
 * (hasColumn/hasIndex guards), uninstall-clean via UninstallDropTables.
 * Column/index names are inline literals (upgrade-path symbol skew rule).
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

class Version4235Date202612190000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('helpdesk_tickets')) {
			$tickets = $schema->getTable('helpdesk_tickets');
			if (!$tickets->hasColumn('inbound_msg_hash')) {
				$tickets->addColumn('inbound_msg_hash', Types::STRING, [
					'notnull' => false,
					'length' => 64,
					'default' => null,
				]);
				$output->info('ticketcheck: added helpdesk_tickets.inbound_msg_hash');
			}
			if (!$tickets->hasIndex('hd_tkt_inb_hash_ux')) {
				$tickets->addUniqueIndex(['inbound_msg_hash'], 'hd_tkt_inb_hash_ux');
				$output->info('ticketcheck: added helpdesk_tickets unique index hd_tkt_inb_hash_ux');
			}
		}

		if ($schema->hasTable('helpdesk_comments')) {
			$comments = $schema->getTable('helpdesk_comments');
			if (!$comments->hasColumn('inbound_msg_hash')) {
				$comments->addColumn('inbound_msg_hash', Types::STRING, [
					'notnull' => false,
					'length' => 64,
					'default' => null,
				]);
				$output->info('ticketcheck: added helpdesk_comments.inbound_msg_hash');
			}
			if (!$comments->hasIndex('hd_cmt_inb_hash_ux')) {
				$comments->addUniqueIndex(['inbound_msg_hash'], 'hd_cmt_inb_hash_ux');
				$output->info('ticketcheck: added helpdesk_comments unique index hd_cmt_inb_hash_ux');
			}
		}

		return $schema;
	}
}
