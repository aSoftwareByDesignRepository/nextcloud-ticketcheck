<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\ConfigTransfer;

use OCA\Ticketcheck\ConfigTransfer\ConfigTransferHooks;
use OCA\Ticketcheck\ConfigTransfer\TransferManifest;
use OCA\Ticketcheck\ConfigTransfer\TransferPendingStore;
use OCA\Ticketcheck\ConfigTransfer\TransferReceiptStore;
use OCA\Ticketcheck\ConfigTransfer\TransferService;
use OCA\Ticketcheck\ConfigTransfer\TransferHooks;
use OCA\Ticketcheck\Service\EmailHeaderSanitizer;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\RequestTemplateService;
use OCA\Ticketcheck\Service\UpgradeBackupService;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IParameter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\IResult;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Lock\ILockingProvider;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Audit MF-1: config-transfer import must not bypass request-template
 * invariants — planner fail-closed behavior, cumulative per-project cap,
 * and hook-level normalized duplicate tracking within one plan.
 */
final class RequestTemplateTransferImportTest extends TestCase
{
	private IDBConnection&MockObject $db;
	private IConfig&MockObject $config;
	private TransferReceiptStore $receipts;

	protected function setUp(): void
	{
		$this->db = $this->createMock(IDBConnection::class);
		$this->config = $this->createMock(IConfig::class);
		$this->receipts = new TransferReceiptStore($this->config, 'ticketcheck');
		$this->config->method('getSystemValue')->willReturn('instance-x');
		$this->config->method('getAppValue')->willReturnArgument(2);
	}

	private function service(ConfigTransferHooks $hooks, ?IQueryBuilder $qb = null, bool $tableExists = false): TransferService
	{
		if ($qb !== null) {
			$this->db->method('getQueryBuilder')->willReturn($qb);
		}
		$this->db->method('tableExists')->willReturn($tableExists);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);

