<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Migration;

use OCA\Ticketcheck\Db\HelpdeskProjectMapper;
use OCA\Ticketcheck\Db\ProjectRequesterGroupMapper;
use OCA\Ticketcheck\Migration\Version4231Date202612090000;
use OCA\Ticketcheck\Repair\SchemaTableCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Requester-intake schema + lifecycle registration (spec
 * requester-intake-2026-12-09 FM-01/FM-02/FM-07). Source contracts keep the
 * generated uninstall/catalog lists and the transfer manifest in lockstep
 * with the migration; the real schema is proven by the DB gate.
 */
final class RequesterIntakeSchemaContractTest extends TestCase
{
	private function migrationSource(): string
	{
		return (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Migration/Version4231Date202612090000.php'
		);
	}

	public function testMigrationIsGuardedAndAddsClosedDefaultColumn(): void
	{
		$src = $this->migrationSource();
		$this->assertStringContainsString("hasTable('helpdesk_projects')", $src);
		$this->assertStringContainsString("hasColumn('requester_intake')", $src);
		$this->assertStringContainsString("addColumn('requester_intake', Types::STRING", $src);
		$this->assertStringContainsString("'length' => 16", $src);
		$this->assertStringContainsString("'default' => 'closed'", $src);
		$this->assertStringContainsString("'notnull' => true", $src);
	}

	public function testMigrationCreatesIntakeLinkTableWithUniqueKey(): void
	{
		$src = $this->migrationSource();
		$this->assertStringContainsString("hasTable('hd_proj_req_groups')", $src);
		$this->assertStringContainsString("createTable('hd_proj_req_groups')", $src);
		$this->assertStringContainsString("setPrimaryKey(['id'], 'hd_prg_pk')", $src);
		$this->assertStringContainsString("addUniqueIndex(['project_id', 'group_id'], 'hd_prg_unique')", $src);
		$this->assertStringContainsString("addIndex(['project_id'], 'hd_prg_proj_idx')", $src);
		$this->assertStringContainsString("addIndex(['group_id'], 'hd_prg_group_idx')", $src);
		// Intake has exactly one semantics — no role column may sneak in.
		$this->assertStringNotContainsString("addColumn('role'", $src);
	}

	public function testSchemaCatalogAndUninstallCoverTheTable(): void
	{
		$this->assertContains('hd_proj_req_groups', SchemaTableCatalog::EXPECTED_TABLES);

		$uninstall = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Repair/UninstallDropTables.php'
		);
		$this->assertStringContainsString("'hd_proj_req_groups'", $uninstall);

		$repairFlow = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Repair/UninstallRepairFlow.php'
		);
		// The flow delegates to UninstallDropTables; the table list itself
		// lives in the generated class asserted above.
		$this->assertStringContainsString('UninstallDropTables', $repairFlow);
	}

	public function testProjectDeletionCascadesIntakeLinks(): void
	{
		$src = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Service/DeletionService.php'
		);
		$fnStart = strpos($src, 'function deleteProject(');
		$this->assertNotFalse($fnStart);
		$fnEnd = strpos($src, "\n    private function", (int)$fnStart + 1);
		$fn = $fnEnd === false ? substr($src, (int)$fnStart) : substr($src, (int)$fnStart, $fnEnd - (int)$fnStart);
		$this->assertStringContainsString("delete('hd_proj_req_groups')", $fn);
		$this->assertStringContainsString("deletedCounts['requester_group_links']", $fn);
	}

	public function testTransferManifestCarriesIntakeLinks(): void
	{
		$src = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/ConfigTransfer/TransferManifest.php'
		);
		$this->assertStringContainsString("'hd_proj_req_groups' =>", $src);
		$this->assertStringContainsString("'depends_on' => ['helpdesk_projects']", $src);
	}

	public function testMapperExposesRequiredContract(): void
	{
		foreach ([
			'findByProjectId', 'findByProjectIds', 'findLink', 'hasLink',
			'countByProjectId', 'deleteByProjectAndGroup', 'deleteByProjectId',
			'findByGroupIds',
		] as $method) {
			$this->assertTrue(
				method_exists(ProjectRequesterGroupMapper::class, $method),
				'ProjectRequesterGroupMapper::' . $method . ' missing'
			);
		}
		$this->assertTrue(method_exists(HelpdeskProjectMapper::class, 'findIntakeEnabled'));
	}

	public function testMigrationClassMatchesFilename(): void
	{
		$this->assertTrue(class_exists(Version4231Date202612090000::class));
	}
}
