<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OC\DB\Connection;
use OC\DB\MigrationService;
use OC\DB\SchemaWrapper;
use OCA\Ticketcheck\Migration\Version4231Date202612090000;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use Test\TestCase;

/**
 * Requester-intake schema ground truth (spec requester-intake-2026-12-09
 * FM-01 / AC-1+AC-2): the migration is applied on the live instance, the
 * resulting column/table/index shape matches the spec, and re-running the
 * step against an already-migrated schema is a no-op (idempotent guards).
 */
class RequesterIntakeMigrationIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private Connection $connection;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->connection = \OC::$server->get(Connection::class);
		$this->db = \OC::$server->get(IDBConnection::class);

		// Ensure every migration up to the newest one ran on this instance.
		$ms = new MigrationService('ticketcheck', $this->connection);
		$ms->migrate('latest');
	}

	private function migrationOutput(): IOutput
	{
		return new class implements IOutput {
			public function debug(string $message): void
			{
			}

			public function info($message)
			{
			}

			public function warning($message)
			{
			}

			public function startProgress($max = 0)
			{
			}

			public function advance($step = 1, $description = '')
			{
			}

			public function finishProgress()
			{
			}
		};
	}

	public function testLiveSchemaCarriesRequesterIntakeColumn(): void
	{
		self::assertTrue($this->db->tableExists('helpdesk_projects'));

		$schema = new SchemaWrapper($this->connection);
		self::assertTrue($schema->hasTable('helpdesk_projects'));
		$projects = $schema->getTable('helpdesk_projects');
		self::assertTrue($projects->hasColumn('requester_intake'));

		$column = $projects->getColumn('requester_intake');
		self::assertSame('closed', $column->getDefault());
		self::assertTrue($column->getNotnull(), 'requester_intake must be NOT NULL');
		self::assertSame(16, $column->getLength());
	}

	public function testLiveSchemaCarriesIntakeLinkTableAndIndexes(): void
	{
		self::assertTrue($this->db->tableExists('hd_proj_req_groups'));

		$schema = new SchemaWrapper($this->connection);
		self::assertTrue($schema->hasTable('hd_proj_req_groups'));
		$table = $schema->getTable('hd_proj_req_groups');

		foreach (['id', 'project_id', 'group_id', 'added_at', 'added_by'] as $column) {
			self::assertTrue($table->hasColumn($column), 'missing column ' . $column);
		}
		self::assertFalse($table->hasColumn('role'), 'intake links must not carry a role (NN-02)');
		self::assertTrue($table->hasIndex('hd_prg_unique'));
		self::assertTrue($table->getIndex('hd_prg_unique')->isUnique());
		self::assertSame(['project_id', 'group_id'], $table->getIndex('hd_prg_unique')->getColumns());
		self::assertTrue($table->hasIndex('hd_prg_proj_idx'));
		self::assertTrue($table->hasIndex('hd_prg_group_idx'));
	}

	public function testMigrationStepIsIdempotentOnLiveSchema(): void
	{
		$migration = new Version4231Date202612090000();
		$schema = new SchemaWrapper($this->connection);

		// First pass on an already-migrated schema: guards must skip both
		// changes instead of throwing "table/column already exists".
		self::assertInstanceOf(ISchemaWrapper::class, $migration->changeSchema(
			$this->migrationOutput(),
			fn (): ISchemaWrapper => $schema,
			['tablePrefix' => $this->connection->getPrefix()],
		));
		// Second pass proves there is no accumulating side effect either.
		self::assertInstanceOf(ISchemaWrapper::class, $migration->changeSchema(
			$this->migrationOutput(),
			fn (): ISchemaWrapper => $schema,
			['tablePrefix' => $this->connection->getPrefix()],
		));

		self::assertTrue($schema->hasTable('hd_proj_req_groups'));
		self::assertTrue($schema->getTable('helpdesk_projects')->hasColumn('requester_intake'));
	}
}
