<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\ConfigTransfer;

use OCA\Ticketcheck\ConfigTransfer\AbstractTransferManifest;
use OCA\Ticketcheck\ConfigTransfer\ConfigTransferHooks;
use OCA\Ticketcheck\ConfigTransfer\TransferPendingStore;
use OCA\Ticketcheck\ConfigTransfer\TransferReceiptStore;
use OCA\Ticketcheck\ConfigTransfer\TransferService;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * US-006 AC-5 / spec §9.5: a bundle exported by a post-feature instance
 * contains `hd_proj_groups` rows. Imported on a PRE-feature instance the
 * table is not in the manifest — import must report it as unknown and
 * apply cleanly, never hard-fail and never write the rows.
 */
class PreFeatureImportToleranceTest extends TestCase
{
	private IDBConnection&MockObject $db;
	private IConfig&MockObject $config;
	private TransferReceiptStore $receipts;

	protected function setUp(): void
	{
		$this->db = $this->createMock(IDBConnection::class);
		$this->config = $this->createMock(IConfig::class);
		$this->receipts = new TransferReceiptStore($this->config, 'ticketcheck');
	}

	/** Pre-feature manifest: knows helpdesk_projects, NOT hd_proj_groups. */
	private function preFeatureManifest(): AbstractTransferManifest
	{
		return new class extends AbstractTransferManifest {
			public function schemaVersion(): int
			{
				return 1;
			}

			public function keys(): array
			{
				return [];
			}

			public function tables(): array
			{
				return self::normaliseTables([
					'helpdesk_projects' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
						'natural_key' => ['name']],
				]);
			}
		};
	}

	private function service(): TransferService
	{
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('insert')->willReturnSelf();
		$qb->method('setValue')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturn($this->createStub(\OCP\DB\QueryBuilder\IParameter::class));
		$qb->method('executeStatement')->willReturn(1);
		$this->db->method('getQueryBuilder')->willReturn($qb);
		$this->db->method('tableExists')->willReturn(false);

		$this->config->method('getSystemValue')->willReturn('instance-x');
		$this->config->method('getAppValue')->willReturnArgument(2);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);

		$locking = $this->createMock(ILockingProvider::class);

		$hooks = $this->createMock(ConfigTransferHooks::class);
		$hooks->method('securityRelevantKeys')->willReturn([]);
		$hooks->method('createSafetySnapshot')->willReturn(null);

		return new TransferService(
			$this->db,
			$this->config,
			$this->createStub(IUserManager::class),
			$this->createStub(IGroupManager::class),
			$this->createStub(IRootFolder::class),
			$appManager,
			$locking,
			$this->createStub(IURLGenerator::class),
			$this->createStub(LoggerInterface::class),
			$this->preFeatureManifest(),
			$hooks,
			new TransferPendingStore($this->createStub(IRootFolder::class), $this->config, 'ticketcheck'),
			$this->receipts,
			'ticketcheck',
			$this->createStub(IAppConfig::class),
		);
	}

	public function testBundleWithUnknownTableAppliesCleanly(): void
	{
		// Post-feature bundle: hd_proj_groups rows the pre-feature manifest
		// does not declare.
		$payload = [
			'config' => [],
			'tables' => [
				'hd_proj_groups' => [
					['id' => 1, 'project_id' => 3, 'group_id' => 'ops_team', 'role' => 'Agent'],
					['id' => 2, 'project_id' => 3, 'group_id' => 'night_shift', 'role' => 'Support User'],
				],
			],
			'checksum' => 'abc',
			'source_instance' => 'other-instance',
			'source_url' => 'https://other.example',
			'exported_at' => '2026-11-29T00:00:00Z',
		];

		$receipt = $this->service()->applyPayload($payload, [
			'app' => 'ticketcheck',
			'app_version' => '9.9.9',
			'schema_version' => 1,
			'exported_at' => '2026-11-29T00:00:00Z',
		], TransferService::MODE_MERGE, 'admin', false);

		self::assertSame('applied', $receipt['result'], 'unknown-table bundle must apply cleanly, not hard-fail');
		self::assertSame(0, $receipt['counts']['rowsInserted'], 'rows of unmanifested tables are never written');
		self::assertSame(0, $receipt['counts']['rowsUpdated']);
		self::assertSame(0, $receipt['counts']['rowsDeleted']);
	}

	public function testUnknownTableIsReportedNotSilentlyDropped(): void
	{
		$payload = [
			'config' => [],
			'tables' => [
				'hd_proj_groups' => [
					['id' => 1, 'project_id' => 3, 'group_id' => 'ops_team', 'role' => 'Agent'],
				],
			],
			'checksum' => 'abc',
			'source_instance' => 'other-instance',
			'source_url' => 'https://other.example',
			'exported_at' => '2026-11-29T00:00:00Z',
		];

		$service = $this->service();
		$m = new \ReflectionMethod($service, 'buildPlan');
		$plan = $m->invoke($service, $payload, [
			'app' => 'ticketcheck',
			'app_version' => '9.9.9',
			'schema_version' => 1,
			'exported_at' => '2026-11-29T00:00:00Z',
		], TransferService::MODE_MERGE, 'admin');

		self::assertContains('hd_proj_groups', $plan['report']['tablesUnknown'],
			'unmanifested table must surface in the plan report');
		self::assertArrayNotHasKey('hd_proj_groups', $plan['report']['tables'],
			'unmanifested table must not get a table plan entry');
	}
}
