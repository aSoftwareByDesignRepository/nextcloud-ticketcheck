<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * oc_file_locks.key is varchar(64). A longer key is silently truncated on the
 * acquire INSERT but matched in full on the release UPDATE — the lock row
 * stays held forever and every later acquire for that guest 409s. All keys
 * must be bounded to the column width, deterministically for both callers
 * that share a namespace.
 */
final class TicketWorkflowLockKeyBoundTest extends TestCase
{
	private function lock(callable $onAcquire = null): TicketWorkflowLock
	{
		$provider = $this->createMock(ILockingProvider::class);
		$provider->method('acquireLock')
			->willReturnCallback($onAcquire ?? fn () => null);
		$provider->method('releaseLock');
		return new TicketWorkflowLock($provider, $this->createMock(LoggerInterface::class));
	}

	public function testLongKeyIsBoundedForAcquireAndRelease(): void
	{
		$acquired = [];
		$released = [];
		$provider = $this->createMock(ILockingProvider::class);
		$provider->method('acquireLock')
			->willReturnCallback(function (string $key) use (&$acquired): void {
				$acquired[] = $key;
			});
		$provider->method('releaseLock')
			->willReturnCallback(function (string $key) use (&$released): void {
				$released[] = $key;
			});
		$lock = new TicketWorkflowLock($provider, $this->createMock(LoggerInterface::class));

		$longKey = 'ticketcheck/guest/access/guest_atlas_guest_1790622562641_example_invalid';
		$this->assertGreaterThan(64, strlen($longKey));

		$lock->withExclusiveKey($longKey, fn () => 'done');

		$this->assertCount(1, $acquired);
		$this->assertLessThanOrEqual(64, strlen($acquired[0]));
		$this->assertSame($acquired, $released);
	}

	public function testLongKeysRemainDistinctAfterBounding(): void
	{
		$keys = [];
		$lock = $this->lock(function (string $key) use (&$keys): void {
			$keys[] = $key;
		});

		$a = 'ticketcheck/guest/access/guest_atlas_guest_1790622562641_example_invalid';
		$b = 'ticketcheck/guest/access/guest_atlas_guest_1790622459026_example_invalid';
		$lock->withExclusiveKey($a, fn () => null);
		$lock->withExclusiveKey($b, fn () => null);

		$this->assertNotSame($keys[0], $keys[1]);
		$this->assertLessThanOrEqual(64, strlen($keys[1]));
	}

	public function testShortKeyIsNotRewritten(): void
	{
		$keys = [];
		$lock = $this->lock(function (string $key) use (&$keys): void {
			$keys[] = $key;
		});

		$lock->withExclusiveKey('ticketcheck/guest/email/a@b.de', fn () => null);

		$this->assertSame('ticketcheck/guest/email/a@b.de', $keys[0]);
	}

	public function testReentrantLongKeyMatchesNormalizedKey(): void
	{
		$lock = $this->lock();
		$longKey = 'ticketcheck/guest/email/' . str_repeat('a', 80) . '@example.invalid';

		$inner = $lock->withExclusiveKey($longKey, function () use ($lock, $longKey): string {
			// nested acquisition of the same (normalized) key must not deadlock
			return $lock->withExclusiveKey($longKey, fn (): string => 'inner');
		});

		$this->assertSame('inner', $inner);
	}

	public function testAcquireExclusiveKeysReleasesPartialAcquisitionsOnContention(): void
	{
		$released = [];
		$provider = $this->createMock(ILockingProvider::class);
		$provider->method('acquireLock')->willReturnCallback(function (string $key): void {
			if ($key === 'k2') {
				throw new \OCP\Lock\LockedException('k2');
			}
		});
		$provider->method('releaseLock')->willReturnCallback(function (string $key) use (&$released): void {
			$released[] = $key;
		});
		$lock = new TicketWorkflowLock($provider, $this->createMock(LoggerInterface::class));

		try {
			$lock->acquireExclusiveKeys(['k1', 'k2', 'k3']);
			$this->fail('contention on k2 must surface');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString('already in progress', $e->getMessage());
		}
		$this->assertSame(['k1'], $released, 'partial acquisition rolled back — no leaked lock');

		// The failed call left no depth behind: k1 can be acquired plainly.
		$provider2Lock = new TicketWorkflowLock($provider, $this->createMock(LoggerInterface::class));
		$provider2Lock->acquireExclusiveKeys(['k1']);
		$provider2Lock->releaseExclusiveKeys(['k1']);
	}

	public function testAcquireReleaseExclusiveKeysAreDepthAware(): void
	{
		$acquired = [];
		$released = [];
		$provider = $this->createMock(ILockingProvider::class);
		$provider->method('acquireLock')->willReturnCallback(function (string $key) use (&$acquired): void {
			$acquired[] = $key;
		});
		$provider->method('releaseLock')->willReturnCallback(function (string $key) use (&$released): void {
			$released[] = $key;
		});
		$lock = new TicketWorkflowLock($provider, $this->createMock(LoggerInterface::class));

		$outer = $lock->withExclusiveKey('shared', function () use ($lock): string {
			$lock->acquireExclusiveKeys(['shared']);
			$lock->releaseExclusiveKeys(['shared']);
			return 'inner';
		});
		$this->assertSame('inner', $outer);
		$this->assertSame(['shared'], $acquired, 'nested acquire deepened instead of re-acquiring');
		$this->assertSame(['shared'], $released, 'provider lock released exactly once, by the outermost release');
	}

	public function testIsContentionDetectsWrappedLockedException(): void
	{
		$e = new \InvalidArgumentException(
			'Another ticket workflow involving one of these tickets is already in progress. Please try again.',
			0,
			new \OCP\Lock\LockedException('ticketcheck/ticket/1')
		);
		$this->assertTrue(TicketWorkflowLock::isContention($e));
	}

	public function testIsContentionDetectsBareLockedExceptionInChain(): void
	{
		$e = new \RuntimeException('unrelated wrapper', 0, new \OCP\Lock\LockedException('k'));
		$this->assertTrue(TicketWorkflowLock::isContention($e));
	}

	public function testIsContentionRejectsUnrelatedExceptions(): void
	{
		$this->assertFalse(TicketWorkflowLock::isContention(new \InvalidArgumentException('invalid_parameters')));
		$this->assertFalse(TicketWorkflowLock::isContention(new \RuntimeException('Cannot expand ticket locks downward while holding higher ticket IDs (deadlock risk).')));
	}
}
