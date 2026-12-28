<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use PHPUnit\Framework\TestCase;

final class OutboundMailBudgetServiceTest extends TestCase
{
	public function testSuccessfulReserveWritesEventAndEveryConditionalBudgetInOneTransaction(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturn(false);
		$outbox->expects(self::once())->method('beginTransaction');
		$outbox->expects(self::once())->method('commit');
		$outbox->expects(self::never())->method('rollBack');

		$eventRow = null;
		$outbox->expects(self::once())->method('insertOutboundBudgetEvent')
			->willReturnCallback(static function (string $key, string $payload, string $now) use (&$eventRow): bool {
				$eventRow = [$key, json_decode($payload, true), $now];
				return true;
			});

		$increments = [];
		$outbox->expects(self::exactly(5))->method('incrementOutboundBudgetCounterWithinLimit')
			->willReturnCallback(static function (string $key, string $payload, int $limit, string $now) use (&$increments): bool {
				$increments[] = [$key, json_decode($payload, true), $limit, $now];
				return true;
			});

		$service = new OutboundMailBudgetService($outbox);
		$token = $service->reserve('ticket_created', 'actor:staff-1', 'Customer@Example.ORG', 'edge-1', 'ticket', 42);

		self::assertNotNull($token);
		self::assertStringStartsWith('ombe:', $token);
		self::assertSame(61, strlen($token), 'event keys must fit the existing varchar(64) idempotency_key contract without truncation');
		self::assertSame($token, $eventRow[0]);
		$eventPayload = $eventRow[1];
		self::assertSame('event', $eventPayload['ledger']);
		self::assertSame('ticket_created', $eventPayload['kind']);
		self::assertSame(hash('sha256', 'actor:staff-1'), $eventPayload['actor_hash']);
		self::assertSame(hash('sha256', 'customer@example.org'), $eventPayload['recipient_hash']);
		self::assertSame('ticket', $eventPayload['entity_type']);
		self::assertSame(42, $eventPayload['entity_id']);
		self::assertCount(5, $eventPayload['counter_keys']);
		foreach ($eventPayload['counter_keys'] as $counterKey) {
			self::assertMatchesRegularExpression('/^ombg:[0-9a-f]{56}$/', $counterKey, 'counter keys must fit the same varchar(64) unique-key contract');
			self::assertSame(61, strlen($counterKey));
		}
		self::assertStringNotContainsString('Customer@Example.ORG', json_encode($eventPayload) ?: '');
		self::assertStringNotContainsString('actor:staff-1', json_encode($eventPayload) ?: '');
		self::assertSame(['entity_day', 'pair_hour', 'recipient_hour', 'actor_hour', 'actor_day'], array_column(array_column($increments, 1), 'dimension'));
		self::assertSame([
			OutboundMailBudgetService::MAX_PER_ENTITY_DAY,
			OutboundMailBudgetService::MAX_PER_ACTOR_RECIPIENT_HOUR,
			OutboundMailBudgetService::MAX_PER_RECIPIENT_HOUR,
			OutboundMailBudgetService::MAX_PER_ACTOR_HOUR,
			OutboundMailBudgetService::MAX_PER_ACTOR_DAY,
		], array_column($increments, 2), 'each dimension must pass its own atomic budget edge to the mapper');
		foreach ($increments as [, $payload]) {
			self::assertSame('budget', $payload['ledger']);
			self::assertArrayHasKey('window_key', $payload);
		}
	}

	public function testReserveWithoutEntityUsesFourActorRecipientBudgets(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturn(false);
		$outbox->method('insertOutboundBudgetEvent')->willReturn(true);
		$windows = [];
		$outbox->expects(self::exactly(4))->method('incrementOutboundBudgetCounterWithinLimit')
			->willReturnCallback(static function (string $key, string $payload) use (&$windows): bool {
				$decoded = json_decode($payload, true);
				$windows[] = $decoded['dimension'];
				return true;
			});

		self::assertNotNull((new OutboundMailBudgetService($outbox))->reserve('system_notice', 'system:cron', 'ops@example.org', 'edge-no-entity'));
		self::assertSame(['pair_hour', 'recipient_hour', 'actor_hour', 'actor_day'], $windows);
	}

	public function testExternalCustomerLegKeepsOuterBudgetsWithoutPairCap(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturn(false);
		$outbox->method('insertOutboundBudgetEvent')->willReturn(true);
		$windows = [];
		$outbox->expects(self::exactly(4))->method('incrementOutboundBudgetCounterWithinLimit')
			->willReturnCallback(static function (string $key, string $payload) use (&$windows): bool {
				$decoded = json_decode($payload, true);
				$windows[] = $decoded['dimension'];
				return true;
			});

		self::assertNotNull((new OutboundMailBudgetService($outbox))->reserve(
			OutboundMailBudgetService::KIND_EXTERNAL_CUSTOMER_LEG,
			'system:unauthenticated',
			'customer@example.org',
			'external-edge',
			'ticket',
			55,
		));
		self::assertSame(['entity_day', 'recipient_hour', 'actor_hour', 'actor_day'], $windows, 'the documented external-leg cap layers must not be tightened by the generic actor-recipient pair cap');
	}

	public function testExactDuplicateRollsBackBeforeAnyCounterSpend(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturn(false);
		$outbox->expects(self::once())->method('beginTransaction');
		$outbox->expects(self::once())->method('rollBack');
		$outbox->expects(self::never())->method('commit');
		$outbox->method('insertOutboundBudgetEvent')->willReturn(false);
		$outbox->expects(self::never())->method('incrementOutboundBudgetCounterWithinLimit');

		self::assertNull((new OutboundMailBudgetService($outbox))->reserve('ticket_created', 'actor:staff-1', 'customer@example.org', 'same-edge'));
	}