		return new TransferService(
			$this->db,
			$this->config,
			$this->createStub(IUserManager::class),
			$this->createStub(IGroupManager::class),
			$this->createStub(IRootFolder::class),
			$appManager,
			$this->createMock(ILockingProvider::class),
			$this->createStub(IURLGenerator::class),
			$this->createStub(LoggerInterface::class),
			new TransferManifest(),
			$hooks,
			new TransferPendingStore($this->createStub(IRootFolder::class), $this->config, 'ticketcheck'),
			$this->receipts,
			'ticketcheck',
			$this->createStub(IAppConfig::class),
		);
	}

	/** @return array<string,mixed> */
	private function validRow(string $name, int $id = 1, array $overrides = []): array
	{
		return array_merge([
			'id' => $id,
			'project_id' => 7,
			'name' => $name,
			'hint' => null,
			'subject' => null,
			'body' => 'Please provide details',
			'category_key' => null,
			'priority' => null,
			'sort_order' => 0,
			'is_active' => 1,
			'created_by' => 'boss',
			'created_at' => '2026-12-12 10:00:00',
			'updated_at' => '2026-12-12 10:00:00',
		], $overrides);
	}

	/**
	 * @return array{0:array<string,mixed>,1:array<string,mixed>}
	 */
	private function planRow(TransferService $service, array $row, string $mode): array
	{
		$spec = (new TransferManifest())->tableSpec('hd_req_templates');
		self::assertNotNull($spec);
		$report = ['unresolved' => []];
		$method = new \ReflectionMethod($service, 'planRow');
		$args = [
			'hd_req_templates',
			$spec,
			$row,
			['helpdesk_projects' => [7 => 70]],
			[],
			$mode,
			&$report,
		];
		$result = $method->invokeArgs($service, $args);
		return [$result, $report];
	}

	private function acceptingHooks(): ConfigTransferHooks
	{
		return new class implements ConfigTransferHooks {
			public function requireTransferAdmin(string $uid): void
			{
			}

			public function validateValue(string $key, string $value): ?string
			{
				return null;
			}

			public function normalizeValue(string $key, string $value): string
			{
				return $value;
			}

			public function validateMirrored(array $keyValues): ?string
			{
				return null;
			}

			public function writeMirrored(array $keyValues): void
			{
			}

			/** @return list<string> */
			public function securityRelevantKeys(): array
			{
				return [];
			}

			public function createSafetySnapshot(string $reason): ?string
			{
				return null;
			}

			public function settingsSectionForKey(string $key): ?string
			{
				return null;
			}

			public function auditEvent(string $action, string $actor, array $details): void
			{
			}

			public function validateTableRow(string $table, string $validator, array $row, array $context = []): ?string
			{
				return null;
			}

			public function resetTableRowValidation(): void
			{
			}
		};
	}

	public function testPlannerFailsClosedWhenHooksLackRowValidator(): void
	{
		// A bare ConfigTransferHooks mock has no validateTableRow() — the
		// planner must skip + report, never land the row unchecked.
		$service = $this->service($this->createMock(ConfigTransferHooks::class));
		[$result, $report] = $this->planRow($service, $this->validRow('Equipment'), TransferService::MODE_REPLACE);

		self::assertSame('skip', $result['action']);
		self::assertSame('validation', $report['unresolved'][0]['type']);
		self::assertSame('validator_unavailable', $report['unresolved'][0]['value']);
	}

	public function testPlannerSkipsRowsRejectedByValidator(): void
	{
		$hooks = new class extends \stdClass implements ConfigTransferHooks {
			public function requireTransferAdmin(string $uid): void
			{
			}

			public function validateValue(string $key, string $value): ?string
			{
				return null;
			}

			public function normalizeValue(string $key, string $value): string
			{
				return $value;
			}

			public function validateMirrored(array $keyValues): ?string
			{
				return null;
			}

			public function writeMirrored(array $keyValues): void
			{
			}

			/** @return list<string> */
			public function securityRelevantKeys(): array
			{
				return [];
			}

			public function createSafetySnapshot(string $reason): ?string
			{
				return null;
			}

			public function settingsSectionForKey(string $key): ?string
			{
				return null;
			}

			public function auditEvent(string $action, string $actor, array $details): void
			{
			}

			public function validateTableRow(string $table, string $validator, array $row, array $context = []): ?string
			{
				return str_contains((string)($row['body'] ?? ''), "\u{202E}")
					? 'invalid_characters'
					: null;
			}

			public function resetTableRowValidation(): void
			{
			}
		};

		$service = $this->service($hooks);
		$row = $this->validRow('Spoof', 1, ['body' => "ok\u{202E}spoof"]);
		[$result, $report] = $this->planRow($service, $row, TransferService::MODE_REPLACE);

		self::assertSame('skip', $result['action']);
		self::assertSame('invalid_characters', $report['unresolved'][0]['value']);
	}

	public function testPlannerCapCountsPlannedInserts(): void
	{
		$service = $this->service($this->acceptingHooks());
		for ($i = 1; $i <= 25; $i++) {
			[$result] = $this->planRow($service, $this->validRow('T' . $i, $i), TransferService::MODE_REPLACE);
			self::assertSame('insert', $result['action'], 'row ' . $i);
		}
		[$result, $report] = $this->planRow($service, $this->validRow('T26', 26), TransferService::MODE_REPLACE);
		self::assertSame('skip', $result['action']);
		self::assertSame('cap', $report['unresolved'][0]['type']);
	}

	public function testPlannerCapUsesMergeBaseline(): void
	{
		// Target already holds 24 templates for mapped project 70: exactly
		// one planned insert fits under the cumulative cap of 25.
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('setMaxResults')->willReturnSelf();
		$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('createNamedParameter')->willReturn($this->createStub(IParameter::class));

		$find = $this->createMock(IResult::class);
		$find->method('fetch')->willReturn(false);
		$count = $this->createMock(IResult::class);
		$count->method('fetchOne')->willReturn(24);
		$qb->method('executeQuery')
			->willReturnOnConsecutiveCalls($find, $count, $find, $find);

		$service = $this->service($this->acceptingHooks(), $qb, true);
		[$first] = $this->planRow($service, $this->validRow('OneMore', 1), TransferService::MODE_MERGE);
		self::assertSame('insert', $first['action']);

		[$second, $report] = $this->planRow($service, $this->validRow('OverCap', 2), TransferService::MODE_MERGE);
		self::assertSame('skip', $second['action']);
		self::assertSame('cap', $report['unresolved'][0]['type']);
	}

	public function testHooksTrackNormalizedDuplicatesWithinOnePlan(): void
	{
		$templates = $this->createMock(RequestTemplateService::class);
		$templates->method('validateTransferRow')->willReturn(null);
		$templates->method('transferNameKey')->willReturnCallback(
			static fn (string $name): string => mb_strtolower(trim($name), 'UTF-8')
		);
		$hooks = new TransferHooks(
			$this->createMock(PermissionService::class),
			new TransferManifest(),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$this->createStub(LoggerInterface::class),
			$templates,
		);
		$context = ['lookup' => ['project_id' => 70], 'mode' => TransferService::MODE_MERGE];

		self::assertNull($hooks->validateTableRow('hd_req_templates', 'request_templates', $this->validRow('Equipment'), $context));
		self::assertSame(
			'template_name_exists',
			$hooks->validateTableRow('hd_req_templates', 'request_templates', $this->validRow('equipment', 2), $context)
		);

		// A fresh plan (dry-run → apply in one process) starts clean.
		$hooks->resetTableRowValidation();
		self::assertNull($hooks->validateTableRow('hd_req_templates', 'request_templates', $this->validRow('equipment', 2), $context));
	}

	public function testHooksPassBundleCarriedCategoryKeysToValidator(): void
	{
		// SF3: a category created by this same bundle must satisfy the
		// template row's category check at plan time.
		$captured = null;
		$templates = $this->createMock(RequestTemplateService::class);
		$templates->method('validateTransferRow')->willReturnCallback(
			function (array $row, $targetProjectId = null, bool $checkExistingNames = false, array $extraKeys = []) use (&$captured) {
				$captured = $extraKeys;
				return null;
			}
		);
		$templates->method('transferNameKey')->willReturn('equipment');
		$hooks = new TransferHooks(
			$this->createMock(PermissionService::class),
			new TransferManifest(),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$this->createStub(LoggerInterface::class),
			$templates,
		);
		$context = [
			'lookup' => ['project_id' => 70],
			'mode' => TransferService::MODE_MERGE,
			'bundleTables' => [
				'helpdesk_ticket_categories' => ['rows' => [
					['cat_key' => 'payroll'],
					['cat_key' => 'support'],
					['name' => 'no-key-row'],
				]],
			],
		];
		self::assertNull($hooks->validateTableRow(
			'hd_req_templates',
			'request_templates',
			$this->validRow('Equipment', 1, ['category_key' => 'payroll']),
			$context
		));
		self::assertSame(['payroll', 'support'], $captured);
	}

	public function testHooksBundleCategoryKeysAreShapeBounded(): void
	{
		// SF-5: oversize (>100 chars, would fail the VARCHAR(100) insert)
		// and non-slug bundle keys must not be treated as known keys —
		// only well-shaped keys reach the template validator.
		$captured = null;
		$templates = $this->createMock(RequestTemplateService::class);
		$templates->method('validateTransferRow')->willReturnCallback(
			function (array $row, $targetProjectId = null, bool $checkExistingNames = false, array $extraKeys = []) use (&$captured) {
				$captured = $extraKeys;
				return null;
			}
		);
		$templates->method('transferNameKey')->willReturn('equipment');
		$hooks = new TransferHooks(
			$this->createMock(PermissionService::class),
			new TransferManifest(),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$this->createStub(LoggerInterface::class),
			$templates,
		);
		$context = [
			'lookup' => ['project_id' => 70],
			'mode' => TransferService::MODE_MERGE,
			'bundleTables' => [
				'helpdesk_ticket_categories' => ['rows' => [
					['cat_key' => 'payroll'],
					['cat_key' => str_repeat('a', 101)],
					['cat_key' => 'Not A Slug!'],
					['cat_key' => ''],
					['cat_key' => 42],
					['name' => 'no-key-row'],
				]],
			],
		];
		self::assertNull($hooks->validateTableRow(
			'hd_req_templates',
			'request_templates',
			$this->validRow('Equipment', 1, ['category_key' => 'payroll']),
			$context
		));
		self::assertSame(['payroll'], $captured);
	}

	public function testHooksApplyPhaseEnforcesCapAndSkipsPlanDuplicateTracking(): void
	{
		$templates = $this->createMock(RequestTemplateService::class);
		$templates->method('validateTransferRow')->willReturn(null);
		$templates->method('transferNameKey')->willReturn('equipment');
		$templates->method('transferCapReached')->willReturn(true);
		$hooks = new TransferHooks(
			$this->createMock(PermissionService::class),
			new TransferManifest(),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$this->createStub(LoggerInterface::class),
			$templates,
		);
		$applyContext = [
			'lookup' => ['project_id' => 70],
			'mode' => TransferService::MODE_MERGE,
			'phase' => 'apply',
			'targetId' => null,
		];
		// Cap reached in committed state at apply → insert refused.
		self::assertSame(
			'template_limit_reached',
			$hooks->validateTableRow('hd_req_templates', 'request_templates', $this->validRow('Equipment'), $applyContext)
		);
		// Updates (targetId present) are not cap-checked.
		$updateContext = $applyContext;
		$updateContext['targetId'] = ['id' => 5];
		self::assertNull($hooks->validateTableRow('hd_req_templates', 'request_templates', $this->validRow('Equipment'), $updateContext));
	}

	public function testAcquireTableApplyLocksHoldsProjectMembersKeys(): void
	{
		// SF2: the transfer apply window holds the same members locks the
		// online write path uses, keyed by MAPPED target project ids.
		$acquired = [];
		$released = [];
		$locking = $this->createMock(ILockingProvider::class);
		$locking->method('acquireLock')->willReturnCallback(
			function (string $key) use (&$acquired) {
				$acquired[] = $key;
			}
		);
		$locking->method('releaseLock')->willReturnCallback(
			function (string $key) use (&$released) {
				$released[] = $key;
			}
		);
		$workflowLock = new \OCA\Ticketcheck\Service\TicketWorkflowLock(
			$locking,
			$this->createStub(LoggerInterface::class)
		);
		$hooks = new TransferHooks(
			$this->createMock(PermissionService::class),
			new TransferManifest(),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$this->createStub(LoggerInterface::class),
			$this->createMock(RequestTemplateService::class),
			$workflowLock,
		);

		$rows = [
			['action' => 'insert', 'row' => ['project_id' => 9], 'targetId' => null],
			['action' => 'skip', 'row' => ['project_id' => 7], 'targetId' => null],
			['action' => 'insert', 'row' => ['project_id' => 7], 'targetId' => null],
			['action' => 'insert', 'row' => ['project_id' => 9], 'targetId' => null],
		];
		$idMaps = ['helpdesk_projects' => [7 => 70, 9 => 71]];

		$release = $hooks->acquireTableApplyLocks('hd_req_templates', $rows, $idMaps, TransferService::MODE_MERGE);
		self::assertIsCallable($release);
		self::assertSame(
			['ticketcheck_proj_members_70', 'ticketcheck_proj_members_71'],
			$acquired,
			'distinct mapped projects, sorted, skip rows ignored'
		);

		$release();
		self::assertSame(
			['ticketcheck_proj_members_71', 'ticketcheck_proj_members_70'],
			$released,
			'released in reverse order'
		);

		// Other tables take no app locks.
		self::assertNull($hooks->acquireTableApplyLocks('hd_tickets', $rows, $idMaps, TransferService::MODE_MERGE));
	}

	public function testHooksFailClosedWithoutTemplateService(): void
	{		$hooks = new TransferHooks(
			$this->createMock(PermissionService::class),
			new TransferManifest(),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$this->createStub(LoggerInterface::class),
		);

		self::assertSame(
			'validator_unavailable',
			$hooks->validateTableRow('hd_req_templates', 'request_templates', $this->validRow('Equipment'))
		);
		self::assertSame(
			'unknown_validator',
			$hooks->validateTableRow('hd_req_templates', 'other', $this->validRow('Equipment'))
		);
	}
}
