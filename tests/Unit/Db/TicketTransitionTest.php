<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Db;

use OCA\Ticketcheck\Db\Ticket;
use PHPUnit\Framework\TestCase;

/**
 * The transition graph is the workflow's only state machine — every
 * from→to cell is pinned explicitly (4×4 + aliases + edge cases), not
 * sampled.
 */
final class TicketTransitionTest extends TestCase
{
	/**
	 * @return iterable<string, array{?string, ?string, bool}>
	 */
	public static function transitionMatrix(): iterable
	{
		$open = [Ticket::STATUS_NEW, Ticket::STATUS_IN_PROGRESS, Ticket::STATUS_WAITING];

		// Same→same is a legal no-op (idempotent writes must not fail).
		foreach (Ticket::getStatuses() as $s) {
			yield "same " . $s . "->" . $s => [$s, $s, true];
		}

		// Every pair among the three open states is legal both ways.
		foreach ($open as $from) {
			foreach ($open as $to) {
				if ($from !== $to) {
					yield "open " . $from . "->" . $to => [$from, $to, true];
				}
			}
		}

		// Every open state may close.
		foreach ($open as $from) {
			yield $from . "->done" => [$from, Ticket::STATUS_DONE, true];
		}

		// done is terminal except reopen to in_progress.
		yield 'done→in_progress (reopen)' => [Ticket::STATUS_DONE, Ticket::STATUS_IN_PROGRESS, true];
		yield 'done→new illegal' => [Ticket::STATUS_DONE, Ticket::STATUS_NEW, false];
		yield 'done→waiting illegal' => [Ticket::STATUS_DONE, Ticket::STATUS_WAITING, false];

		// Legacy/alias normalization on both ends.
		yield 'legacy working→done' => ['working', 'done', true];
		yield 'legacy closed→in_progress (reopen)' => ['closed', 'in_progress', true];
		yield 'legacy resolved→new illegal' => ['resolved', 'new', false];
		yield 'legacy open→waiting' => ['open', 'waiting', true];
		yield 'legacy waiting_customer→done' => ['waiting_customer', 'done', true];

		// Unknown from-state: escape hatch — do not wedge a corrupted row.
		yield 'garbage→new allowed (repair path)' => ['bogus_status', 'new', true];
		// Unknown target always fails.
		yield 'new→garbage rejected' => ['new', 'bogus_status', false];
		yield 'new→null rejected' => ['new', null, false];
		yield 'null→new allowed (repair path)' => [null, 'new', true];
	}

	/**
	 * @dataProvider transitionMatrix
	 */
	public function testCanTransition(?string $from, ?string $to, bool $expected): void
	{
		self::assertSame($expected, Ticket::canTransition($from, $to), "$from → $to");
	}

	public function testAllowedTransitionTargetsPerState(): void
	{
		self::assertSame(
			[Ticket::STATUS_IN_PROGRESS, Ticket::STATUS_WAITING, Ticket::STATUS_DONE],
			Ticket::allowedTransitionTargets(Ticket::STATUS_NEW),
		);
		self::assertSame(
			[Ticket::STATUS_NEW, Ticket::STATUS_WAITING, Ticket::STATUS_DONE],
			Ticket::allowedTransitionTargets(Ticket::STATUS_IN_PROGRESS),
		);
		self::assertSame(
			[Ticket::STATUS_NEW, Ticket::STATUS_IN_PROGRESS, Ticket::STATUS_DONE],
			Ticket::allowedTransitionTargets(Ticket::STATUS_WAITING),
		);
		self::assertSame(
			[Ticket::STATUS_IN_PROGRESS],
			Ticket::allowedTransitionTargets(Ticket::STATUS_DONE),
		);
		// Unknown/legacy raw value → escape hatch, full set.
		self::assertSame(Ticket::getStatuses(), Ticket::allowedTransitionTargets('bogus'));
	}
}
