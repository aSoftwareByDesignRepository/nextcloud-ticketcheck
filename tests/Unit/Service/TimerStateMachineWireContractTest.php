<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\TcTimeCaptureMapper;
use OCA\Ticketcheck\Db\TcTimeCaptureSegmentMapper;
use OCA\Ticketcheck\Db\TcTimeCaptureSegments;
use OCA\Ticketcheck\Db\TcTimeCaptures;
use OCA\Ticketcheck\Db\TcTicketPcProjectMapper;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\ProjectCheckIntegrationService;
use OCA\Ticketcheck\Service\TimerStateMachine;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** Versioned TimeCapture wire contract + actor-zone workDate clock authority. */
final class TimerStateMachineWireContractTest extends TestCase
{
    private TcTimeCaptureSegmentMapper&MockObject $segments;
    private ProjectCheckIntegrationService&MockObject $projectCheck;
    private TimerStateMachine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->segments = $this->createMock(TcTimeCaptureSegmentMapper::class);
        $this->projectCheck = $this->createMock(ProjectCheckIntegrationService::class);
        $this->machine = new TimerStateMachine(
            $this->createMock(TcTimeCaptureMapper::class),
            $this->segments,
            $this->createMock(TicketMapper::class),
            $this->projectCheck,
            $this->createMock(TcTicketPcProjectMapper::class),
            $this->createMock(IDBConnection::class),
            $this->createMock(ILockingProvider::class),
        );
    }

    private function capture(): TcTimeCaptures
    {
        $capture = new TcTimeCaptures();
        $capture->setId(41);
        $capture->setUuid('11111111-1111-4111-8111-111111111111');
        $capture->setTicketId(7);
        $capture->setTicketNumber('HD-7');
        $capture->setUserId('owner');
        $capture->setState(TcTimeCaptures::STATE_BOOKED);
        $capture->setStartedAt('2026-12-06 09:00:00');
        $capture->setAccumulatedSeconds(900);
        $capture->setStoppedAt('2026-12-06 09:15:00');
        $capture->setWorkDate('2026-12-06');
        $capture->setDurationMinutes(15);
        $capture->setDescription('wire contract');
        $capture->setPcProjectId(17);
        $capture->setPcTimeEntryId(99);
        $capture->setSyncState(TcTimeCaptures::SYNC_SYNCED);
        $capture->setSyncError(null);
        $capture->setSyncAttempts(0);
        $capture->setCreatedAt('2026-12-06 09:00:00');
        $capture->setUpdatedAt('2026-12-06 09:15:00');
        return $capture;
    }

    public function testSerializeEmitsVersionedFlatAndNestedProjectCheckLinkState(): void
    {
        $segment = new TcTimeCaptureSegments();
        $segment->setId(5);
        $segment->setCaptureId(41);
        $segment->setStartedAt('2026-12-06 09:00:00');
        $segment->setEndedAt('2026-12-06 09:15:00');
        $this->segments->method('findByCaptureId')->with(41)->willReturn([$segment]);
        $this->projectCheck->expects(self::once())
            ->method('inspectCaptureLinks')
            ->with('owner', [99])
            ->willReturn([99 => ['state' => 'valid', 'pcTimeEntryId' => 99, 'billingStatus' => 'invoiced']]);
        $this->projectCheck->expects(self::once())
            ->method('describeProjects')
            ->with('owner', [17])
            ->willReturn([17 => [
                'projectId' => 17,
                'state' => 'available',
                'bookable' => true,
                'name' => 'Rettung ← übergröß® & "Anführung"',
                'customerId' => 77,
                'customerName' => 'Müller Ünïçødé · Kunde',
            ]]);

        $wire = $this->machine->serializeCapture($this->capture(), 'owner');

        self::assertSame(1, $wire['timeCaptureWireVersion']);
        self::assertSame(17, $wire['pcProjectId']);
        self::assertSame(99, $wire['pcTimeEntryId']);
        self::assertSame('invoiced', $wire['billingStatus']);
        self::assertNull($wire['conflictReason']);
        self::assertSame('synced', $wire['syncState']);
        self::assertNull($wire['syncErrorCode']);
        self::assertSame(99, $wire['project']['pcTimeEntryId']);
        self::assertSame('invoiced', $wire['project']['billingStatus']);
        self::assertSame('Rettung ← übergröß® & "Anführung"', $wire['project']['name']);
        self::assertSame('Müller Ünïçødé · Kunde', $wire['project']['customerName']);
        self::assertSame(77, $wire['project']['customerId']);
        self::assertTrue($wire['project']['bookable']);
        self::assertSame('available', $wire['project']['identityState']);
        self::assertCount(1, $wire['segments']);
        self::assertSame(5, $wire['segments'][0]['id']);
    }

    public function testSerializeDerivesMissingAndModifiedConflictsInsteadOfHardcodingNull(): void
    {
        $this->segments->method('findByCaptureId')->willReturn([]);
        $this->projectCheck->method('inspectCaptureLinks')->willReturn([99 => ['state' => 'missing', 'pcTimeEntryId' => 99]]);
        $missing = $this->machine->serializeCapture($this->capture(), 'owner');
        self::assertSame('missing_in_projectcheck', $missing['conflictReason']);
        self::assertSame('unavailable', $missing['project']['identityState']);
        self::assertNull($missing['project']['name']);
        self::assertFalse($missing['project']['bookable']);

        $capture = $this->capture();
        $capture->setSyncState(TcTimeCaptures::SYNC_BLOCKED);
        $capture->setSyncError('projectcheck_link_broken');
        $broken = $this->machine->serializeCapture($capture, 'owner', ['state' => 'modified_externally', 'billingStatus' => 'open']);
        self::assertSame('modified_externally', $broken['conflictReason']);
        self::assertSame('open', $broken['billingStatus']);
    }

    public function testPositiveZoneBoundaryUsesActorCalendarNotUtcCalendar(): void
    {
        $zone = new \DateTimeZone('Pacific/Kiritimati');
        // 10:30 UTC is already the next calendar day at UTC+14. The old
        // UTC-midnight authority rejected exactly this actor-local date.
        $now = new \DateTimeImmutable('2026-12-06 10:30:00', new \DateTimeZone('UTC'));
        self::assertFalse(TimerStateMachine::workDateIsFutureInZone('2026-12-07', $zone, $now));
        self::assertTrue(TimerStateMachine::workDateIsFutureInZone('2026-12-08', $zone, $now));
    }

    public function testValidatedBookingInputRejectsActorFutureDateAndInvalidZone(): void
    {
        $method = new \ReflectionMethod(TimerStateMachine::class, 'validatedBookingInput');
        $zone = new \DateTimeZone('Pacific/Kiritimati');
        $today = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
        $tomorrow = (new \DateTimeImmutable('now', $zone))->modify('+1 day')->format('Y-m-d');
        $this->projectCheck->method('isProjectRequired')->willReturn(false);

        $valid = $method->invoke($this->machine, $today, 15, '', null, 'Pacific/Kiritimati');
        self::assertSame($today, $valid[0]);

        try {
            $method->invoke($this->machine, $tomorrow, 15, '', null, 'Pacific/Kiritimati');
            self::fail('actor-local future date must be rejected');
        } catch (ValidationException $e) {
            self::assertContains('invalid_work_date', $e->getErrors());
        }

        try {
            $method->invoke($this->machine, $today, 15, '', null, 'Not/AZone');
            self::fail('invalid IANA zone must be rejected');
        } catch (ValidationException $e) {
            self::assertContains('invalid_work_date_timezone', $e->getErrors());
        }
    }
}
