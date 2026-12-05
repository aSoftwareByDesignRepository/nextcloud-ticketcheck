<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\TicketStatus;
use OCA\Ticketcheck\Db\TicketStatusMapper;
use OCA\Ticketcheck\Service\TicketStatusService;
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
        $db = $this->createMock(IDBConnection::class);
        $config = $this->createMock(IConfig::class);
        $l10nFactory = $this->createMock(IFactory::class);
        $locking = $this->createMock(ILockingProvider::class);
        $logger = $this->createMock(LoggerInterface::class);
        return new TicketStatusService($mapper, $db, $config, $l10nFactory, $locking, $logger);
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
}
