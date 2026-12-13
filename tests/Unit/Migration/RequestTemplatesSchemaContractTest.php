<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Migration;

use OCA\Ticketcheck\Db\RequestTemplateMapper;
use OCA\Ticketcheck\Repair\SchemaTableCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Request-template schema + lifecycle registration (spec
 * request-templates-2026-12-12 FM-01/FM-07). Source contracts keep the
 * generated uninstall/catalog lists, the transfer manifest, and the
 * deletion cascade in lockstep with the migration; the real schema is
 * proven by the DB gate.
 */
final class RequestTemplatesSchemaContractTest extends TestCase
{
	private function migrationSource(): string
	{
		return (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Migration/Version4232Date202612120000.php'
		);
	}

	public function testMigrationIsGuardedAndCreatesTemplateTable(): void
	{
		$src = $this->migrationSource();
		$this->assertStringContainsString("hasTable('hd_req_templates')", $src);
		$this->assertStringContainsString("createTable('hd_req_templates')", $src);
		$this->assertStringContainsString("setPrimaryKey(['id'], 'hd_rqt_pk')", $src);
		$this->assertStringContainsString("addUniqueIndex(['project_id', 'name'], 'hd_rqt_unique')", $src);
		$this->assertStringContainsString("addIndex(['project_id'], 'hd_rqt_proj_idx')", $src);
	}

	public function testMigrationColumnsMatchSpec(): void
	{
		$src = $this->migrationSource();
		foreach (['project_id', 'name', 'hint', 'subject', 'body', 'category_key', 'priority', 'sort_order', 'is_active', 'created_by', 'created_at', 'updated_at'] as $column) {
			$this->assertStringContainsString("addColumn('" . $column . "'", $src, $column);
		}
		$this->assertStringContainsString("'length' => 100", $src);
		$this->assertStringContainsString("'default' => 1", $src);
	}

	public function testMigrationUsesInlineLiteralsOnly(): void
	{
		$src = $this->migrationSource();
		// Upgrade-path symbol skew: no references to same-release classes.
		$this->assertStringNotContainsString('RequestTemplate', $src);
		$this->assertStringNotContainsString('SchemaTableCatalog', $src);
	}

	public function testSchemaCatalogAndUninstallCoverTheTable(): void
	{
		$this->assertContains('hd_req_templates', SchemaTableCatalog::EXPECTED_TABLES);
		$this->assertSame('hd_req_templates', RequestTemplateMapper::TABLE_NAME);

		$uninstall = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Repair/UninstallDropTables.php'
		);
		$this->assertStringContainsString("'hd_req_templates'", $uninstall);
	}

	public function testUpgradeBackupCoversTheTable(): void
	{
		$src = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Service/UpgradeBackupCatalog.php'
		);
		$this->assertStringContainsString("'hd_req_templates'", $src);
	}

	public function testProjectDeletionCascadesTemplates(): void
	{
		$src = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Service/DeletionService.php'
		);
		$fnStart = strpos($src, 'function deleteProject(');
		$this->assertNotFalse($fnStart);
		$fnEnd = strpos($src, "\n    private function", (int)$fnStart + 1);
		$fn = $fnEnd === false ? substr($src, (int)$fnStart) : substr($src, (int)$fnStart, $fnEnd - (int)$fnStart);
		$this->assertStringContainsString("delete('hd_req_templates')", $fn);
		$this->assertStringContainsString("deletedCounts['request_templates']", $fn);
	}

	public function testTransferManifestMapsTemplatesByNaturalKey(): void
	{
		$src = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/ConfigTransfer/TransferManifest.php'
		);
		$this->assertStringContainsString("'hd_req_templates'", $src);
		$this->assertStringContainsString("'natural_key' => ['project_id', 'name']", $src);
		$this->assertStringContainsString("'fk' => ['project_id' => 'helpdesk_projects']", $src);
		// Spec FM-07: class business; created_by is provenance carried
		// verbatim (no uid_ref) so fresh-instance imports still land.
		$this->assertStringContainsString("'hd_req_templates' => ['class' => 'business'", $src);
		$start = strpos($src, "'hd_req_templates' =>");
		$this->assertNotFalse($start);
		$end = strpos($src, ']],', (int)$start);
		$this->assertNotFalse($end);
		$segment = substr($src, (int)$start, (int)$end - (int)$start);
		$this->assertStringNotContainsString("'uid_ref'", $segment);
	}
}
