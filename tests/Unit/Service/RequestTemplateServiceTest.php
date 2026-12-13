<?php
declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\RequestTemplate;
use OCA\Ticketcheck\Db\RequestTemplateMapper;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\RequestTemplateService;
use OCA\Ticketcheck\Service\TicketCategoryService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\DB\Exception as DbException;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Request-template management plane (spec request-templates-2026-12-12
 * FM-03): validation vocabulary, caps, control-char rejection (NN-07),
 * strict boolean/sort coercion, server-set created_by, and the
 * submittable-only delivery shape (NN-02).
 */
final class RequestTemplateServiceTest extends TestCase
{
	private RequestTemplateMapper $mapper;
	private PermissionService $permissions;
	private IUserSession $session;
	private ProjectService $projects;
	private TicketCategoryService $categories;
	private bool $projectExists = true;
	private bool $canManage = true;
	private bool $guest = false;
	private int $count = 0;
	/** @var array<int,RequestTemplate> */
	private array $stored = [];

	protected function setUp(): void
	{
		$this->mapper = $this->createMock(RequestTemplateMapper::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->projects = $this->createMock(ProjectService::class);
		$this->categories = $this->createMock(TicketCategoryService::class);
		$this->projectExists = true;
		$this->canManage = true;
		$this->guest = false;
		$this->count = 0;
		$this->stored = [];

		$actor = $this->createMock(IUser::class);
		$actor->method('getUID')->willReturn('boss');
		$this->session->method('getUser')->willReturn($actor);
		$this->permissions->method('isGuest')->willReturnCallback(fn (): bool => $this->guest);
		$this->permissions->method('canManageProjectMembers')
			->willReturnCallback(fn (int $id): bool => $this->canManage);
		$this->projects->method('getProject')->willReturnCallback(
			fn (int $id): ?array => $this->projectExists ? ['id' => $id] : null
		);
		$this->categories->method('isValidKey')->willReturnCallback(
			static fn (string $k): bool => in_array($k, ['general', 'support'], true)
		);
		$this->categories->method('listCategories')->willReturn([]);

		$this->mapper->method('countByProject')->willReturnCallback(
			function (int $pid): int {
				$n = 0;
				foreach ($this->stored as $t) {
					if ((int)$t->getProjectId() === $pid) {
						$n++;
					}
				}
				return max($this->count, $n);
			}
		);
		$this->mapper->method('findByProject')->willReturnCallback(
			function (int $pid): array {
				$out = array_values(array_filter(
					$this->stored,
					static fn (RequestTemplate $t): bool => (int)$t->getProjectId() === $pid
				));
				usort($out, static fn (RequestTemplate $a, RequestTemplate $b): int =>
					[(int)$a->getSortOrder(), (string)$a->getName()]
					<=> [(int)$b->getSortOrder(), (string)$b->getName()]);
				return $out;
			}
		);
		$this->mapper->method('findByProjectAndName')->willReturnCallback(
			function (int $pid, string $name): ?RequestTemplate {
				foreach ($this->stored as $t) {
					if ((int)$t->getProjectId() === $pid && (string)$t->getName() === $name) {
						return $t;
					}
				}
				return null;
			}
		);
		$this->mapper->method('findInProject')->willReturnCallback(
			function (int $pid, int $id): ?RequestTemplate {
				$t = $this->stored[$id] ?? null;
				return ($t !== null && (int)$t->getProjectId() === $pid) ? $t : null;
			}
		);
		$this->mapper->method('insert')->willReturnCallback(function (RequestTemplate $t): RequestTemplate {
			$t->setId(count($this->stored) + 1);
			$this->stored[(int)$t->getId()] = $t;
			return $t;
		});
		$this->mapper->method('update')->willReturnCallback(
			fn (RequestTemplate $t): RequestTemplate => $t
		);
		$this->mapper->method('delete')->willReturnCallback(
			function (RequestTemplate $t): RequestTemplate {
				unset($this->stored[(int)$t->getId()]);
				return $t;
			}
		);
		// SF-3 lazy delivery: the service fetches per project (bounded),
		// so the mock filters one project at a time and honours the limit.
		$this->mapper->method('findActiveByProjectLimited')->willReturnCallback(
			function (int $projectId, int $limit): array {
				$out = [];
				foreach ($this->stored as $t) {
					if ((int)$t->getIsActive() === 1 && (int)$t->getProjectId() === $projectId) {
						$out[] = $t;
					}
				}
				usort($out, static fn (RequestTemplate $a, RequestTemplate $b): int =>
					[(int)$a->getSortOrder(), (string)$a->getName()]
					<=> [(int)$b->getSortOrder(), (string)$b->getName()]);
				return array_slice($out, 0, $limit);
			}
		);
	}

	private function service(): RequestTemplateService
	{
		$lock = $this->createMock(TicketWorkflowLock::class);
		$lock->method('withExclusiveKey')->willReturnCallback(
			fn (string $key, callable $cb) => $cb()
		);
		return new RequestTemplateService(
			$this->mapper,
			$this->session,
			$this->permissions,
			$lock,
			$this->projects,
			$this->categories,
			$this->createMock(LoggerInterface::class)
		);
	}

	private function serviceWithLockAndLogger(TicketWorkflowLock $lock, LoggerInterface $logger): RequestTemplateService
	{
		return new RequestTemplateService(
			$this->mapper,
			$this->session,
			$this->permissions,
			$lock,
			$this->projects,
			$this->categories,
			$logger
		);
	}

	private function passthroughLock(): TicketWorkflowLock
	{
		$lock = $this->createMock(TicketWorkflowLock::class);
		$lock->method('withExclusiveKey')->willReturnCallback(
			fn (string $key, callable $cb) => $cb()
		);
		return $lock;
	}

	private function expectFieldError(callable $fn, string $field, string $code): void
	{
		try {
			$fn();
			$this->fail('expected ValidationException ' . $code);
		} catch (ValidationException $e) {
			$this->assertSame($code, $e->getErrors()[$field] ?? null, 'field ' . $field);
		}
	}

	public function testBlankNameRejectedAndNothingStored(): void
	{
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => '  ']),
			'name',
			'name_required'
		);
		$this->assertSame([], $this->stored);
	}

	public function testCreateSetsCreatedByFromActorNeverFromPayload(): void
	{
		$row = $this->service()->create(7, ['name' => 'Equipment', 'created_by' => 'mallory']);
		$this->assertSame('boss', $row['created_by']);
		$this->assertTrue($row['is_active']);
		$this->assertSame('Equipment', $row['name']);
	}

	public function testTwentySixthTemplateHitsCap(): void
	{
		$this->count = RequestTemplateService::MAX_PER_PROJECT;
		try {
			$this->service()->create(7, ['name' => 'One too many']);
			$this->fail('cap must reject the 26th template');
		} catch (ValidationException $e) {
			$this->assertSame('template_limit_reached', $e->getErrorCode());
		}
		$this->assertSame([], $this->stored);
	}

	public function testDuplicateNameRejected(): void
	{
		$this->service()->create(7, ['name' => 'Equipment']);
		try {
			$this->service()->create(7, ['name' => 'Equipment']);
			$this->fail('duplicate name must be rejected');
		} catch (ValidationException $e) {
			$this->assertSame('template_name_exists', $e->getErrorCode());
		}
		$this->assertCount(1, $this->stored);
	}

	public function testUnknownCategoryRejected(): void
	{
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => 'X', 'category_key' => 'nope']),
			'category_key',
			'invalid_category_key'
		);
		$row = $this->service()->create(7, ['name' => 'X', 'category_key' => 'general']);
		$this->assertSame('general', $row['category_key']);
	}

	public function testPriorityEnumIsCaseSensitive(): void
	{
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => 'X', 'priority' => 'URGENT']),
			'priority',
			'invalid_priority'
		);
		$row = $this->service()->create(7, ['name' => 'X', 'priority' => 'urgent']);
		$this->assertSame('urgent', $row['priority']);
	}

	public function testRejectsControlCharactersInSingleLineFields(): void
	{
		foreach (['name', 'hint', 'subject'] as $field) {
			$payload = ['name' => 'Ok'];
			$payload[$field] = "bad\r\nvalue";
			$this->expectFieldError(
				fn () => $this->service()->create(7, $payload),
				$field,
				'invalid_characters'
			);
		}
		$this->assertSame([], $this->stored);
	}

	public function testBodyAllowsNewlinesRejectsNulAndOverlong(): void
	{
		$row = $this->service()->create(7, [
			'name' => 'Multi',
			'body' => "line one\nline two\r\nline three",
		]);
		$this->assertStringContainsString('line two', (string)$row['body']);

		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => 'Nul', 'body' => "a\0b"]),
			'body',
			'invalid_characters'
		);
		$this->expectFieldError(
			fn () => $this->service()->create(7, [
				'name' => 'Big',
				'body' => str_repeat('x', RequestTemplateService::MAX_BODY_BYTES + 1),
			]),
			'body',
			'body_too_long'
		);
	}

	public function testIsActiveStringFalseCoercesFalse(): void
	{
		$row = $this->service()->create(7, ['name' => 'Off', 'is_active' => 'false']);
		$this->assertFalse($row['is_active']);

		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => 'Bad', 'is_active' => 'yes']),
			'is_active',
			'invalid_is_active'
		);
	}

	public function testSortOrderStrictCoercionAndRange(): void
	{
		$row = $this->service()->create(7, ['name' => 'Ordered', 'sort_order' => '3']);
		$this->assertSame(3, $row['sort_order']);

		foreach (['9999999999', '-1', '1.5', true, 'abc'] as $bad) {
			$this->expectFieldError(
				fn () => $this->service()->create(7, ['name' => 'Bad' . md5((string)var_export($bad, true)), 'sort_order' => $bad]),
				'sort_order',
				'invalid_sort_order'
			);
		}
	}

	public function testLengthCaps(): void
	{
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => str_repeat('a', 101)]),
			'name',
			'name_too_long'
		);
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => 'Ok', 'hint' => str_repeat('a', 256)]),
			'hint',
			'hint_too_long'
		);
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => 'Ok', 'subject' => str_repeat('a', 256)]),
			'subject',
			'subject_too_long'
		);
	}

	public function testUpdateCrossProjectTemplateIsNotFound(): void
	{
		$row = $this->service()->create(7, ['name' => 'Mine']);
		try {
			$this->service()->update(8, (int)$row['id'], ['name' => 'Hijack']);
			$this->fail('cross-project update must not find the template');
		} catch (\Exception $e) {
			$this->assertSame('Template not found', $e->getMessage());
		}
	}

	public function testUpdatePartialKeepsOtherFields(): void
	{
		$row = $this->service()->create(7, ['name' => 'Keep', 'hint' => 'h', 'priority' => 'low']);
		$updated = $this->service()->update(7, (int)$row['id'], ['hint' => 'h2']);
		$this->assertSame('Keep', $updated['name']);
		$this->assertSame('h2', $updated['hint']);
		$this->assertSame('low', $updated['priority']);
	}

	public function testManageGateAppliesToCreateAndDelete(): void
	{
		$this->canManage = false;
		try {
			$this->service()->create(7, ['name' => 'Nope']);
			$this->fail('non-manager create must be denied');
		} catch (\Exception $e) {
			$this->assertSame('Access denied', $e->getMessage());
		}
	}

	public function testDeliveryIsActiveOnlyAndScopedToGivenProjects(): void
	{
		$this->service()->create(7, ['name' => 'B-second', 'sort_order' => 2]);
		$this->service()->create(7, ['name' => 'A-first', 'sort_order' => 1]);
		$this->service()->create(7, ['name' => 'Hidden', 'is_active' => 'false']);
		$this->service()->create(9, ['name' => 'Other project secret']);

		$delivered = $this->service()->listForSubmittableProjects([7]);
		$this->assertArrayHasKey(7, $delivered);
		$this->assertArrayNotHasKey(9, $delivered);
		$this->assertSame(['A-first', 'B-second'], array_column($delivered[7], 'name'));
		$this->assertSame(
			['id', 'name', 'hint', 'subject', 'body', 'category_key', 'priority'],
			array_keys($delivered[7][0])
		);
	}

	public function testDeliveryCapsAtFifty(): void
	{
		for ($i = 1; $i <= 3; $i++) {
			for ($j = 1; $j <= 20; $j++) {
				$this->service()->create($i, ['name' => 'P' . $i . '-' . $j]);
			}
		}
		$delivered = $this->service()->listForSubmittableProjects([1, 2, 3]);
		$total = 0;
		foreach ($delivered as $rows) {
			$total += count($rows);
		}
		$this->assertSame(50, $total);
	}

	public function testBoundarySizesSucceed(): void
	{
		$row = $this->service()->create(7, ['name' => str_repeat('a', 100)]);
		$this->assertSame(100, mb_strlen($row['name']));
		$row = $this->service()->create(7, [
			'name' => 'Max body',
			'body' => str_repeat('x', RequestTemplateService::MAX_BODY_BYTES),
		]);
		$this->assertSame(RequestTemplateService::MAX_BODY_BYTES, strlen((string)$row['body']));
		for ($i = 3; $i <= 25; $i++) {
			$this->service()->create(7, ['name' => 'T' . $i]);
		}
		$this->assertCount(25, $this->stored);
	}

	public function testUpdateWithoutRecognizedFieldsIsRejected(): void
	{
		$row = $this->service()->create(7, ['name' => 'Keep']);
		$before = $this->stored[(int)$row['id']]->getUpdatedAt();
		$this->expectFieldError(
			fn () => $this->service()->update(7, (int)$row['id'], ['created_by' => 'mallory']),
			'_',
			'no_changes'
		);
		$this->assertSame($before, $this->stored[(int)$row['id']]->getUpdatedAt());
	}

	public function testUpdateWithIdenticalValuesIsNoChanges(): void
	{
		// Audit S-9: normalized values equal to the stored row must not
		// bump updated_at (and therefore must not emit an update event).
		$row = $this->service()->create(7, ['name' => 'Same', 'hint' => 'h', 'sort_order' => 3]);
		$entity = $this->stored[(int)$row['id']];
		$before = $entity->getUpdatedAt();

		$this->expectFieldError(
			fn () => $this->service()->update(7, (int)$row['id'], [
				'name' => 'Same', 'hint' => 'h', 'sort_order' => '3', 'is_active' => true,
				'subject' => '', 'body' => null, 'category_key' => '', 'priority' => null,
			]),
			'_',
			'no_changes'
		);
		$this->assertSame($before, $entity->getUpdatedAt());
	}

	public function testRejectsC1AndBidiControlsButAcceptsUnicodeNames(): void
	{
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => "Bad\u{0085}name"]),
			'name',
			'invalid_characters'
		);
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => 'Ok', 'hint' => "Bad\u{202E}hint"]),
			'hint',
			'invalid_characters'
		);
		$row = $this->service()->create(7, ['name' => 'Café']);
		$this->assertSame('Café', $row['name']);
	}

	public function testDeleteReturnsDeletedName(): void
	{
		$row = $this->service()->create(7, ['name' => 'Equipment']);
		$name = $this->service()->delete(7, (int)$row['id']);
		$this->assertSame('Equipment', $name);
	}

	public function testUniqueViolationRaceMapsToNameExists(): void
	{
		$mapper = $this->createMock(RequestTemplateMapper::class);
		$mapper->method('countByProject')->willReturn(0);
		$mapper->method('findByProjectAndName')->willReturn(null);
		$dup = new class('Duplicate entry') extends DbException {
			public function getReason(): ?int
			{
				return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
		$mapper->method('insert')->willThrowException($dup);
		$svc = new RequestTemplateService(
			$mapper,
			$this->session,
			$this->permissions,
			$this->passthroughLock(),
			$this->projects,
			$this->categories,
			$this->createMock(LoggerInterface::class)
		);
		try {
			$svc->create(7, ['name' => 'Raced']);
			$this->fail('unique race must map to template_name_exists');
		} catch (ValidationException $e) {
			$this->assertSame('template_name_exists', $e->getErrorCode());
		}
	}

	public function testMutationsRunUnderProjectMembersLockKey(): void
	{
		$keys = [];
		$lock = $this->createMock(TicketWorkflowLock::class);
		$lock->method('withExclusiveKey')->willReturnCallback(
			function (string $key, callable $cb) use (&$keys) {
				$keys[] = $key;
				return $cb();
			}
		);
		$svc = $this->serviceWithLockAndLogger($lock, $this->createMock(LoggerInterface::class));
		$row = $svc->create(7, ['name' => 'Locked']);
		$svc->update(7, (int)$row['id'], ['hint' => 'h']);
		$svc->delete(7, (int)$row['id']);
		$this->assertSame([
			'ticketcheck_proj_members_7',
			'ticketcheck_proj_members_7',
			'ticketcheck_proj_members_7',
		], $keys);
	}

	public function testDeliveryByteBudgetTruncatesWithWarning(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('warning')
			->with(
				$this->stringContains('[request-templates]'),
				$this->callback(static fn (array $ctx): bool =>
					($ctx['byte_cap'] ?? null) === RequestTemplateService::MAX_DELIVERED_BYTES
					&& ($ctx['kept'] ?? null) === 4)
			);
		$svc = $this->serviceWithLockAndLogger($this->passthroughLock(), $logger);
		for ($i = 1; $i <= 5; $i++) {
			$svc->create(7, ['name' => 'B' . $i, 'body' => str_repeat('x', 60000)]);
		}
		$delivered = $svc->listForSubmittableProjects([7]);
		$this->assertCount(4, $delivered[7] ?? []);
	}

	public function testDeliveryByteCapHasNoFirstRowExemption(): void
	{
		// Audit S-7: a legacy/foreign row larger than the whole delivery
		// budget must not be delivered whole just for being first.
		$legacy = new RequestTemplate();
		$legacy->setId(999);
		$legacy->setProjectId(7);
		$legacy->setName('Legacy oversized');
		$legacy->setBody(str_repeat('x', RequestTemplateService::MAX_DELIVERED_BYTES + 1));
		$legacy->setSortOrder(0);
		$legacy->setIsActive(1);
		$this->stored[999] = $legacy;

		$this->assertSame([], $this->service()->listForSubmittableProjects([7]));
	}

	// ── P1 hardening (independent test-quality audit 2026-12-13) ──

	public function testSpecConstantsArePinned(): void
	{
		// Literal pins: changing a cap must break a test, not slide by.
		$this->assertSame(25, RequestTemplateService::MAX_PER_PROJECT);
		$this->assertSame(50, RequestTemplateService::MAX_DELIVERED);
		$this->assertSame(262144, RequestTemplateService::MAX_DELIVERED_BYTES);
		$this->assertSame(65536, RequestTemplateService::MAX_BODY_BYTES);
		$this->assertSame(9999, RequestTemplateService::MAX_SORT_ORDER);
	}

	public function testDeleteActuallyRemovesTheRow(): void
	{
		$row = $this->service()->create(7, ['name' => 'Equipment']);
		$id = (int)$row['id'];
		$this->assertArrayHasKey($id, $this->stored);
		$name = $this->service()->delete(7, $id);
		$this->assertSame('Equipment', $name);
		$this->assertArrayNotHasKey($id, $this->stored, 'delete() must remove the row from storage');
		$this->assertSame([], $this->service()->listForSubmittableProjects([7]));
	}

	public function testRenameToExistingNameRejectedButSelfRenameOk(): void
	{
		$a = $this->service()->create(7, ['name' => 'Alpha']);
		$b = $this->service()->create(7, ['name' => 'Beta']);

		try {
			$this->service()->update(7, (int)$b['id'], ['name' => 'Alpha']);
			$this->fail('rename onto an existing name must be rejected');
		} catch (ValidationException $e) {
			$this->assertSame('template_name_exists', $e->getErrorCode());
		}
		$this->assertSame('Beta', $this->stored[(int)$b['id']]->getName(), 'failed rename leaves row untouched');

		// Admin JS always resends the full payload incl. the current name;
		// keeping the same name must not be treated as a clash with itself.
		$updated = $this->service()->update(7, (int)$b['id'], ['name' => 'Beta', 'hint' => 'h2']);
		$this->assertSame('Beta', $updated['name']);
		$this->assertSame('h2', $updated['hint']);
		$this->assertSame('Alpha', $a['name']);
	}

	public function testUpdateAppliesEveryField(): void
	{
		$row = $this->service()->create(7, ['name' => 'Full']);
		$updated = $this->service()->update(7, (int)$row['id'], [
			'subject' => 'New subject',
			'body' => "line1\nline2",
			'category_key' => 'support',
			'priority' => 'urgent',
			'sort_order' => 9999,
			'is_active' => 'false',
		]);
		$this->assertSame('New subject', $updated['subject']);
		$this->assertSame("line1\nline2", $updated['body']);
		$this->assertSame('support', $updated['category_key']);
		$this->assertSame('urgent', $updated['priority']);
		$this->assertSame(9999, $updated['sort_order']);
		$this->assertFalse($updated['is_active']);
		$entity = $this->stored[(int)$row['id']];
		$this->assertSame('support', $entity->getCategoryKey());
		$this->assertSame(0, (int)$entity->getIsActive());
	}

	public function testUpdateValidatesFieldsToo(): void
	{
		$row = $this->service()->create(7, ['name' => 'Guarded']);
		$id = (int)$row['id'];
		$this->expectFieldError(fn () => $this->service()->update(7, $id, ['priority' => 'URGENT']), 'priority', 'invalid_priority');
		$this->expectFieldError(fn () => $this->service()->update(7, $id, ['category_key' => 'nope']), 'category_key', 'invalid_category_key');
		$this->expectFieldError(fn () => $this->service()->update(7, $id, ['body' => "a\x01b"]), 'body', 'invalid_characters');
		$this->expectFieldError(fn () => $this->service()->update(7, $id, ['sort_order' => 10000]), 'sort_order', 'invalid_sort_order');
		$this->assertSame('Guarded', $this->stored[$id]->getName());
	}

	public function testEmptyStringClearsNullableFieldsOnUpdate(): void
	{
		$row = $this->service()->create(7, [
			'name' => 'Clearable',
			'hint' => 'h',
			'subject' => 's',
			'body' => 'b',
			'category_key' => 'general',
			'priority' => 'high',
		]);
		// The admin dialog sends '' for "none/clear" on these fields.
		$updated = $this->service()->update(7, (int)$row['id'], [
			'hint' => '', 'subject' => '', 'body' => '', 'category_key' => '', 'priority' => '',
		]);
		$this->assertNull($updated['hint']);
		$this->assertNull($updated['subject']);
		$this->assertNull($updated['body']);
		$this->assertNull($updated['category_key']);
		$this->assertNull($updated['priority']);
	}

	public function testManageGateAppliesToUpdateAndDeleteNotJustCreate(): void
	{
		$row = $this->service()->create(7, ['name' => 'Gated']);
		$id = (int)$row['id'];
		$this->canManage = false;
		foreach ([
			fn () => $this->service()->update(7, $id, ['hint' => 'x']),
			fn () => $this->service()->delete(7, $id),
		] as $attempt) {
			try {
				$attempt();
				$this->fail('non-manager mutation must be denied');
			} catch (\Exception $e) {
				$this->assertSame('Access denied', $e->getMessage());
			}
		}
		$this->assertArrayHasKey($id, $this->stored, 'denied mutations leave the row intact');
	}

	public function testGuestAndMissingProjectGates(): void
	{
		$this->guest = true;
		try {
			$this->service()->create(7, ['name' => 'GuestAttempt']);
			$this->fail('guest create must be denied');
		} catch (\Exception $e) {
			$this->assertSame('Access denied', $e->getMessage());
		}

		$this->guest = false;
		$this->projectExists = false;
		try {
			$this->service()->create(7, ['name' => 'NoProject']);
			$this->fail('missing project must be rejected');
		} catch (\Exception $e) {
			$this->assertSame('Project not found', $e->getMessage());
		}
		$this->assertSame([], $this->stored);
	}

	public function testMultibyteNameLengthCountsCharactersNotBytes(): void
	{
		// 100 × 'é' = 200 bytes but 100 characters → legal; 101 → too long.
		// A strlen() mutation would fail the first assertion.
		$row = $this->service()->create(7, ['name' => str_repeat('é', 100)]);
		$this->assertSame(100, mb_strlen($row['name']));
		$this->expectFieldError(
			fn () => $this->service()->create(7, ['name' => str_repeat('é', 101)]),
			'name',
			'name_too_long'
		);
	}

	public function testSingleControlCharsRejectedPerField(): void
	{
		// Each control class alone (not only combined CRLF).
		foreach (["a\rb", "a\nb", "a\0b", "a\x7Fb", "a\u{0085}b", "a\u{2028}b", "a\u{2066}b"] as $bad) {
			foreach (['name', 'hint', 'subject'] as $field) {
				$payload = ['name' => 'Ok'];
				$payload[$field] = $bad;
				$this->expectFieldError(
					fn () => $this->service()->create(7, $payload),
					$field,
					'invalid_characters'
				);
			}
		}
		$this->assertSame([], $this->stored);
	}

	public function testIsActiveVariantMatrix(): void
	{
		foreach ([true, 1, '1', 'true', 'TRUE', ' true '] as $i => $good) {
			$row = $this->service()->create(7, ['name' => 'On' . $i, 'is_active' => $good]);
			$this->assertTrue($row['is_active'], var_export($good, true));
		}
		foreach ([false, 0, '0', 'false', 'FALSE', ' false '] as $i => $good) {
			$row = $this->service()->create(7, ['name' => 'Off' . $i, 'is_active' => $good]);
			$this->assertFalse($row['is_active'], var_export($good, true));
		}
		foreach (['yes', 'on', 2, '', [], 'enabled'] as $bad) {
			$this->expectFieldError(
				fn () => $this->service()->create(7, ['name' => 'Bad', 'is_active' => $bad]),
				'is_active',
				'invalid_is_active'
			);
		}
	}

	// ── Security-audit regressions (2026-12-13) ──

	public function testNameClashIsCaseAndUnicodeNormalized(): void
	{
		// S-2: binary-collation engines would let these coexist via the DB
		// unique index alone; the service must refuse under the lock.
		$this->service()->create(7, ['name' => 'Equipment']);
		foreach (['equipment', 'EQUIPMENT', '  Equipment  '] as $variant) {
			try {
				$this->service()->create(7, ['name' => $variant]);
				$this->fail('normalized duplicate must be rejected: ' . $variant);
			} catch (ValidationException $e) {
				$this->assertSame('template_name_exists', $e->getErrorCode());
			}
		}
		// NFC (composed é) vs NFD (e + combining acute) — same visible name.
		$this->service()->create(7, ['name' => "Caf\u{00E9}"]);
		try {
			$this->service()->create(7, ['name' => "Cafe\u{0301}"]);
			$this->fail('NFC/NFD duplicate must be rejected');
		} catch (ValidationException $e) {
			$this->assertSame('template_name_exists', $e->getErrorCode());
		}
		// Rename onto a case-variant of ANOTHER template clashes; onto a
		// case-variant of ITSELF does not.
		$row = $this->service()->create(7, ['name' => 'Beta']);
		try {
			$this->service()->update(7, (int)$row['id'], ['name' => 'equipment']);
			$this->fail('rename to normalized clash must be rejected');
		} catch (ValidationException $e) {
			$this->assertSame('template_name_exists', $e->getErrorCode());
		}
		$renamed = $this->service()->update(7, (int)$row['id'], ['name' => 'BETA']);
		$this->assertSame('BETA', $renamed['name']);
	}

	public function testBodyRejectsBidiAndLineSeparatorSpoofChars(): void
	{
		// S-1: bodies flow into ticket descriptions shown to staff —
		// bidi overrides / line separators are visual-spoofing vectors.
		// SF-4: directional marks (LRM/RLM/ALM), word joiner and BOM join
		// the set; ZWJ/ZWNJ stay allowed for legitimate scripts/emoji.
		foreach (["a\u{202E}b", "a\u{2028}b", "a\u{2029}b", "a\u{2066}b", "a\u{0085}b",
			"a\u{200E}b", "a\u{200F}b", "a\u{061C}b", "a\u{2060}b", "a\u{FEFF}b"] as $bad) {
			$this->expectFieldError(
				fn () => $this->service()->create(7, ['name' => 'Ok', 'body' => $bad]),
				'body',
				'invalid_characters'
			);
		}
		$this->assertSame([], $this->stored);
	}

	public function testNameRejectsDirectionalMarksButAllowsJoiners(): void
	{
		// SF-4: invisible directional marks in picker/admin names are
		// visual-spoofing vectors; ZWJ (emoji sequences) and ZWNJ
		// (Persian/Arabic shaping) remain legitimate.
		foreach (["a\u{200E}b", "a\u{200F}b", "a\u{061C}b", "a\u{2060}b", "a\u{FEFF}b"] as $bad) {
			$this->expectFieldError(
				fn () => $this->service()->create(7, ['name' => $bad]),
				'name',
				'invalid_characters'
			);
		}
		$this->assertSame([], $this->stored);
		$ok = $this->service()->create(7, ['name' => "Family \u{1F468}\u{200D}\u{1F469}"]);
		$this->assertSame("Family \u{1F468}\u{200D}\u{1F469}", $ok['name']);
	}

	public function testTransferMergeTargetIdentityRevalidatesUnderLock(): void
	{
		// SF-1: a merge update planned against (project 7, 'Equipment')
		// must abort at apply if the target row was renamed or deleted
		// between plan and apply — never silently write onto the wrong
		// row or update 0 rows while counting "updated".
		$created = $this->service()->create(7, ['name' => 'Equipment']);
		$targetPk = ['id' => (int)$created['id']];
		$bundleRow = ['name' => 'Equipment'];

		$this->assertNull(
			$this->service()->assertTransferMergeTargetIdentity($targetPk, $bundleRow, 7),
			'intact target passes'
		);

		// Concurrent rename of the planned target.
		$stored = $this->stored[(int)$created['id']];
		$stored->setName('Misc');
		$this->assertSame(
			'template_name_exists',
			$this->service()->assertTransferMergeTargetIdentity($targetPk, $bundleRow, 7),
			'renamed target aborts'
		);

		// Target deleted between plan and apply.
		unset($this->stored[(int)$created['id']]);
		$this->assertSame(
			'template_not_found',
			$this->service()->assertTransferMergeTargetIdentity($targetPk, $bundleRow, 7),
			'deleted target aborts'
		);
	}

	public function testCreateAuthorizesBeforeValidating(): void
	{
		// S-4: an unauthorized caller gets the gate error even with an
		// invalid payload (no validation/category oracle).
		$this->canManage = false;
		try {
			$this->service()->create(7, ['name' => "bad\r\nname", 'category_key' => 'nope']);
			$this->fail('gate must fire first');
		} catch (\Exception $e) {
			$this->assertSame('Access denied', $e->getMessage());
		}
	}

	// ── Config-transfer import validation (audit MF-1) ──

	/** @return array<string,mixed> */
	private function validTransferRow(array $overrides = []): array
	{
		return array_merge([
			'id' => 42,
			'project_id' => 7,
			'name' => 'Equipment',
			'hint' => 'New hardware',
			'subject' => 'New equipment request',
			'body' => "Please provide the following\n- asset tag",
			'category_key' => 'general',
			'priority' => 'high',
			'sort_order' => 10,
			'is_active' => 1,
			'created_by' => 'boss',
			'created_at' => '2026-12-12 10:00:00',
			'updated_at' => '2026-12-12 11:00:00',
		], $overrides);
	}

	public function testTransferRowAcceptsCanonicalStoredRow(): void
	{
		$this->assertNull($this->service()->validateTransferRow($this->validTransferRow()));
		$this->assertNull($this->service()->validateTransferRow($this->validTransferRow([
			'hint' => null, 'subject' => null, 'body' => null,
			'category_key' => null, 'priority' => null, 'is_active' => '0',
			'created_at' => '2026-12-12T10:00:00+01:00',
			'updated_at' => '2026-12-12T11:00:00+01:00',
		])));
	}

	public function testTransferRowRejectsOnlineInvariantViolations(): void
	{
		$svc = $this->service();
		$cases = [
			[['body' => "ok\u{202E}spoof"], 'invalid_characters'],
			[['name' => "bad\r\nname"], 'invalid_characters'],
			[['name' => ' Equipment '], 'invalid_characters'],
			[['hint' => ' untrimmed'], 'invalid_characters'],
			[['body' => str_repeat('x', 65537)], 'body_too_long'],
			[['name' => str_repeat('x', 101)], 'name_too_long'],
			[['priority' => 'URGENT'], 'invalid_priority'],
			[['category_key' => 'nope'], 'invalid_category_key'],
			[['sort_order' => 10000], 'invalid_sort_order'],
			[['is_active' => true], 'invalid_is_active'],
			[['is_active' => 2], 'invalid_is_active'],
			[['hint' => ''], 'invalid_transfer_row'],
			[['unknown_column' => 'x'], 'invalid_transfer_row'],
			[['created_by' => str_repeat('x', 65)], 'invalid_created_by'],
			[['created_by' => "bad\nuid"], 'invalid_created_by'],
			[['created_at' => 'not-a-date'], 'invalid_timestamp'],
			[['created_at' => '2026-02-31 10:00:00'], 'invalid_timestamp'],
			[['updated_at' => '2026-12-12 09:00:00'], 'invalid_timestamp'],
		];
		foreach ($cases as [$overrides, $code]) {
			$this->assertSame($code, $svc->validateTransferRow($this->validTransferRow($overrides)), json_encode($overrides));
		}

		$missing = $this->validTransferRow();
		unset($missing['body']);
		$this->assertSame('invalid_transfer_row', $svc->validateTransferRow($missing));
	}

	public function testTransferRowMergeClashChecksStoredNormalizedNames(): void
	{
		$this->service()->create(70, ['name' => 'Equipment']);
		$svc = $this->service();
		$row = $this->validTransferRow(['project_id' => 7]);

		// Exact natural-key hit = the merge update target → allowed.
		$this->assertNull($svc->validateTransferRow($row, 70, true));
		// Case variant of a stored row would slip past a binary-collation
		// unique index → rejected in merge mode.
		$variant = $this->validTransferRow(['project_id' => 7, 'name' => 'equipment']);
		$this->assertSame('template_name_exists', $svc->validateTransferRow($variant, 70, true));
		// Replace mode wipes first → no stored-row clash check.
		$this->assertNull($svc->validateTransferRow($variant, 70, false));
	}

	public function testTransferRowMergeClashRunsForStringTypedTargetIds(): void
	{
		// Audit MF-1 regression: production planner mapped ids arrive as
		// strings on PostgreSQL ("70"), planned-new parents as 'new:N'.
		// The clash check must run for digit strings and skip (not crash
		// or silently pass a real clash) for placeholders.
		$this->service()->create(70, ['name' => 'Equipment']);
		$svc = $this->service();
		$variant = $this->validTransferRow(['project_id' => 7, 'name' => 'equipment']);

		$this->assertSame('template_name_exists', $svc->validateTransferRow($variant, '70', true));
		$this->assertSame('template_name_exists', $svc->validateTransferRow($variant, ' 70 ', true));
		$this->assertNull($svc->validateTransferRow($variant, 'new:0', true));

		// Apply-time insert semantics: an exact stored match is a clash
		// too (the row was planned as insert, so the stored row appeared
		// after planning — an online create beat the import to it).
		$exact = $this->validTransferRow(['project_id' => 7, 'name' => 'Equipment']);
		$this->assertNull($svc->validateTransferRow($exact, '70', true));
		$this->assertSame(
			'template_name_exists',
			$svc->validateTransferRow($exact, '70', true, [], true)
		);
	}

	public function testTransferRowAcceptsBundleCarriedCategoryKeys(): void
	{
		$svc = $this->service();
		$row = $this->validTransferRow(['category_key' => 'payroll']);

		// Unknown to the target registry → rejected without bundle keys…
		$this->assertSame('invalid_category_key', $svc->validateTransferRow($row));
		// …accepted when the bundle itself carries the category row (SF3).
		$this->assertNull($svc->validateTransferRow($row, null, false, ['payroll']));
		// A different bundle key does not help.
		$this->assertSame('invalid_category_key', $svc->validateTransferRow($row, null, false, ['other']));
	}

	public function testTransferCapReachedReflectsStoredCount(): void
	{
		$svc = $this->service();
		for ($i = 1; $i <= 25; $i++) {
			$svc->create(7, ['name' => 'Cap T' . $i]);
		}
		$this->assertTrue($svc->transferCapReached(7));
		$this->assertFalse($svc->transferCapReached(8));
		$this->assertFalse($svc->transferCapReached(0));
	}

	public function testUniqueViolationMessageFallbackMapsToNameExists(): void
	{
		// Drivers that report no typed reason must still map to the
		// name_exists 409 via SQLSTATE/vendor markers (audit SF).
		$mapper = $this->createMock(RequestTemplateMapper::class);
		$mapper->method('countByProject')->willReturn(0);
		$mapper->method('findByProjectAndName')->willReturn(null);
		$dup = new class('SQLSTATE[23505]: Unique violation') extends DbException {
			public function getReason(): ?int
			{
				return null;
			}
		};
		$mapper->method('insert')->willThrowException($dup);
		$svc = new RequestTemplateService(
			$mapper,
			$this->session,
			$this->permissions,
			$this->passthroughLock(),
			$this->projects,
			$this->categories,
			$this->createMock(LoggerInterface::class)
		);
		try {
			$svc->create(7, ['name' => 'Raced']);
			$this->fail('message-only unique violation must map to template_name_exists');
		} catch (ValidationException $e) {
			$this->assertSame('template_name_exists', $e->getErrorCode());
		}
	}
}
