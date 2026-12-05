<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\TcTimeCaptureMapper;
use OCA\Ticketcheck\Db\TcTimeCaptureSegmentMapper;
use OCA\Ticketcheck\Db\TcTicketPcProjectMapper;
use OCA\Ticketcheck\Db\TcTimeCaptures;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Exception\CaptureVersionConflictException;
use OCA\Ticketcheck\Service\DeletionService;
use OCA\Ticketcheck\Service\TimerStateMachine;
use Test\TestCase;

/**
 * Live proof for the TimeCapture state machine and the FM-11 lifecycle hooks
 * against the real DB: segment evidence, optimistic CAS, deletion impact and
 * merge/delete transfer semantics.
 */
final class TimeCaptureLifecycleIntegrationTest extends TestCase
{
	private TicketMapper $tickets;
	private TcTimeCaptureMapper $captures;
	private TcTimeCaptureSegmentMapper $segments;
	private TcTicketPcProjectMapper $billingProjects;
	private TimerStateMachine $machine;
	private DeletionService $deletion;

	/** @var list<int> */
	private array $ticketIds = [];
	/** @var list<int> */
	private array $captureIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->tickets = \OC::$server->get(TicketMapper::class);
		$this->captures = \OC::$server->get(TcTimeCaptureMapper::class);
		$this->segments = \OC::$server->get(TcTimeCaptureSegmentMapper::class);
		$this->billingProjects = \OC::$server->get(TcTicketPcProjectMapper::class);
		$this->machine = \OC::$server->get(TimerStateMachine::class);
		$this->deletion = \OC::$server->get(DeletionService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->captureIds as $id) {
			try {
				$this->segments->deleteByCaptureId($id);
				$this->captures->delete($this->captures->findById($id));
			} catch (\Throwable) {
			}
		}
		foreach ($this->ticketIds as $id) {
			try {
				$this->billingProjects->deleteByTicketId($id);
				$this->tickets->delete($this->tickets->find($id));
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	private function makeTicket(): Ticket
	{
		$t = new Ticket();
		$t->setTicketNumber('HD-TC-' . bin2hex(random_bytes(4)));
		$t->setTitle('Scratch time capture test');
		$t->setDescription('Scratch time capture test');
		$t->setCustomerEmail('tc-' . bin2hex(random_bytes(3)) . '@example.invalid');
		$t->setCustomerName('Scratch Tester');
		$t->setCategory(Ticket::CATEGORY_GENERAL);
		$t->setPriority(Ticket::PRIORITY_NORMAL);
		$t->setStatus(Ticket::STATUS_IN_PROGRESS);
		$t->setCreatedAt(new \DateTime());
		$t->setUpdatedAt(new \DateTime());
		$t->setCreatedBy('scratch-staff');
		$t->setCreatedByGuest(false);
		$saved = $this->tickets->insert($t);
		$this->ticketIds[] = (int)$saved->getId();
		return $saved;
	}

	private function uuid(): string
	{
		return sprintf(
			'%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
			random_int(0, 0xffff), random_int(0, 0xffff),
			random_int(0, 0xffff), random_int(0, 0x0fff),
			random_int(0x8000, 0xbfff),
			random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
		);
	}

	private function track(TcTimeCaptures $capture): TcTimeCaptures
	{
		$this->captureIds[] = (int)$capture->getId();
		return $capture;
	}

	public function testFullTimerLifecycleAndCas(): void
	{
		$ticket = $this->makeTicket();
		$ticketId = (int)$ticket->getId();
		$uid = 'scratch-owner-' . bin2hex(random_bytes(3));

		$capture = $this->track($this->machine->startCapture($ticketId, $uid, $this->uuid()));
		$this->assertSame(TcTimeCaptures::STATE_RUNNING, $capture->getState());
		$this->assertCount(1, $this->segments->findByCaptureId((int)$capture->getId()));
		$this->assertNotNull($this->segments->findOpenByCaptureId((int)$capture->getId()));

		$paused = $this->machine->pauseCapture((int)$capture->getId(), $uid);
		$this->assertSame(TcTimeCaptures::STATE_PAUSED, $paused->getState());
		$this->assertNull($this->segments->findOpenByCaptureId((int)$capture->getId()));

		$resumed = $this->machine->resumeCapture((int)$capture->getId(), $uid);
		$this->assertSame(TcTimeCaptures::STATE_RUNNING, $resumed->getState());
		$this->assertCount(2, $this->segments->findByCaptureId((int)$capture->getId()));

		$stopped = $this->machine->stopCapture((int)$capture->getId(), $uid);
		$this->assertSame(TcTimeCaptures::STATE_STOPPED, $stopped->getState());
		$this->assertNotNull($stopped->getStoppedAt());
		$this->assertNull($this->segments->findOpenByCaptureId((int)$capture->getId()));

		// Stale/missing CAS must be rejected before any local mutation.
		try {
			$this->machine->bookCapture((int)$stopped->getId(), $uid, '2000-01-01 00:00:00.000000', date('Y-m-d'), 1, '', null);
			$this->fail('stale CAS must be rejected');
		} catch (CaptureVersionConflictException) {
		}
		$unchanged = $this->captures->findById((int)$stopped->getId());
		$this->assertSame(TcTimeCaptures::STATE_STOPPED, $unchanged->getState());
		$this->assertNull($unchanged->getWorkDate());

		$booked = $this->machine->bookCapture(
			(int)$stopped->getId(),
			$uid,
			(string)$stopped->getUpdatedAt(),
			date('Y-m-d'),
			1,
			'Ticket ' . $ticket->getTicketNumber(),
			null
		);
		$this->assertSame(TcTimeCaptures::STATE_BOOKED, $booked->getState());
		$this->assertSame(TcTimeCaptures::SYNC_NONE, $booked->getSyncState());
		$this->assertSame(1, $booked->getDurationMinutes());
		$this->assertSame('Ticket ' . $ticket->getTicketNumber(), $booked->getDescription());
	}

	public function testDeletionImpactDistinguishesCategoriesAndBlocksUnresolvedSync(): void
	{
		$ticket = $this->makeTicket();
		$ticketId = (int)$ticket->getId();
		$uid = 'scratch-owner-' . bin2hex(random_bytes(3));

		// Unbooked running capture.
		$this->track($this->machine->startCapture($ticketId, $uid, $this->uuid()));

		// Booked local-only (synced-equivalent) capture.
		$manual = $this->track($this->machine->createManualCapture(
			$ticketId,
			$uid,
			$this->uuid(),
			date('Y-m-d'),
			30,
			'Booked local',
			null
		));
		$this->assertSame(TcTimeCaptures::STATE_BOOKED, $manual->getState());

		$impact = $this->machine->deletionImpact($ticketId);
		$this->assertSame(1, $impact['unbooked']);
		$this->assertSame(1, $impact['booked_synced']);
		$this->assertSame(0, $impact['booked_unsynced']);

		// Simulate an unresolved accounting intent.
		$failed = $this->captures->findById((int)$manual->getId());
		$failed->setSyncState(TcTimeCaptures::SYNC_FAILED);
		$failed->setSyncError('projectcheck_unavailable');
		$failed->setUpdatedAt(TcTimeCaptures::nextUpdatedAt(
			$failed->getUpdatedAt(),
			new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
		));
		$this->captures->update($failed);

		$impact = $this->machine->deletionImpact($ticketId);
		$this->assertSame(1, $impact['booked_unsynced']);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('capture_sync_unresolved');
		$this->machine->prepareTicketDeletion($ticketId);
	}

	public function testPrepareDeletionCancelsUnbookedAndKeepsBookedRows(): void
	{
		$ticket = $this->makeTicket();
		$ticketId = (int)$ticket->getId();
		$uid = 'scratch-owner-' . bin2hex(random_bytes(3));

		$running = $this->track($this->machine->startCapture($ticketId, $uid, $this->uuid()));
		$booked = $this->track($this->machine->createManualCapture(
			$ticketId,
			$uid,
			$this->uuid(),
			date('Y-m-d'),
			15,
			'Booked local',
			null
		));

		$this->machine->prepareTicketDeletion($ticketId);

		$runningFresh = $this->captures->findById((int)$running->getId());
		$this->assertSame(TcTimeCaptures::STATE_CANCELLED, $runningFresh->getState());
		$this->assertNull($this->segments->findOpenByCaptureId((int)$running->getId()));
		$this->assertSame(TcTimeCaptures::STATE_BOOKED, $this->captures->findById((int)$booked->getId())->getState());

		$this->machine->deleteRowsForTicket($ticketId);
		$this->assertNull($this->captures->findById((int)$running->getId()));
		$this->assertNull($this->captures->findById((int)$booked->getId()));
	}

	public function testMergeTransfersUnbookedAndLeavesBookedEvidenceOnSource(): void
	{
		$source = $this->makeTicket();
		$target = $this->makeTicket();
		$sourceId = (int)$source->getId();
		$targetId = (int)$target->getId();
		$uid = 'scratch-owner-' . bin2hex(random_bytes(3));

		$running = $this->track($this->machine->startCapture($sourceId, $uid, $this->uuid()));
		$booked = $this->track($this->machine->createManualCapture(
			$sourceId,
			$uid,
			$this->uuid(),
			date('Y-m-d'),
			20,
			'Booked local',
			null
		));

		$this->machine->transferOnMerge($sourceId, $targetId);

		$runningFresh = $this->captures->findById((int)$running->getId());
		$this->assertSame($targetId, (int)$runningFresh->getTicketId());
		$this->assertSame($source->getTicketNumber(), $runningFresh->getTicketNumber(), 'original snapshot is retained');
		$this->assertSame($sourceId, (int)$this->captures->findById((int)$booked->getId())->getTicketId());
	}

	public function testRunningElsewhereBannerPointsAtOtherTicket(): void
	{
		$current = $this->makeTicket();
		$other = $this->makeTicket();
		$uid = 'scratch-owner-' . bin2hex(random_bytes(3));

		$running = $this->track($this->machine->startCapture((int)$other->getId(), $uid, $this->uuid()));

		// Start a second capture on the current ticket? No — list must report the
		// other ticket while this ticket has no running timer of its own.
		$listing = $this->machine->listCaptures((int)$current->getId(), $uid, false);
		// Same user cannot have two running timers; the current listing is empty,
		// so the elsewhere payload must be present.
		$this->assertNotNull($listing['runningElsewhere']);
		$this->assertSame((int)$other->getId(), $listing['runningElsewhere']['ticketId']);
		$this->assertSame($other->getTicketNumber(), $listing['runningElsewhere']['ticketNumber']);
		$this->assertSame((int)$running->getId(), $listing['runningElsewhere']['captureId']);

		$own = $this->machine->listCaptures((int)$other->getId(), $uid, false);
		$this->assertNull($own['runningElsewhere'], 'the running capture’s own ticket must not show an elsewhere banner');
	}

	public function testDeletionServiceWiringDropsCaptureRowsWithTheTicket(): void
	{
		$ticket = $this->makeTicket();
		$ticketId = (int)$ticket->getId();
		$uid = 'scratch-owner-' . bin2hex(random_bytes(3));

		$running = $this->track($this->machine->startCapture($ticketId, $uid, $this->uuid()));
		$booked = $this->track($this->machine->createManualCapture(
			$ticketId,
			$uid,
			$this->uuid(),
			date('Y-m-d'),
			10,
			'Booked local',
			null
		));
		$runningId = (int)$running->getId();
		$bookedId = (int)$booked->getId();

		$dependencies = $this->deletion->analyzeDependencies('ticket', $ticketId);
		$this->assertSame(1, $dependencies['dependencies']['time_captures_unbooked'] ?? null);
		$this->assertSame(1, $dependencies['dependencies']['time_captures_booked_synced'] ?? null);
		$this->assertArrayNotHasKey('time_captures_booked_unsynced', $dependencies['dependencies']);

		$this->deletion->deleteEntity('ticket', $ticketId, true);

		$this->assertNull($this->captures->findById($runningId));
		$this->assertNull($this->captures->findById($bookedId));
	}

	public function testDeletionServiceBlocksUnresolvedAccounting(): void
	{
		$ticket = $this->makeTicket();
		$ticketId = (int)$ticket->getId();
		$uid = 'scratch-owner-' . bin2hex(random_bytes(3));

		$booked = $this->track($this->machine->createManualCapture(
			$ticketId,
			$uid,
			$this->uuid(),
			date('Y-m-d'),
			10,
			'Booked pending',
			null
		));

		$failed = $this->captures->findById((int)$booked->getId());
		$failed->setSyncState(TcTimeCaptures::SYNC_FAILED);
		$failed->setUpdatedAt(TcTimeCaptures::nextUpdatedAt(
			$failed->getUpdatedAt(),
			new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
		));
		$this->captures->update($failed);

		$dependencies = $this->deletion->analyzeDependencies('ticket', $ticketId);
		$this->assertFalse($dependencies['can_delete']);
		$this->assertContains('capture_sync_unresolved', $dependencies['blocking'] ?? []);

		$this->expectException(\Exception::class);
		$this->deletion->deleteEntity('ticket', $ticketId, true);
	}
}
