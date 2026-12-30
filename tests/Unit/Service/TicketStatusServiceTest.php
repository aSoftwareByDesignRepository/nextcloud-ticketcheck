<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\TicketStatus;
use OCA\Ticketcheck\Db\TicketStatusMapper;
use OCA\Ticketcheck\Service\TicketStatusService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\L10N\IFactory;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TicketStatusServiceTest extends TestCase
{
    private function makeService(array $rows, array $counts = []): TicketStatusService
    {
        $mapper = $this->createMock(TicketStatusMapper::class);
        $mapper->method('findAll')->willReturn($rows);
        $mapper->method('countTicketsGrouped')->willReturn($counts);
        return $this->assembleService($mapper);
    }

    private function assembleService(TicketStatusMapper $mapper): TicketStatusService
    {
        $db = $this->createMock(IDBConnection::class);
        $config = $this->createMock(IConfig::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $locking = $this->createMock(ILockingProvider::class);
        $logger = $this->createMock(LoggerInterface::class);
        return new TicketStatusService($mapper, $db, $config, $l10nFactory, $locking, $logger);
    }

    /**
     * In-memory status table: findAll/insert/countAll/keyExists/findByKey all
     * operate on $store so seeding and create/import writes are observable.
     *
     * @param list<TicketStatus> $store
     * @param list<TicketStatus> $inserts
     */
    private function makeStatefulService(array &$store, array &$inserts, array $counts = []): TicketStatusService
    {
        $mapper = $this->createMock(TicketStatusMapper::class);
        $mapper->method('findAll')->willReturnCallback(static function () use (&$store): array {
            return array_values($store);
        });
        $mapper->method('insert')->willReturnCallback(static function (TicketStatus $row) use (&$store, &$inserts): TicketStatus {
            $row->setId(count($store) + 1);
            $store[] = $row;
            $inserts[] = $row;
            return $row;
        });
        $mapper->method('countAll')->willReturnCallback(static function () use (&$store): int {
            return count($store);
        });
        $mapper->method('keyExists')->willReturnCallback(static function (string $key) use (&$store): bool {
            foreach ($store as $existing) {
                if ((string)$existing->getStatusKey() === $key) {
                    return true;
                }
            }
            return false;
        });
        $mapper->method('findByKey')->willReturnCallback(static function (string $key) use (&$store): TicketStatus {
            foreach ($store as $existing) {
                if ((string)$existing->getStatusKey() === $key) {
                    return $existing;
                }
            }
            throw new DoesNotExistException('TicketStatus not found: ' . $key);
        });
        $mapper->method('countTicketsGrouped')->willReturn($counts);
        return $this->assembleService($mapper);
    }

    private function row(string $key, string $stateClass, int $position, bool $builtin = true, bool $enabled = true, array $labels = []): TicketStatus
    {
        $s = new TicketStatus();
        $s->setId($position + 1);
        $s->setStatusKey($key);
        $s->setStateClass($stateClass);
        $s->setPosition($position);
        $s->setBuiltin($builtin);
        $s->setIsEnabled($enabled);
        $s->setLabels(json_encode($labels, JSON_UNESCAPED_UNICODE));
        return $s;
    }

    public function testNormalizeKeyMapsLegacyAliases(): void
    {
        $svc = $this->makeService([
            $this->row('new','open',0,true,true,['en'=>'New']),
            $this->row('in_progress','open',1,true,true,['en'=>'In progress']),
            $this->row('waiting','waiting',2,true,true,['en'=>'Waiting']),
            $this->row('done','closed',3,true,true,['en'=>'Done']),
        ]);
        $this->assertSame('new', $svc->normalizeKey('open'));
        $this->assertSame('in_progress', $svc->normalizeKey('working'));
        $this->assertSame('waiting', $svc->normalizeKey('waiting_customer'));
        $this->assertSame('done', $svc->normalizeKey('resolved'));
        $this->assertSame('done', $svc->normalizeKey('closed'));
    }

    public function testLabelFallsBackToKey(): void
    {
        $svc = $this->makeService([
            $this->row('new','open',0,true,true,['en'=>'New']),
            $this->row('custom_x','open',1,false,true,['en'=>'Custom']),
        ]);
        $this->assertSame('Custom', $svc->labelFor('custom_x', 'en'));
        $this->assertSame('unknown_key', $svc->labelFor('unknown_key', 'en'));
    }

    public function testIsClosedAndOpenFollowStateClass(): void
    {
        $svc = $this->makeService([
            $this->row('new','open',0),
            $this->row('waiting','waiting',1),
            $this->row('done','closed',2),
        ]);
        $this->assertTrue($svc->isOpenKey('new'));
        $this->assertTrue($svc->isOpenKey('waiting'));
        $this->assertFalse($svc->isOpenKey('done'));
        $this->assertTrue($svc->isClosedKey('done'));
        $this->assertFalse($svc->isClosedKey('waiting'));
    }

    public function testAllowedTransitionTargetsFollowSpecRule(): void
    {
        $svc = $this->makeService([
            $this->row('new','open',0),
            $this->row('in_progress','open',1),
            $this->row('waiting','waiting',2),
            $this->row('done','closed',3),
        ]);
        // Non-closed can move to any enabled status except self.
        $this->assertSame(['in_progress','waiting','done'], $svc->allowedTransitionTargets('new'));
        // Closed can reopen to any enabled non-closed status (spec generalizes old done->in_progress only).
        $this->assertSame(['new','in_progress','waiting'], $svc->allowedTransitionTargets('done'));
    }

    public function testAllowedTransitionTargetsForCustomStatusFollowSpecRule(): void
    {
        $svc = $this->makeService([
            $this->row('new','open',0),
            $this->row('in_progress','open',1),
            $this->row('waiting','waiting',2),
            $this->row('review','waiting',3,false,true,['en'=>'Review']),
            $this->row('done','closed',4),
        ]);
        $targets = $svc->allowedTransitionTargets('review');
        // Non-closed can move to any enabled status except self.
        $this->assertSame(['new','in_progress','waiting','done'], $targets);
        $this->assertNotContains('review', $targets);
    }

    public function testResolveWriteKeyRejectsDisabledAndUnknown(): void
    {
        $svc = $this->makeService([
            $this->row('new','open',0),
            $this->row('done','closed',1),
            $this->row('old','open',2,false,false,['en'=>'Old']),
        ]);
        $this->assertSame('new', $svc->resolveWriteKey('new'));
        $this->expectException(\InvalidArgumentException::class);
        $svc->resolveWriteKey('old');
    }

    public function testResolveWriteKeyRejectsUnknown(): void
    {
        $svc = $this->makeService([$this->row('new','open',0), $this->row('done','closed',1)]);
        $this->expectException(\InvalidArgumentException::class);
        $svc->resolveWriteKey('nope');
    }

    public function testUnknownStatusFallsBackToOpenLifecycle(): void
    {
        $svc = $this->makeService([$this->row('new','open',0), $this->row('done','closed',1)]);
        $this->assertSame('open', $svc->stateClassFor('custom_legacy'));
        $this->assertTrue($svc->isOpenKey('custom_legacy'));
        $this->assertFalse($svc->isClosedKey('custom_legacy'));
    }

    public function testEmptyTableStillListsSyntheticBuiltinsOnce(): void
    {
        $svc = $this->makeService([]);
        $statuses = $svc->listStatuses();
        $this->assertCount(4, $statuses);
        $keys = array_map(static fn(TicketStatus $s): string => (string)$s->getStatusKey(), $statuses);
        $this->assertSame(['new', 'in_progress', 'waiting', 'done'], $keys);
        foreach ($statuses as $status) {
            $this->assertSame(0, $status->getId(), 'synthetic rows must stay unsaved');
        }
    }

    /**
     * Regression for issue #39: a table holding ONLY a custom row must still
     * surface the four builtins (overlay), in their canonical positions, and
     * keep recognizing their keys for validation/write resolution.
     */
    public function testCustomOnlyPersistedRowsStillListAllBuiltinsAndRecognizeKeys(): void
    {
        $svc = $this->makeService([
            $this->row('review', 'open', 4, false, true, ['en' => 'Review']),
        ]);

        $statuses = $svc->listStatuses();
        $keys = array_map(static fn(TicketStatus $s): string => (string)$s->getStatusKey(), $statuses);
        $this->assertSame(['new', 'in_progress', 'waiting', 'done', 'review'], $keys);

        $positions = [];
        foreach ($statuses as $status) {
            $positions[(string)$status->getStatusKey()] = (int)$status->getPosition();
        }
        $this->assertSame([
            'new' => 0,
            'in_progress' => 1,
            'waiting' => 2,
            'done' => 3,
            'review' => 4,
        ], $positions);

        foreach (['new', 'in_progress', 'waiting', 'done', 'review'] as $key) {
            $this->assertTrue($svc->isValidKey($key), "{$key} must be valid");
            $this->assertTrue($svc->isEnabledKey($key), "{$key} must be enabled");
        }
        $this->assertFalse($svc->isValidKey('does_not_exist'));
        $this->assertFalse($svc->isEnabledKey('does_not_exist'));

        // Write-key resolution must accept unpersisted builtins too.
        $this->assertSame('new', $svc->resolveWriteKey('new'));
        $this->assertSame('done', $svc->resolveWriteKey('done'));
    }

    /**
     * Issue #39: creating the first custom status on an empty table must
     * persist the four builtin rows before the custom row is inserted.
     */
    public function testCreateStatusOnEmptyTablePersistsBuiltinsAndCustomRow(): void
    {
        $store = [];
        $inserts = [];
        $svc = $this->makeStatefulService($store, $inserts);

        $result = $svc->createStatus([
            'labels' => ['en' => 'Review'],
            'stateClass' => TicketStatus::STATE_OPEN,
        ], 'en');

        $this->assertSame('review', $result['key']);
        $this->assertSame(4, $result['position']);
        $this->assertCount(5, $inserts, '4 builtins + 1 custom row must be inserted');

        $insertedKeys = array_map(static fn(TicketStatus $r): string => (string)$r->getStatusKey(), $inserts);
        $this->assertSame(['new', 'in_progress', 'waiting', 'done', 'review'], $insertedKeys);

        $byKey = [];
        foreach ($inserts as $row) {
            $byKey[(string)$row->getStatusKey()] = $row;
        }
        foreach (TicketStatusService::BUILTIN_DEFAULTS as $key => $meta) {
            $this->assertArrayHasKey($key, $byKey, "builtin {$key} must be inserted");
            $builtin = $byKey[$key];
            $this->assertTrue($builtin->getBuiltin());
            $this->assertTrue($builtin->getIsEnabled());
            $this->assertNull($builtin->getLabels());
            $this->assertSame($meta['position'], (int)$builtin->getPosition());
            $this->assertSame($meta['state_class'], (string)$builtin->getStateClass());
            $this->assertInstanceOf(\DateTimeInterface::class, $builtin->getCreatedAt());
            $this->assertInstanceOf(\DateTimeInterface::class, $builtin->getUpdatedAt());
        }

        $custom = $byKey['review'];
        $this->assertFalse($custom->getBuiltin());
        $this->assertTrue($custom->getIsEnabled());
        $this->assertSame(4, (int)$custom->getPosition());
        $this->assertSame(TicketStatus::STATE_OPEN, (string)$custom->getStateClass());

        // The re-read registry now exposes all five without duplicates.
        $this->assertSame(
            ['new', 'in_progress', 'waiting', 'done', 'review'],
            $svc->keys(),
        );
    }

    public function testEnsureBuiltinRowsPersistedIsIdempotent(): void
    {
        $store = [];
        $inserts = [];
        $svc = $this->makeStatefulService($store, $inserts);

        $svc->ensureBuiltinRowsPersisted();
        $svc->ensureBuiltinRowsPersisted();

        $this->assertCount(4, $inserts, 'each builtin must be inserted exactly once across two runs');
        $this->assertSame(
            ['new', 'in_progress', 'waiting', 'done'],
            array_map(static fn(TicketStatus $r): string => (string)$r->getStatusKey(), $inserts),
        );
        $this->assertCount(4, $store);
    }

    public function testImportSnapshotCustomOnlyPayloadEndsWithBuiltins(): void
    {
        $store = [];
        $inserts = [];
        $svc = $this->makeStatefulService($store, $inserts);

        $result = $svc->importSnapshot([
            'version' => 1,
            'statuses' => [
                [
                    'key' => 'review',
                    'labels' => ['en' => 'Review'],
                    'stateClass' => TicketStatus::STATE_OPEN,
                    'builtin' => false,
                    'enabled' => true,
                    'position' => 4,
                ],
            ],
        ], 'en');

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $result['updated']);

        $storedKeys = array_map(static fn(TicketStatus $r): string => (string)$r->getStatusKey(), $store);
        $this->assertSame(['new', 'in_progress', 'waiting', 'done', 'review'], $storedKeys);

        $this->assertSame(
            ['new', 'in_progress', 'waiting', 'done', 'review'],
            $svc->keys(),
        );
        $this->assertCount(5, $svc->listDtos('en'));
    }

    public function testEnsureBuiltinRowsPersistedSwallowsDuplicateInsertRace(): void
    {
        $mapper = $this->createMock(TicketStatusMapper::class);
        $mapper->method('findAll')->willReturn([]);
        $attempts = [];
        $mapper->method('insert')->willReturnCallback(static function (TicketStatus $row) use (&$attempts): TicketStatus {
            $attempts[] = (string)$row->getStatusKey();
            throw new \RuntimeException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');
        });
        // A concurrent seeder won the unique index; the re-check sees the row.
        $mapper->method('keyExists')->willReturn(true);
        $svc = $this->assembleService($mapper);

        $svc->ensureBuiltinRowsPersisted(); // must not propagate

        $this->assertSame(['new', 'in_progress', 'waiting', 'done'], $attempts);
    }

    public function testEnsureBuiltinRowsPersistedSwallowsTotalReadFailure(): void
    {
        $mapper = $this->createMock(TicketStatusMapper::class);
        $mapper->method('findAll')->willThrowException(new \RuntimeException('no such table: helpdesk_ticket_statuses'));
        $mapper->expects($this->never())->method('insert');
        $svc = $this->assembleService($mapper);

        $svc->ensureBuiltinRowsPersisted(); // table missing during install: non-fatal
    }
}
