<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\TicketService;
use Test\TestCase;

/**
 * Transition-graph enforcement against the real service + DB.
 * Authoritative rule (workflow-statuses spec, shipped): enabled
 * non-closed statuses move anywhere; closed statuses reopen to ANY
 * enabled non-closed target (deliberate generalization of the legacy
 * done->in_progress-only rule) and reopening clears closed_at. The
 * legacy entity graph (done->new/waiting illegal) is no longer
 * authoritative once TicketStatusService is wired into TicketService.
 */
class StatusTransitionIntegrationTest extends TestCase
{
	private TicketMapper $tickets;
	private TicketService $ticketService;

	/** @var list<int> */
	private array $ticketIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->tickets = \OC::$server->get(TicketMapper::class);
		$this->ticketService = \OC::$server->get(TicketService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ticketIds as $id) {
			try {
				$this->tickets->delete($this->tickets->find($id));
			} catch (\Throwable $e) {
			}
		}
		parent::tearDown();
	}

	private function makeTicket(string $status = Ticket::STATUS_NEW): Ticket
	{
		$t = new Ticket();
		$t->setTicketNumber('HD-ST-' . bin2hex(random_bytes(4)));
		$t->setTitle('Scratch transition test');
		$t->setDescription('Scratch transition test');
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

	public function testDoneToNewReopensViaChangeStatus(): void
	{
		$ticket = $this->makeTicket(Ticket::STATUS_DONE);
		$ticket->setClosedAt(new \DateTime());
		$this->tickets->update($ticket);

		$reopened = $this->ticketService->changeStatus((int)$ticket->getId(), Ticket::STATUS_NEW);

		$this->assertSame(Ticket::STATUS_NEW, $reopened->getStatus());
		$this->assertNull($reopened->getClosedAt(), 'reopen to new must clear closed_at');
		$this->assertSame(Ticket::STATUS_NEW, $this->tickets->find((int)$ticket->getId())->getStatus());
	}

	public function testDoneToWaitingReopensViaChangeStatus(): void
	{
		$ticket = $this->makeTicket(Ticket::STATUS_DONE);
		$ticket->setClosedAt(new \DateTime());
		$this->tickets->update($ticket);

		$reopened = $this->ticketService->changeStatus((int)$ticket->getId(), Ticket::STATUS_WAITING);

		$this->assertSame(Ticket::STATUS_WAITING, $reopened->getStatus());
		$this->assertNull($reopened->getClosedAt(), 'reopen to waiting must clear closed_at');
	}

	public function testDoneToInProgressReopensAndClearsClosedAt(): void
	{
		$ticket = $this->makeTicket(Ticket::STATUS_DONE);
		$ticket->setClosedAt(new \DateTime());
		$this->tickets->update($ticket);
		$this->assertNotNull($this->tickets->find((int)$ticket->getId())->getClosedAt());

		$reopened = $this->ticketService->changeStatus((int)$ticket->getId(), Ticket::STATUS_IN_PROGRESS);

		$this->assertSame(Ticket::STATUS_IN_PROGRESS, $reopened->getStatus());
		$this->assertNull($reopened->getClosedAt(), 'reopen must clear closed_at');
	}

	public function testReopenViaUpdateTicketDataPath(): void
	{
		$ticket = $this->makeTicket(Ticket::STATUS_DONE);
		$ticket->setClosedAt(new \DateTime());
		$this->tickets->update($ticket);

		$this->ticketService->updateTicket((int)$ticket->getId(), [
			'status' => Ticket::STATUS_WAITING,
		]);

		$fresh = $this->tickets->find((int)$ticket->getId());
		$this->assertSame(Ticket::STATUS_WAITING, $fresh->getStatus());
		$this->assertNull($fresh->getClosedAt(), 'reopen via updateTicket must clear closed_at');
	}

	public function testUnknownStatusTargetIsRejected(): void
	{
		$ticket = $this->makeTicket(Ticket::STATUS_DONE);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('invalid_status');
		$this->ticketService->changeStatus((int)$ticket->getId(), 'no-such-status');
	}

	public function testNewToDoneClosesAndSetsClosedAt(): void
	{
		$ticket = $this->makeTicket(Ticket::STATUS_NEW);

		$closed = $this->ticketService->changeStatus((int)$ticket->getId(), Ticket::STATUS_DONE);

		$this->assertSame(Ticket::STATUS_DONE, $closed->getStatus());
		$this->assertNotNull($closed->getClosedAt());
	}
}
