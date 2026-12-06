<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\CommentMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Event\TicketResolvedEvent;
use OCA\Ticketcheck\Service\AttachmentCleanupService;
use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\CompanionNotificationService;
use OCA\Ticketcheck\Service\TicketRelationService;
use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Service\TicketStatusService;
use OCA\Ticketcheck\Service\TicketWorkflowLock;
use OCA\Ticketcheck\Service\UserValidationService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * MH-13 producer half: a transition into the terminal done state emits the
 * typed suite event exactly once per resolution. Non-done transitions,
 * no-op re-saves and dispatcher failures must never emit or break the write.
 */
class TicketServiceResolvedEventTest extends TestCase
{
    private TicketMapper&MockObject $ticketMapper;
    private IEventDispatcher&MockObject $events;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ticketMapper = $this->createMock(TicketMapper::class);
        $this->events = $this->createMock(IEventDispatcher::class);
    }

    private function service(?TicketStatusService $statuses = null): TicketService
    {
        $workflowLock = $this->createMock(TicketWorkflowLock::class);
        $workflowLock->method('withTicketLocks')->willReturnCallback(
            static fn (array $ids, callable $cb): mixed => $cb()
        );
        return new TicketService(
            $this->ticketMapper,
            $this->createMock(CommentMapper::class),
            $this->createMock(AttachmentMapper::class),
            $this->createMock(AttachmentCleanupService::class),
            $this->createMock(AttachmentUploadService::class),
            $this->createMock(TicketRelationService::class),
            $this->createMock(UserValidationService::class),
            $workflowLock,
            $this->createMock(CompanionNotificationService::class),
            $this->createMock(IUserSession::class),
            $this->createMock(IConfig::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(IDBConnection::class),
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $this->events,
            null,
            $statuses,
        );
    }

    private function makeTicket(string $status): Ticket
    {
        $ticket = new Ticket();
        $ticket->setId(5);
        $ticket->setTicketNumber('T-5');
        $ticket->setTitle('Issue');
        $ticket->setDescription('internal details must not leak');
        $ticket->setCustomerId(9);
        $ticket->setCustomerEmail('ext@customer.de');
        $ticket->setCustomerName('Customer');
        $ticket->setCategory(Ticket::CATEGORY_GENERAL);
        $ticket->setPriority(Ticket::PRIORITY_NORMAL);
        $ticket->setStatus($status);
        return $ticket;
    }

    private function arrangePersist(Ticket $ticket): void
    {
        $this->ticketMapper->method('find')->with(5)->willReturn($ticket);
        $this->ticketMapper->method('updateIfUnmerged')->willReturn(true);
    }

    public function testTransitionIntoDoneDispatchesContractPayload(): void
    {
        $ticket = $this->makeTicket(Ticket::STATUS_IN_PROGRESS);
        $this->arrangePersist($ticket);

        $this->events->expects(self::once())
            ->method('dispatchTyped')
            ->with(self::callback(function (TicketResolvedEvent $event): bool {
                $payload = $event->getWebhookSerializable();
                self::assertSame(5, $payload['ticket_id']);
                self::assertSame('T-5', $payload['ticket_number']);
                self::assertSame(9, $payload['customer_id']);
                self::assertSame('ext@customer.de', $payload['customer_email']);
                self::assertSame('done', $payload['status']);
                self::assertStringStartsWith('ticket-resolved:5:', (string)$payload['event_id']);
                foreach (array_keys($payload) as $key) {
                    self::assertContains($key, [
                        'event_id', 'ticket_id', 'ticket_number', 'customer_id',
                        'customer_email', 'customer_name', 'closed_at', 'status',
                    ], 'internal field leaked: ' . $key);
                }
                return true;
            }));

        $this->service()->changeStatus(5, Ticket::STATUS_DONE);
    }

    public function testNonDoneTransitionDoesNotDispatch(): void
    {
        $this->arrangePersist($this->makeTicket(Ticket::STATUS_NEW));
        $this->events->expects(self::never())->method('dispatchTyped');
        $this->service()->changeStatus(5, Ticket::STATUS_WAITING);
    }

    public function testResavingDoneTicketDoesNotRedispatch(): void
    {
        $this->arrangePersist($this->makeTicket(Ticket::STATUS_DONE));
        $this->events->expects(self::never())->method('dispatchTyped');
        $this->service()->changeStatus(5, Ticket::STATUS_DONE);
    }

    public function testUpdateTicketStatusIntoDoneDispatches(): void
    {
        $this->arrangePersist($this->makeTicket(Ticket::STATUS_IN_PROGRESS));
        $this->events->expects(self::once())->method('dispatchTyped');
        $this->service()->updateTicket(5, ['status' => Ticket::STATUS_DONE]);
    }

    public function testDispatcherFailureNeverBreaksResolution(): void
    {
        $this->arrangePersist($this->makeTicket(Ticket::STATUS_NEW));
        $this->events->method('dispatchTyped')->willThrowException(new \RuntimeException('listener exploded'));
        $updated = $this->service()->changeStatus(5, Ticket::STATUS_DONE);
        self::assertSame(Ticket::STATUS_DONE, $updated->getStatus());
    }

    public function testEventIdIsStableForSameResolution(): void
    {
        $ticket = $this->makeTicket(Ticket::STATUS_DONE);
        $ticket->setClosedAt(new \DateTime('2026-01-02T03:04:05+00:00'));
        $first = TicketResolvedEvent::fromTicket($ticket);
        $second = TicketResolvedEvent::fromTicket($ticket);
        self::assertSame($first->getEventId(), $second->getEventId());
    }

    private function dynamicStatuses(array $closedKeys): TicketStatusService&MockObject
    {
        $statuses = $this->createMock(TicketStatusService::class);
        $statuses->method('isClosedKey')->willReturnCallback(
            static fn (?string $key): bool => in_array((string)$key, $closedKeys, true)
        );
        $statuses->method('resolveWriteKey')->willReturnCallback(
            static fn (string $requested): string => $requested
        );
        $statuses->method('canTransition')->willReturn(true);
        return $statuses;
    }

    public function testCustomClosedStatusDispatchesExactlyOnce(): void
    {
        $this->arrangePersist($this->makeTicket('custom_open'));
        $this->events->expects(self::once())->method('dispatchTyped');
        $this->service($this->dynamicStatuses(['custom_done']))->changeStatus(5, 'custom_done');
    }

    public function testCustomOpenOrWaitingStatusDoesNotDispatch(): void
    {
        $this->arrangePersist($this->makeTicket('custom_done'));
        // Re-saving an already closed custom status is not a fresh resolution.
        $this->events->expects(self::never())->method('dispatchTyped');
        $service = $this->service($this->dynamicStatuses(['custom_done']));
        $service->changeStatus(5, 'custom_done');
    }

    public function testCustomWaitingTransitionDoesNotDispatch(): void
    {
        $this->arrangePersist($this->makeTicket('custom_open'));
        $this->events->expects(self::never())->method('dispatchTyped');
        $this->service($this->dynamicStatuses(['custom_done']))->changeStatus(5, 'custom_waiting');
    }

}
