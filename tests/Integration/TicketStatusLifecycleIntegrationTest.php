<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\TicketStatusService;
use Test\TestCase;

/**
 * Row-level matrix proof for the dynamic status registry (FM-01/FM-03/
 * FM-04, MH-01/MH-03/MH-05, MH-13 import validation) against the real
 * service + database: builtin seed rows and their protections, custom
 * status CRUD/reorder/delete-with-reassign, export/import round trip
 * and import validation rejections.
 */
class TicketStatusLifecycleIntegrationTest extends TestCase
{
	private TicketStatusService $statuses;
	private TicketMapper $tickets;

	/** @var list<string> */
	private array $createdKeys = [];
	/** @var list<int> */
	private array $ticketIds = [];
	/** @var list<string>|null */
	private ?array $originalOrder = null;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->statuses = \OC::$server->get(TicketStatusService::class);
		$this->tickets = \OC::$server->get(TicketMapper::class);
		if ($this->originalOrder === null) {
			$this->originalOrder = $this->statuses->keys(true);
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->ticketIds as $id) {
			try { $this->tickets->delete($this->tickets->find($id)); } catch (\Throwable $e) {
			}
		}
		foreach ($this->createdKeys as $key) {
			try { $this->statuses->deleteStatus($key); } catch (\Throwable $e) {
			}
		}
		if ($this->originalOrder !== null) {
			try { $this->statuses->reorder($this->originalOrder); } catch (\Throwable $e) {
			}
		}
		parent::tearDown();
	}

	private function makeTicket(string $status): Ticket
	{
		$t = new Ticket();
		$t->setTicketNumber('HD-SLC-' . bin2hex(random_bytes(4)));
		$t->setTitle('Scratch status lifecycle');
		$t->setDescription('Scratch status lifecycle');
		$t->setCustomerEmail('scratch-' . bin2hex(random_bytes(3)) . '@example.invalid');
		$t->setCustomerName('Scratch Tester');
		$t->setCategory(Ticket::CATEGORY_GENERAL);
		$t->setPriority(Ticket::PRIORITY_NORMAL);
		$t->setStatus($status);
		$t->setCreatedAt(new \DateTime());
		$t->setUpdatedAt(new \DateTime());
		$t->setCreatedBy('scratch-staff');
		$t->setCreatedByGuest(false);
		$saved = $this->tickets->insert($t);
		$this->ticketIds[] = (int)$saved->getId();
		return $saved;
	}

	private function createCustom(string $label, string $stateClass = 'open'): array
	{
		$status = $this->statuses->createStatus([
			'labels' => ['en' => $label],
			'stateClass' => $stateClass,
		], 'en');
		$this->createdKeys[] = $status['key'];
		return $status;
	}

	public function testBuiltinRowsExistWithProtectedShape(): void
	{
		$map = $this->statuses->map();
		foreach (['new', 'in_progress', 'waiting', 'done'] as $builtin) {
			$this->assertArrayHasKey($builtin, $map, "builtin $builtin missing");
			$this->assertTrue($map[$builtin]->getBuiltin(), "builtin $builtin not flagged builtin");
			$this->assertTrue($map[$builtin]->getIsEnabled(), "builtin $builtin must be enabled");
		}
		$this->assertSame('closed', $this->statuses->stateClassFor('done'));
		$this->assertSame('open', $this->statuses->stateClassFor('new'));
		$this->assertSame('waiting', $this->statuses->stateClassFor('waiting'));
	}

	public function testBuiltinProtectionsHold(): void
	{
		try {
			$this->statuses->deleteStatus('done');
			$this->fail('builtin delete must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('builtin_status_cannot_be_deleted', $e->getMessage());
		}
		try {
			$this->statuses->updateStatus('done', ['enabled' => false], 'en');
			$this->fail('builtin disable must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('builtin_status_cannot_be_disabled', $e->getMessage());
		}
		try {
			$this->statuses->updateStatus('new', ['stateClass' => 'closed'], 'en');
			$this->fail('builtin state class mutation must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('state_class_immutable', $e->getMessage());
		}
	}

	public function testCustomStatusFullLifecycle(): void
	{
		$created = $this->createCustom('Matrix Proof Open');
		$this->assertNotEmpty($created['key']);
		$key = $created['key'];

		$dtos = $this->statuses->listDtos('en');
		$keys = array_column($dtos, 'key');
		$this->assertContains($key, $keys);

		$updated = $this->statuses->updateStatus($key, ['labels' => ['en' => 'Matrix Proof Renamed']], 'en');
		$this->assertSame('Matrix Proof Renamed', $updated['labels']['en'] ?? $updated['label'] ?? null);

		// reorder: move the custom key to the front, then prove positions follow the key order
		$order = $this->statuses->keys(true);
		$order = array_values(array_diff($order, [$key]));
		array_unshift($order, $key);
		$this->statuses->reorder($order);
		$this->assertSame($key, $this->statuses->keys(true)[0]);

		// open-state membership: custom open status must appear in openKeys, not closedKeys
		$this->assertContains($key, $this->statuses->openKeys(false));
		$this->assertNotContains($key, $this->statuses->closedKeys(false));

		// unused custom status deletes without reassign
		$result = $this->statuses->deleteStatus($key);
		$this->assertSame(0, $result['reassigned']);
		$this->assertNotContains($key, $this->statuses->keys(true));
		$this->createdKeys = array_values(array_diff($this->createdKeys, [$key]));
	}

	public function testDeleteInUseRequiresAndAppliesReassignment(): void
	{
		$created = $this->createCustom('Matrix Proof Inuse');
		$key = $created['key'];
		$ticket = $this->makeTicket($key);

		try {
			$this->statuses->deleteStatus($key);
			$this->fail('delete of in-use status without reassign must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('status_reassign_required', $e->getMessage());
		}

		try {
			$this->statuses->deleteStatus($key, $key);
			$this->fail('self-reassign must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('invalid_reassign_target', $e->getMessage());
		}

		$result = $this->statuses->deleteStatus($key, 'new');
		$this->assertSame(1, $result['reassigned']);
		$fresh = $this->tickets->find((int)$ticket->getId());
		$this->assertSame('new', $fresh->getStatus());
		$this->createdKeys = array_values(array_diff($this->createdKeys, [$key]));
	}

	public function testExportImportRoundTripPreservesCustomStatuses(): void
	{
		$created = $this->createCustom('Matrix Proof Export');
		$key = $created['key'];

		$snapshot = $this->statuses->exportSnapshot('en');
		$this->assertArrayHasKey('statuses', $snapshot);
		$exportedKeys = array_column($snapshot['statuses'], 'key');
		$this->assertContains($key, $exportedKeys);
		foreach (['new', 'in_progress', 'waiting', 'done'] as $builtin) {
			$this->assertContains($builtin, $exportedKeys);
		}

		// delete the custom status, then prove import restores it
		$this->statuses->deleteStatus($key);
		$this->assertNotContains($key, $this->statuses->keys(true));
		$result = $this->statuses->importSnapshot($snapshot, 'en');
		$this->assertGreaterThanOrEqual(1, (int)($result['created'] ?? 0) + (int)($result['updated'] ?? 0));
		$this->assertContains($key, $this->statuses->keys(true));
	}

	public function testImportValidationRejections(): void
	{
		try {
			$this->statuses->importSnapshot(['statuses' => 'not-a-list'], 'en');
			$this->fail('non-list payload must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('invalid_import_payload', $e->getMessage());
		}
		try {
			$this->statuses->importSnapshot(['statuses' => [['key' => 'EVIL KEY!!', 'stateClass' => 'open', 'labels' => ['en' => 'x']]]], 'en');
			$this->fail('invalid key characters must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('invalid_status_key', $e->getMessage());
		}
		// legacy alias keys in imports normalize to their canonical builtin:
		// they must never create a duplicate row — 'closed' becomes a 'done' update.
		$before = count($this->statuses->keys(true));
		$result = $this->statuses->importSnapshot(['statuses' => [['key' => 'closed', 'stateClass' => 'closed', 'labels' => ['en' => 'Done']]]], 'en');
		$this->assertSame(0, (int)($result['created'] ?? 0), 'alias import must not create rows');
		$this->assertSame($before, count($this->statuses->keys(true)), 'alias import must not grow the registry');
		$this->assertNotContains('closed', $this->statuses->keys(true));
	}

	public function testLegacyAliasNormalization(): void
	{
		$this->assertSame('done', $this->statuses->normalizeKey('closed'));
		$this->assertSame('done', $this->statuses->normalizeKey('resolved'));
		$this->assertSame('in_progress', $this->statuses->normalizeKey('working'));
		$this->assertSame('waiting', $this->statuses->normalizeKey('waiting_customer'));
	}

	public function testReorderRejectsUnknownKeys(): void
	{
		$order = $this->statuses->keys(true);
		$order[] = 'ghost_status_never_existed';
		try {
			$this->statuses->reorder($order);
			$this->fail('reorder with unknown key must throw');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('invalid_status_order', $e->getMessage());
		}
	}

	public function testCustomClosedStatusJoinsClosedLifecycle(): void
	{
		$created = $this->createCustom('Matrix Proof Done Clone', 'closed');
		$key = $created['key'];
		$this->assertContains($key, $this->statuses->closedKeys(false));
		$this->assertTrue($this->statuses->isClosedKey($key));
		$this->assertFalse($this->statuses->isOpenKey($key));
	}
}
