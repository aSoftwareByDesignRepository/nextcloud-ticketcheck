<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\ConfigTransfer;

use OCA\Ticketcheck\ConfigTransfer\TransferManifest;
use PHPUnit\Framework\TestCase;

final class TransferManifestTimeCaptureTest extends TestCase
{
	public function testTimeCapturePolicyKeysAreTransferableConfiguration(): void
	{
		$manifest = new TransferManifest();
		foreach (['timecapture_enabled', 'timecapture_projectcheck_enabled', 'timecapture_require_project'] as $key) {
			$spec = $manifest->keySpec($key);
			$this->assertNotNull($spec, $key . ' must be classified');
			$this->assertSame('plain', $spec['class']);
			$this->assertSame('time-capture', $spec['section']);
		}
	}

	public function testTimeCaptureLedgerTransfersWithoutInstanceSyncState(): void
	{
		$manifest = new TransferManifest();
		$captures = $manifest->tableSpec('tc_time_captures');
		$this->assertNotNull($captures);
		$this->assertSame('user-data', $captures['class']);
		$this->assertSame('upsert-natural-key', $captures['strategy']);
		$this->assertSame(['uuid'], $captures['natural_key']);
		$this->assertSame(['ticket_id' => 'helpdesk_tickets'], $captures['fk']);
		$this->assertSame(['user_id'], $captures['uid_ref']);
		foreach (['pc_project_id', 'pc_time_entry_id', 'sync_state', 'sync_error', 'sync_attempts', 'sync_next_at'] as $column) {
			$this->assertContains($column, $captures['env_columns']);
		}

		$segments = $manifest->tableSpec('tc_time_capture_segments');
		$this->assertNotNull($segments);
		$this->assertSame('user-data', $segments['class']);
		$this->assertSame('seed-if-empty', $segments['strategy']);
		$this->assertSame(['capture_id' => 'tc_time_captures'], $segments['fk']);
		$this->assertSame(['tc_time_captures'], $segments['depends_on']);
	}

	public function testInstanceBoundTimeCaptureTablesNeverTransfer(): void
	{
		$manifest = new TransferManifest();
		foreach (['tc_ticket_pc_project', 'tc_rate_bucket'] as $table) {
			$spec = $manifest->tableSpec($table);
			$this->assertNotNull($spec, $table . ' must be classified');
			$this->assertSame('internal', $spec['class']);
		}
		$this->assertSame([], $manifest->validate(), implode('; ', $manifest->validate()));
	}
}
