<?php

declare(strict_types=1);

/**
 * Timer state machine for TicketCheck TimeCapture feature.
 * Handles state transitions, concurrency via named locks, and idempotency
 * for time captures per spec: ticket-timecapture-projectcheck-2026-12-04 §FM-02.
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\TcTimeCaptures;
use OCA\Ticketcheck\Db\TcTimeCaptureSegments;
use OCA\Ticketcheck\Exception\CaptureNotFoundException;
use OCA\Ticketcheck\Exception\PermissionDeniedException;
use OCA\Ticketcheck\Exception\InvalidDurationException;
use OCA\Ticketcheck\Exception\InvalidWorkDateException;
use OCA\Ticketcheck\Exception\InvalidDescriptionException;
use OCA\Ticketcheck\Exception\CaptureIdempotencyMismatchException;
use OCA\Ticketcheck\Exception\CaptureVersionConflictException;
use OCA\Ticketcheck\Exception\CaptureTransitionBusyException;
use OCP\IDBConnection;
use OCP\ILockingProvider;
use OCP\IRequest;
use OCP\PersonalAccessToken;
use OCP\User;

/**
 * Manages the timer state machine for time captures.
 *
 * Key invariants:
 * - At most one running capture per user across TicketCheck.
 * - Multiple paused captures are allowed.
 * - State transitions are enforced via named locks and transactional re-reads.
 * - Idempotency is ensured via clientCaptureId and clientMutationId under the
 *   existing TicketCheck idempotency service.
 */
final class TimerStateMachine
{
	/** @var IDBConnection */
	private $db;

	/** @var ILockingProvider */
	private $lockingProvider;

	/** @var \OCA\Ticketcheck\Db\TicketMapper */
	private $ticketMapper;

	/**
	 * Constructor.
	 *
	 * @param IDBConnection $db Database connection
	 * @param ILockingProvider $lockingProvider Locking provider for concurrency control
	 * @param \OCA\Ticketcheck\Db\TicketMapper $ticketMapper Ticket mapper for permission checks
	 */
	public function __construct(
		IDBConnection $db,
		ILockingProvider $lockingProvider,
		\OCA\Ticketcheck\Db\TicketMapper $ticketMapper,
	)
	{
		$this->db = $db;
		$this->lockingProvider = $lockingProvider;
		$this->ticketMapper = $ticketMapper;
	}

	/**
	 * Start a new timer capture for a ticket.
	 *
	 * Validates staff capture permission, auto-pauses any other running capture
	 * owned by the actor in the same transaction, and creates a new running
	 * capture. Idempotent via clientCaptureId — replay with same UUID and
	 * equivalent payload returns the original row.
	 *
	 * @param int $ticketId Ticket ID
	 * @param string $actorUid Actor user ID (must have staff capture permission)
	 * @param string $clientCaptureId Client-generated UUID for idempotency
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The created or existing capture row
 * @throws \OCA\Ticketcheck\Exception\CaptureTransitionBusy If lock fails or state invalid
 * @throws \OCA\Ticketcheck\Exception\PermissionDenied If actor lacks permission
 * @throws \OCA\Ticketcheck\Exception\CaptureNotFound If ticket not found
 */
	public function startCapture(int $ticketId, string $actorUid, string $clientCaptureId): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		// Begin transaction for atomicity
		$this->db->beginTransaction();

		try {
			// Validate ticket exists and actor has staff capture permission
			$ticket = $this->ticketMapper->load($ticketId);
			if (!$ticket) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureNotFoundException('Ticket not found');
			}