	public function testOverBudgetRollsBackTheWholeReservation(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturn(false);
		$outbox->expects(self::once())->method('beginTransaction');
		$outbox->expects(self::once())->method('rollBack');
		$outbox->expects(self::never())->method('commit');
		$outbox->method('insertOutboundBudgetEvent')->willReturn(true);
		$outbox->expects(self::once())->method('incrementOutboundBudgetCounterWithinLimit')->willReturn(false);

		self::assertNull((new OutboundMailBudgetService($outbox))->reserve('ticket_created', 'actor:staff-1', 'customer@example.org', 'over-budget'));
	}

	public function testOuterTransactionIsFailClosedBeforeDurableWrites(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturn(true);
		$outbox->expects(self::never())->method('beginTransaction');
		$outbox->expects(self::never())->method('insertOutboundBudgetEvent');
		$outbox->expects(self::never())->method('incrementOutboundBudgetCounterWithinLimit');

		self::assertNull((new OutboundMailBudgetService($outbox))->reserve('ticket_created', 'actor:staff-1', 'customer@example.org', 'outer-transaction'));
	}

	public function testStorageFailureIsFailClosedAndDoesNotThrowIntoCallerWorkflow(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturnOnConsecutiveCalls(false, true);
		$outbox->method('insertOutboundBudgetEvent')->willThrowException(new \RuntimeException('db down'));
		$outbox->expects(self::once())->method('rollBack');

		self::assertNull((new OutboundMailBudgetService($outbox))->reserve('ticket_created', 'actor:staff-1', 'customer@example.org', 'db-down'));
	}

	public function testReleaseDecrementsEveryRecordedCounterAndDeletesOnlyTheExactEvent(): void
	{
		$row = new MailOutbox();
		$row->setTemplate(OutboundMailBudgetService::EVENT_TEMPLATE);
		$row->setPayload(json_encode([
			'ledger' => 'event',
			'counter_keys' => ['ombg:counter-a', 'ombg:counter-b'],
		]) ?: '{}');
		$token = OutboundMailBudgetService::eventKeyForHash(hash('sha256', 'release-event'));

		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByIdempotencyKey')->with($token)->willReturn($row);
		$outbox->method('inTransaction')->willReturn(false);
		$outbox->expects(self::once())->method('beginTransaction');
		$outbox->expects(self::once())->method('commit');
		$outbox->expects(self::once())->method('deleteOutboundBudgetEvent')->with($token)->willReturn(true);
		$decremented = [];
		$outbox->expects(self::exactly(2))->method('decrementOutboundBudgetCounter')
			->willReturnCallback(static function (string $key) use (&$decremented): void {
				$decremented[] = $key;
			});

		(new OutboundMailBudgetService($outbox))->release($token);
		self::assertSame(['ombg:counter-a', 'ombg:counter-b'], $decremented);
	}

	public function testReleaseRefundsNothingWhenTheExactEdgeDeleteRaceIsLost(): void
	{
		$row = new MailOutbox();
		$row->setTemplate(OutboundMailBudgetService::EVENT_TEMPLATE);
		$row->setPayload(json_encode([
			'ledger' => 'event',
			'counter_keys' => ['ombg:counter-a'],
		]) ?: '{}');
		$token = OutboundMailBudgetService::eventKeyForHash(hash('sha256', 'release-race'));

		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByIdempotencyKey')->with($token)->willReturn($row);
		$outbox->method('inTransaction')->willReturn(false);
		$outbox->method('deleteOutboundBudgetEvent')->with($token)->willReturn(false);
		$outbox->expects(self::never())->method('decrementOutboundBudgetCounter');

		(new OutboundMailBudgetService($outbox))->release($token);
	}

	public function testReleaseRefusesForeignOrMalformedRowsBeforeAnyLookup(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->expects(self::never())->method('findByIdempotencyKey');
		$outbox->expects(self::never())->method('deleteOutboundBudgetEvent');

		$service = new OutboundMailBudgetService($outbox);
		$service->release('custmail:not-a-budget-row');
		$service->release('ombe:not-hex');
	}

	public function testVerifyQueuedRefusesARollbackableOuterTransactionBeforeConsumption(): void
	{
		$token = OutboundMailBudgetService::eventKeyForHash(hash('sha256', 'outer-verify'));
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('inTransaction')->willReturn(true);
		$outbox->expects(self::never())->method('consumeOutboundBudgetEvent');

		self::assertFalse((new OutboundMailBudgetService($outbox))->verifyQueued($token));
	}

	public function testVerifyQueuedAtomicallyConsumesAnExactEventRowExactlyOnce(): void
	{
		$existing = OutboundMailBudgetService::eventKeyForHash(hash('sha256', 'exists'));
		$missing = OutboundMailBudgetService::eventKeyForHash(hash('sha256', 'missing'));
		$consumed = false;
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->expects(self::exactly(3))->method('consumeOutboundBudgetEvent')
			->willReturnCallback(static function (string $key) use (&$consumed, $existing): bool {
				if ($key !== $existing || $consumed) {
					return false;
				}
				$consumed = true;
				return true;
			});
		$service = new OutboundMailBudgetService($outbox);

		self::assertTrue($service->verifyQueued($existing), 'first pre-dispatch proof consumes the reservation');
		self::assertFalse($service->verifyQueued($existing), 'a retry after uncertain bookkeeping cannot reuse the consumed edge');
		self::assertFalse($service->verifyQueued($missing));
		self::assertFalse($service->verifyQueued(''));
		self::assertFalse($service->verifyQueued('custmail:wrong-shape'));
	}
}