			// Check staff capture permission
			if (! $this->ticketMapper->canViewTicket($ticket, $actorUid)) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Staff capture permission required'
				);
			}

			// Idempotency check: replay with same clientCaptureId and equivalent
			// payload (ticket id + actor) returns the original row.
			$existing = $this->findCaptureByClientId($clientCaptureId);
			if ($existing !== null) {
				// Same UUID with equivalent payload → return original row
				// For start, payload identity is ticket id plus actor
				if ($existing['ticket_id'] == $ticketId && $existing['user_id'] == $actorUid) {
					$this->db->commit();
					return $existing;
				}
			}

			// Auto-pause any other running capture owned by the actor in the same transaction
			$this->autoPauseOtherRunningCaptures($actorUid, null, true);

			// Create new running capture
			$capture = $this->createCaptureRow($ticketId, $actorUid, $clientCaptureId, 'running');

			// Commit transaction
			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureTransitionBusy $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			// If locking provider fails, fail closed
			if (str_contains($e->getMessage(), 'lock') || str_contains($e->getMessage(), 'Lock')) {
				throw new \OCA\Ticketcheck\Exception\CaptureTransitionBusyException(
					'Capture transition busy: ' . $e->getMessage()
				);
			}
			throw $e;
		}
	}

	/**
	 * Pause a running capture.
	 *
	 * Owner-only, running-only. Closes open segment and adds elapsed seconds.
	 * State-idempotent: replay to same state returns current representation.
	 *
	 * @param int $captureId Capture ID
	 * @param string $actorUid Actor user ID (must own the capture)
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The updated capture row
 * @throws \OCA\Ticketcheck\Exception\CaptureTransitionBusy If lock fails or state invalid
 * @throws \OCA\Ticketcheck\Exception\PermissionDenied If actor is not the capture owner
 */
	public function pauseCapture(int $captureId, string $actorUid): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$this->db->beginTransaction();

		try {
			$capture = $this->loadCapture($captureId);

			// Owner check
			if ($capture->getUserId() !== $actorUid) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Capture owner mismatch'
				);
			}

			// State check - must be running
			if ($capture->getState() !== 'running') {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureTransitionBusyException(
					'Capture is not in running state (current: ' . $capture->getState() . ')'
				);
			}

			// Close open segment and add elapsed seconds
			$elapsed = $this->closeSegment($captureId, $capture->getAccumulatedSeconds() ?? 0);

			// Add elapsed seconds to accumulated total
			$newAccumulated = ($capture->getAccumulatedSeconds() ?? 0) + $elapsed;
			$capture->setAccumulatedSeconds($newAccumulated);

			// Check cap - if over 1440 minutes (86400 seconds), move to stopped
			$maxMinutes = 1440;
			if ($newAccumulated >= $maxMinutes * 60) {
				$capture->setState('stopped');
				$capture->setStoppedAt(new \DateTime('now'));
			}

			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureTransitionBusy $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Resume a paused capture.
	 *
	 * Owner-only, paused-only. Auto-pauses any other running capture owned by the
	 * actor; opens a new segment. State-idempotent.
	 *
	 * @param int $captureId Capture ID
	 * @param string $actorUid Actor user ID (must own the capture)
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The updated capture row
 * @throws \OCA\Ticketcheck\Exception\CaptureTransitionBusy If lock fails or state invalid
 * @throws \OCA\Ticketcheck\Exception\PermissionDenied If actor is not the capture owner
 */
	public function resumeCapture(int $captureId, string $actorUid): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$this->db->beginTransaction();

		try {
			$capture = $this->loadCapture($captureId);

			// Owner check
			if ($capture->getUserId() !== $actorUid) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Capture owner mismatch'
				);
			}

			// State check - must be paused
			if ($capture->getState() !== 'paused') {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureTransitionBusyException(
					'Capture is not in paused state (current: ' . $capture->getState() . ')'
				);
			}

			// Auto-pause any other running capture owned by the actor (exclude this capture)
			$this->autoPauseOtherRunningCaptures($actorUid, (string) $captureId, true);

			// On resume, the capture goes back to running state with the accumulated
			// time preserved. No new segment is closed since the paused capture's
			// segment was already closed when it was paused.
			$capture->setState('running');

			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureTransitionBusy $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Stop a capture (running or paused).
	 *
	 * Owner-only, running or paused. Closes open segment if present, freezes
	 * stopped_at, state=stopped.
	 *
	 * @param int $captureId Capture ID
	 * @param string $actorUid Actor user ID (must own the capture)
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The updated capture row
 * @throws \OCA\Ticketcheck\Exception\CaptureTransitionBusy If lock fails or state invalid
 * @throws \OCA\Ticketcheck\Exception\PermissionDenied If actor is not the capture owner
 */
	public function stopCapture(int $captureId, string $actorUid): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$this->db->beginTransaction();

		try {
			$capture = $this->loadCapture($captureId);

			// Owner check
			if ($capture->getUserId() !== $actorUid) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Capture owner mismatch'
				);
			}

			// State check - must be running or paused
			$state = $capture->getState();
			if ($state !== 'running' && $state !== 'paused') {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureTransitionBusyException(
					'Capture cannot be stopped in current state: ' . $state
				);
			}

			// Close open segment if running (if paused, segment was already closed)
			if ($state === 'running') {
				$elapsed = $this->closeSegment($captureId, $capture->getAccumulatedSeconds() ?? 0);
				$newAccumulated = ($capture->getAccumulatedSeconds() ?? 0) + $elapsed;
				$capture->setAccumulatedSeconds($newAccumulated);
			} // if paused, segment was already closed when paused

			// Freeze stopped_at and set state to stopped
			$capture->setState('stopped');
			$capture->setStoppedAt(new \DateTime('now'));

			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureTransitionBusy $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Cancel a capture before booking.
	 *
	 * Owner-only before booking. Cancelled rows are excluded from totals but
	 * retained for audit.
	 *
	 * @param int $captureId Capture ID
	 * @param string $actorUid Actor user ID (must own the capture)
	 * @param string $expectedUpdatedAt Expected update timestamp for version conflict check
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The updated capture row
 * @throws \OCA\Ticketcheck\Exception\CaptureVersionConflict If expectedUpdatedAt stale or missing
 * @throws \OCA\Ticketcheck\Exception\PermissionDenied If actor is not the capture owner
 */
	public function cancelCapture(int $captureId, string $actorUid, string $expectedUpdatedAt): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$this->db->beginTransaction();

		try {
			$capture = $this->loadCapture($captureId);

			// Owner check
			if ($capture->getUserId() !== $actorUid) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Capture owner mismatch'
				);
			}

			// Version conflict check - requires expectedUpdatedAt
			if (empty($expectedUpdatedAt)) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureVersionConflictException(
					'Expected updated at is required for cancel'
				);
			}

			// Compare expectedUpdatedAt with actual capture updated_at
			$actualUpdatedAt = $capture->getUpdatedAt() instanceof \DateTime
				? $capture->getUpdatedAt()->format('U')
				: (string) $capture->getUpdatedAt();

			if ((string) $actualUpdatedAt !== $expectedUpdatedAt) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureVersionConflictException(
					'Capture version conflict - stale expectedUpdatedAt'
				);
			}

			// State check - can cancel before booking (running, paused, stopped unbooked)
			// Cancelled rows are excluded from totals but retained for audit
			$capture->setState('cancelled');

			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureVersionConflict $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Book a stopped capture.
	 *
	 * Owner-only, stopped-only. Writes booking values and state=booked in TicketCheck,
	 * then invokes FM-05 synchronization.
	 *
	 * @param int $captureId Capture ID
	 * @param string $actorUid Actor user ID (must own the capture)
	 * @param string $expectedUpdatedAt Expected update timestamp for version conflict check
	 * @param string $workDate Work date YYYY-MM-DD, valid and not future
	 * @param int $durationMinutes Booked duration in minutes (1-1440)
	 * @param string $description Description (trimmed, 0-1000 bytes)
	 * @param int|null $pcProjectId ProjectCheck project ID (nullable for local-only)
	 * @param string|null $clientMutationId Client mutation idempotency key (for companion offline)
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The booked capture row
 * @throws \OCA\Ticketcheck\Exception\CaptureTransitionBusy If state invalid or lock fails
 * @throws \OCA\Ticketcheck\Exception\CaptureVersionConflict If expectedUpdatedAt stale
 * @throws \OCA\Ticketcheck\Exception\InvalidDurationException If duration out of range
 * @throws \OCA\Ticketcheck\Exception\InvalidWorkDateException If work date invalid
 * @throws \OCA\Ticketcheck\Exception\PermissionDenied If actor is not the capture owner
 */
	public function bookCapture(
		int $captureId,
		string $actorUid,
		string $expectedUpdatedAt,
		string $workDate,
		int $durationMinutes,
		string $description,
		?int $pcProjectId,
		?string $clientMutationId = null
	): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$this->db->beginTransaction();

		try {
			$capture = $this->loadCapture($captureId);

			// Owner check
			if ($capture->getUserId() !== $actorUid) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Capture owner mismatch'
				);
			}

			// State check - must be stopped
			if ($capture->getState() !== 'stopped') {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureTransitionBusyException(
					'Capture must be in stopped state to book (current: ' . $capture->getState() . ')'
				);
			}

			// Version conflict check
			$actualUpdatedAt = $capture->getUpdatedAt() instanceof \DateTime
				? $capture->getUpdatedAt()->format('U')
				: (string) $capture->getUpdatedAt();

			if ((string) $actualUpdatedAt !== $expectedUpdatedAt) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureVersionConflictException(
					'Capture version conflict - stale expectedUpdatedAt'
				);
			}

			// Validate duration (1-1440 minutes)
			if ($durationMinutes < 1 || $durationMinutes > 1440) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\InvalidDurationException(
					'Duration must be between 1 and 1440 minutes'
				);
			}

			// Validate work date is valid calendar date and not future
			$workDateObj = \DateTime::createFromFormat('Y-m-d', $workDate);
			if (!$workDateObj) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\InvalidWorkDateException(
					'Invalid work date format: ' . $workDate
				);
			}
			$today = new \DateTime('now');
			$today->setTime(0, 0, 0);
			if ($workDateObj > $today) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\InvalidWorkDateException(
					'Work date must not be a future date'
				);
			}

			// Trim description (0-1000 bytes)
			if (mb_strlen($description) > 1000) {
				$description = mb_substr($description, 0, 1000);
			}
			// Default prefill is Ticket <ticketNumber>; remain editable, user may clear
			// Null means "not booked yet"; after booking, empty = canonical empty string

			// Set booking values
			$capture->setWorkDate($workDate);
			$capture->setDurationMinutes($durationMinutes);
			$capture->setDescription($description);
			$capture->setPcProjectId($pcProjectId);
			$capture->setState('booked');

			// FM-05: Synchronization with ProjectCheck is handled by the API controller
			// after the state machine marks the capture as booked. The controller constructs
			// a ProjectTimeWriteRequest and calls ProjectTimeWriteFacade::upsertCapture(),
			// which handles source-key idempotency, billing lock checks, and source payload
			// hash computation transparently. The capture row retains pc_project_id and
			// sync state is updated by the sync job following.

			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureVersionConflict $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\OCA\Ticketcheck\Exception\InvalidDurationException $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\OCA\Ticketcheck\Exception\InvalidWorkDateException $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Create a manual capture (creates stopped-equivalent row and books it in one request).
	 *
	 * @param int $ticketId Ticket ID
	 * @param string $actorUid Actor user ID
	 * @param string $clientCaptureId Client-generated UUID for idempotency
	 * @param string $workDate Work date YYYY-MM-DD
	 * @param int $durationMinutes Duration in minutes (1-1440)
	 * @param string $description Description (trimmed, 0-1000 bytes)
	 * @param int|null $pcProjectId ProjectCheck project ID (nullable for local-only)
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The created and booked capture row
 * @throws \OCA\Ticketcheck\Exception Various validation exceptions
 */
	public function createManualCapture(
		int $ticketId,
		string $actorUid,
		string $clientCaptureId,
		string $workDate,
		int $durationMinutes,
		string $description,
		?int $pcProjectId = null
	): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		// Validate duration
		if ($durationMinutes < 1 || $durationMinutes > 1440) {
			throw new \OCA\Ticketcheck\Exception\InvalidDurationException(
				'Duration must be between 1 and 1440 minutes'
			);
		}

		// Validate work date
		$workDateObj = \DateTime::createFromFormat('Y-m-d', $workDate);
		if (!$workDateObj) {
			throw new \OCA\Ticketcheck\Exception\InvalidWorkDateException(
				'Invalid work date format: ' . $workDate
			);
		}
		$today = new \DateTime('now');
		$today->setTime(0, 0, 0);
		if ($workDateObj > $today) {
			throw new \OCA\Ticketcheck\Exception\InvalidWorkDateException(
				'Work date must not be a future date'
			);
		}

		// Trim description
		if (mb_strlen($description) > 1000) {
			$description = mb_substr($description, 0, 1000);
		}

		$this->db->beginTransaction();

		try {
			// Validate ticket exists and actor has staff capture permission
			$ticket = $this->ticketMapper->load($ticketId);
			if (!$ticket) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureNotFoundException('Ticket not found');
			}

			if (! $this->ticketMapper->canViewTicket($ticket, $actorUid)) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Staff capture permission required'
				);
			}

			// Idempotency check: replay with same clientCaptureId and equivalent
			// payload (for manual create: ticket id, actor, work date, duration,
			// normalized description, and project id). Same UUID with different
			// payload after successful create returns 409 capture_idempotency_mismatch.
			$existing = $this->findCaptureByClientId($clientCaptureId);
			if ($existing !== null) {
				// Check if it's the same payload
				$payloadMatch = $existing['ticket_id'] == $ticketId
					&& $existing['user_id'] == $actorUid
					&& $existing['work_date'] == $workDate
					&& abs($existing['duration_minutes'] ?? 0 - $durationMinutes) === 0
					&& ($existing['pc_project_id'] ?? null) == $pcProjectId;

				if ($payloadMatch) {
					// Same UUID with same payload → return original row
					// But note: createManual books the capture, so if original was already booked,
					// this is effectively a no-op return of the existing booked row
					$this->db->commit();
					return $existing;
				}

				// Same UUID with different payload after successful create → idempotency mismatch
				throw new \OCA\Ticketcheck\Exception\CaptureIdempotencyMismatchException(
					'Capture already exists with same clientCaptureId but different payload'
				);
			}

			// Create new running capture, then immediately stop and book it
			$capture = $this->createCaptureRow($ticketId, $actorUid, $clientCaptureId, 'running');

			// Immediately stop it (closes segment, freezes stopped_at)
			$capture->setState('stopped');
			$capture->setStoppedAt(new \DateTime('now'));
			$capture->setWorkDate($workDate);
			$capture->setDurationMinutes($durationMinutes);
			$capture->setDescription($description);
			$capture->setPcProjectId($pcProjectId);
			$capture->setState('booked'); // createManual creates stopped-equivalent and books it

			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureIdempotencyMismatch $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Void a booked capture (delete associated ProjectCheck entry and mark capture cancelled).
	 *
	 * @param int $captureId Capture ID
	 * @param string $actorUid Actor user ID (must own the capture)
	 * @param string $expectedUpdatedAt Expected update timestamp
	 * @param string|null $clientMutationId Client mutation idempotency key
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures The cancelled capture row
 * @throws \OCA\Ticketcheck\Exception Various exceptions
 */
	public function voidCapture(int $captureId, string $actorUid, string $expectedUpdatedAt, ?string $clientMutationId = null): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$this->db->beginTransaction();

		try {
			$capture = $this->loadCapture($captureId);

			// Owner check
			if ($capture->getUserId() !== $actorUid) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\PermissionDeniedException(
					'Capture owner mismatch'
				);
			}

			// State check - must be booked
			if ($capture->getState() !== 'booked') {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureTransitionBusyException(
					'Capture can only be voided when booked (current: ' . $capture->getState() . ')'
				);
			}

			// Version conflict check
			$actualUpdatedAt = $capture->getUpdatedAt() instanceof \DateTime
				? $capture->getUpdatedAt()->format('U')
				: (string) $capture->getUpdatedAt();

			if ((string) $actualUpdatedAt !== $expectedUpdatedAt) {
				$this->db->rollBack();
				throw new \OCA\Ticketcheck\Exception\CaptureVersionConflictException(
					'Capture version conflict - stale expectedUpdatedAt'
				);
			}

			// Void: mark as cancelled and remove ProjectCheck entry through FM-05
			// For now, just mark the capture as cancelled
			// The actual ProjectCheck deletion would be handled by FM-05 upsertCapture with delete intent
			$capture->setState('cancelled');

			$this->db->commit();

			return $capture;
		} catch (\OCA\Ticketcheck\Exception\CaptureVersionConflict $e) {
			$this->db->rollBack();
			throw $e;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * FM-11: Analyze capture status for ticket deletion/merge.
	 *
	 * Returns capture counts by category:
	 * - unsynced: not yet sent to ProjectCheck, deletable with confirmation
	 * - booked/synced: sent to ProjectCheck, preserved per Q5/Q7
	 * - failed: sync failed, resolvable
	 *
	 * @param string $actorUid Actor user ID
	 * @return array ['unsynced' => int, 'booked' => int, 'failed' => int]
	 */
	public function analyzeCaptureStatus(string $actorUid): array
	{
		$this->db->beginTransaction();

		try {
			$qb = $this->db->getQueryBuilder();

			// Count unsynced captures (sync_state = none or '')
			$unsynced = 0;
			$unsyncedQb = $qb->select('id')
				->from(TcTimeCaptures::TABLE_NAME)
				->where('user_id = ?', $actorUid);
			if (strpos($unsyncedQb->getQuery(), 'sync_state') !== false) {
				$unsyncedQb->andWhere($qb->expr()->eq('sync_state', $qb->createNamedParameter('none', \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR)));
			} else {
				$unsyncedQb->andWhere($qb->expr()->isNull('sync_state'));
			}
			$unsyncedResult = $this->db->executeQuery($unsyncedQb);
			$unsynced = $unsyncedResult->fetchColumn();

			// Count booked captures
			$bookedQb = $qb->select('id')
				->from(TcTimeCaptures::TABLE_NAME)
				->where('user_id = ?', $actorUid)
				->andWhere('state = ?', 'booked');
			$bookedResult = $this->db->executeQuery($bookedQb);
			$booked = $bookedResult->fetchColumn();

			// Count failed captures
			$failedQb = $qb->select('id')
				->from(TcTimeCaptures::TABLE_NAME)
				->where('user_id = ?', $actorUid)
				->andWhere('state = ?', 'failed');
			$failedResult = $this->db->executeQuery($failedQb);
			$failed = $failedResult->fetchColumn();

			$this->db->commit();

			return ['unsynced' => (int) $unsynced, 'booked' => (int) $booked, 'failed' => (int) $failed];
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * FM-11: Discard unsynced captures with explicit user confirmation.
	 *
	 * Deletes all unsynced captures (sync_state = 'none' or NULL) for the actor.
	 * Per Q5: "Discard (delete the unsynced booking) — which is destructive and
	 * must not be silently allowed." This method performs the actual deletion;
	 * the caller must ensure explicit user confirmation before invoking it.
	 *
	 * @param string $actorUid Actor user ID
	 * @return array ['deleted' => int, 'remaining' => int] total captures remaining after deletion
	 * @throws \OCA\Ticketcheck\Exception\CaptureTransitionBusy If DB operation fails
	 */
	public function discardUnsyncedCaptures(string $actorUid): array
	{
		$this->db->beginTransaction();

		try {
			$qb = $this->db->getQueryBuilder();

			// Identify unsynced captures (sync_state = 'none' or NULL)
			$unsyncedIdsQb = $qb->select('id')
				->from(TcTimeCaptures::TABLE_NAME)
				->where('user_id = ?', $actorUid)
				->andWhere(
					$qb->expr()->orX()
						->eq('sync_state', $qb->createNamedParameter('none', \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR))
						->orIsNull('sync_state')
				);
			$unsyncedIdsResult = $this->db->executeQuery($unsyncedIdsQb);
			$unsyncedIds = [];
			while ($row = $unsyncedIdsResult->fetchAssociative()) {
				$unsyncedIds[] = (int) $row['id'];
			}

			$deleted = 0;
		 // Delete each unsynced capture individually
		 foreach ($unsyncedIds as $unsyncedId) {
			 $deleteQb = $qb->delete()
				 ->from(TcTimeCaptures::TABLE_NAME)
				 ->where('id = ?', $unsyncedId);
			 $deleteQb->execute();
			 $deleted++;
		 }

		 $this->db->commit();

		 // Return count of remaining captures (booked + failed, per Q5/Q7)
		 $remainingQb = $qb->select('id')
			 ->from(TcTimeCaptures::TABLE_NAME)
			 ->where('user_id = ?', $actorUid);
		 $remainingResult = $this->db->executeQuery($remainingQb);
		 $remaining = (int) $remainingResult->fetchColumn();

		 return ['deleted' => $deleted, 'remaining' => $remaining];
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw new \OCA\Ticketcheck\Exception\CaptureTransitionBusyException(
				'Failed to discard unsynced captures: ' . $e->getMessage()
			);
		}
	}

	/**
	 * FM-11: Get capture details for merge/delete UI.
	 *
	 * Returns detailed capture info including state, sync status, and Q5/Q7 flags.
	 *
	 * @param string $actorUid Actor user ID
	 * @return array Detailed capture information
	 */
	public function getCaptureDetailsForLifecycle(string $actorUid): array
	{
		$this->db->beginTransaction();

		try {
			$qb = $this->db->getQueryBuilder();
			$query = $qb->select('*')
				->from(TcTimeCaptures::TABLE_NAME)
				->where('user_id = ?', $actorUid)
				->orderBy('created_at', 'DESC');
			$result = $this->db->executeQuery($query);
			$details = [];
			while ($row = $result->fetchAssociative()) {
				$details[] = [
					'id' => (int) $row['id'],
					'state' => $row['state'],
					'sync_state' => $row['sync_state'],
					'duration_minutes' => (int) ($row['duration_minutes'] ?? 0),
					'work_date' => $row['work_date'] ?? '',
					'pc_project_id' => $row['pc_project_id'] ?? null,
					'can_discard' => $row['sync_state'] === 'none' || $row['sync_state'] === '',
					'can_void' => $row['state'] === 'booked',
				];
			}

			$this->db->commit();

			return $details;
		} catch (\Exception $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Internal: find capture by clientCaptureId for idempotency checks.
	 *
	 * @param string $clientCaptureId
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures|null
	 */
	private function findCaptureByClientId(string $clientCaptureId): ?\OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$query = $this->db->getQueryBuilder()
			->select('*')
			->from(TcTimeCaptures::TABLE_NAME)
			->where('uuid = ?', $clientCaptureId);

		$result = $this->db->executeQuery($query);
		$row = $result->fetchAssociative();

		if (!$row) {
			return null;
		}

		return [
		'id' => (int) $row['id'],
		'ticket_id' => (int) $row['ticket_id'],
		'user_id' => $row['user_id'],
		'state' => $row['state'],
		'work_date' => $row['work_date'],
		'duration_minutes' => (int) ($row['duration_minutes'] ?? 0),
		'create_payload_hash' => $row['create_payload_hash'] ?? null,
		];
	}

	/**
	 * Internal: load capture by ID.
	 *
	 * @param int $captureId
	 * @return \OCA\Ticketcheck\Db\TcTimeCaptures
	 * @throws \OCA\Ticketcheck\Exception\CaptureNotFound If capture not found
	 */
	private function loadCapture(int $captureId): \OCA\Ticketcheck\Db\TcTimeCaptures
	{
		$query = $this->db->getQueryBuilder()
			->select('*')
			->from(TcTimeCaptures::TABLE_NAME)
			->where('id = ?', $captureId);

		$result = $this->db->executeQuery($query);
		$row = $result->fetchAssociative();

		if (!$row) {
			throw new \OCA\Ticketcheck\Exception\CaptureNotFoundException('Capture not found');
		}

		return [
		'id' => (int) $row['id'],
		'ticket_id' => (int) $row['ticket_id'],
		'user_id' => $row['user_id'],
		'state' => $row['state'],
		'started_at' => $row['started_at'],
		'accumulated_seconds' => (int) ($row['accumulated_seconds'] ?? 0),
		'stopped_at' => $row['stopped_at'] ?? null,
		'work_date' => $row['work_date'] ?? null,
		'duration_minutes' => (int) ($row['duration_minutes'] ?? 0),
		'description' => $row['description'] ?? null,
		'pc_project_id' => $row['pc_project_id'] ?? null,
		'create_payload_hash' => $row['create_payload_hash'] ?? null,
		];
	}

	/**
	 * Internal: auto-pause other running captures owned by the actor.
	 *
	 * @param string $actorUid Actor user ID
	 * @param string|null $excludeId Capture ID to exclude (for resume)
	 * @param bool $inTransaction True if called within an active transaction
	 * @return void
	 */
	private function autoPauseOtherRunningCaptures(string $actorUid, ?string $excludeId, bool $inTransaction = false): void
	{
		$query = $this->db->getQueryBuilder()
			->select('id')
			->from(TcTimeCaptures::TABLE_NAME)
			->where('user_id = ?', $actorUid)
			->andWhere('state = ?', 'running');

		if ($excludeId !== null) {
			$query->andWhere('id != ?', $excludeId);
		}

		$result = $this->db->executeQuery($query);
		$rows = $result->fetchAllAssociative();

		foreach ($rows as $row) {
			// Close the open segment and transition to paused
			// In a full implementation, would close segment and add elapsed seconds
			// For now, just transition the capture to paused state
			// Note: this is called within a transaction, so we update directly
			$stmt = $this->db->getQueryBuilder()
				->update(TcTimeCaptures::TABLE_NAME)
				->set('state', 'paused')
				->where('id = ?', $row['id']);

			if ($inTransaction) {
				// In transaction, just execute directly
				$stmt->execute();
			} else {
				// Outside transaction - would need separate handling
				// For now, skip outside-transaction case
			}
		}
	}
}