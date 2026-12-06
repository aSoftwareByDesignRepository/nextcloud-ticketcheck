<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\TcTimeCaptureMapper;
use OCA\Ticketcheck\Db\TcTimeCaptureSegmentMapper;
use OCA\Ticketcheck\Db\TcTimeCaptureSegments;
use OCA\Ticketcheck\Db\TcTicketPcProjectMapper;
use OCA\Ticketcheck\Db\TcTimeCaptures;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Exception\CaptureIdempotencyMismatchException;
use OCA\Ticketcheck\Exception\CaptureNotFoundException;
use OCA\Ticketcheck\Exception\CaptureTransitionBusyException;
use OCA\Ticketcheck\Exception\CaptureVersionConflictException;
use OCA\Ticketcheck\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/** Server-authoritative capture state machine. All mutating operations are owner-scoped. */
class TimerStateMachine
{
	private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
	private const MAX_SECONDS = 86400;

	public function __construct(
		private readonly TcTimeCaptureMapper $captureMapper,
		private readonly TcTimeCaptureSegmentMapper $segmentMapper,
		private readonly TicketMapper $ticketMapper,
		private readonly ProjectCheckIntegrationService $projectCheck,
		private readonly TcTicketPcProjectMapper $billingProjectMapper,
		private readonly IDBConnection $db,
		private readonly ILockingProvider $locking,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	/** @return array<string,mixed> spec §11.1a capture-list envelope */
	public function listCaptures(int $ticketId, string $actorUid, bool $includeTeam, int $offset = 0, int $limit = 50): array
	{
		$this->assertFeatureEnabled();
		$limit = max(1, min(50, $limit));
		$offset = max(0, $offset);
		$rows = $this->captureMapper->findByTicketVisible($ticketId, $actorUid, $includeTeam, $limit + 1, $offset);
		$hasMore = count($rows) > $limit;
		$rows = array_slice($rows, 0, $limit);

		foreach ($rows as $capture) {
			if ($capture->getState() === TcTimeCaptures::STATE_RUNNING) {
				$this->enforceCap($capture);
			}
			$this->assertSegmentInvariant($capture);
		}
		$visibleLinks = $this->reconcileVisibleLinks($actorUid, $rows);

		$all = $this->captureMapper->findAllByTicket($ticketId);
		$ownCaptured = 0;
		$ownBooked = 0;
		$teamCaptured = 0;
		$teamBooked = 0;
		$ownUnsynced = 0;
		$teamUnsynced = 0;
		$ownCount = 0;
		$runningElapsed = 0;
		foreach ($all as $capture) {
			if ($capture->getState() === TcTimeCaptures::STATE_CANCELLED) {
				continue;
			}
			$isOwner = hash_equals($capture->getUserId(), $actorUid);
			if (!$isOwner && !$includeTeam) {
				continue;
			}
			$seconds = $this->evidenceSeconds($capture);
			$booked = $capture->getState() === TcTimeCaptures::STATE_BOOKED ? (int)($capture->getDurationMinutes() ?? 0) : 0;
			$unsynced = $capture->getState() === TcTimeCaptures::STATE_BOOKED && in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_PENDING, TcTimeCaptures::SYNC_FAILED, TcTimeCaptures::SYNC_BLOCKED], true) ? 1 : 0;
			if ($isOwner) {
				$ownCaptured += $seconds;
				$ownBooked += $booked;
				$ownUnsynced += $unsynced;
				$ownCount++;
				if ($capture->getState() === TcTimeCaptures::STATE_RUNNING) {
					$runningElapsed += $seconds;
				}
			} else {
				$teamCaptured += $seconds;
				$teamBooked += $booked;
				$teamUnsynced += $unsynced;
			}
		}

		$serverNow = $this->now();
		$defaultProject = $this->projectCheck->defaultProjectForActor($ticketId, $actorUid);
		$projectIds = [];
		foreach ($rows as $capture) {
			if ($capture->getPcProjectId() !== null && hash_equals($capture->getUserId(), $actorUid)) {
				$projectIds[] = (int)$capture->getPcProjectId();
			}
		}
		if ($defaultProject['projectId'] !== null) {
			$projectIds[] = (int)$defaultProject['projectId'];
		}
		$projectIdentities = $this->projectCheck->describeProjects($actorUid, $projectIds);
		return [
			'serverNow' => $this->rfc3339($serverNow),
			'captures' => array_map(fn(TcTimeCaptures $capture): array => $this->serializeCapture(
				$capture,
				$actorUid,
				$this->visibleLinkForCapture($capture, $visibleLinks),
				$this->projectIdentityForCapture($capture, $actorUid, $projectIdentities)
			), $rows),
			'offset' => $offset,
			'limit' => $limit,
			'hasMore' => $hasMore,
			'actorHasCaptureHistory' => $this->captureMapper->actorHasCaptureHistory($actorUid),
			'totals' => [
				'ownCapturedSeconds' => $ownCaptured,
				'ownBookedMinutes' => $ownBooked,
				'ownRunningElapsedSeconds' => $runningElapsed,
				'ownCaptureCount' => $ownCount,
				'ownUnsyncedCount' => $ownUnsynced,
				'teamCapturedSeconds' => $includeTeam ? $teamCaptured : null,
				'teamBookedMinutes' => $includeTeam ? $teamBooked : null,
				'teamUnsyncedCount' => $includeTeam ? $teamUnsynced : null,
			],
			'defaultPcProjectId' => $defaultProject['projectId'],
			'defaultPcProjectUnavailable' => $defaultProject['unavailable'],
			'defaultPcProject' => $defaultProject['projectId'] === null ? null : $this->projectIdentityWire(
				(int)$defaultProject['projectId'],
				$projectIdentities[(int)$defaultProject['projectId']] ?? null
			),
			'capabilities' => $this->projectCheck->capabilities($actorUid),
			'runningElsewhere' => $this->runningElsewhere($ticketId, $actorUid),
		];
	}

	/** Spec §5.2/FM-07: expose the actor's timer on another ticket for the switch banner. */
	private function runningElsewhere(int $ticketId, string $actorUid): ?array
	{
		$running = $this->captureMapper->findRunningForUser($actorUid);
		if ($running === null || (int)$running->getTicketId() === $ticketId) {
			return null;
		}
		$this->enforceCap($running);
		$fresh = $this->captureMapper->findById((int)$running->getId());
		if ($fresh === null || $fresh->getState() !== TcTimeCaptures::STATE_RUNNING) {
			return null;
		}
		return [
			'captureId' => (int)$fresh->getId(),
			'ticketId' => (int)$fresh->getTicketId(),
			'ticketNumber' => (string)$fresh->getTicketNumber(),
			'elapsedSeconds' => $this->evidenceSeconds($fresh),
			'updatedAt' => $this->rfc3339((string)$fresh->getUpdatedAt()),
		];
	}

	public function startCapture(int $ticketId, string $actorUid, string $clientCaptureId): TcTimeCaptures
	{
		$this->assertFeatureEnabled();
		$this->assertUuid($clientCaptureId, 'clientCaptureId');
		$ticket = $this->loadTicket($ticketId);
		$payloadHash = $this->creationHash('start', $ticketId, $actorUid, '', 0, null);

		return $this->withUserLock($actorUid, function () use ($ticketId, $actorUid, $clientCaptureId, $payloadHash, $ticket): TcTimeCaptures {
			$existing = $this->captureMapper->findByUuid($clientCaptureId);
			if ($existing !== null) {
				$this->assertCreateReplay($existing, $actorUid, $payloadHash);
				return $existing;
			}
			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$nowText = $now->format('Y-m-d H:i:s');
			$capture = new TcTimeCaptures();
			$capture->setUuid($clientCaptureId);
			$capture->setCreatePayloadHash($payloadHash);
			$capture->setTicketId($ticketId);
			$capture->setTicketNumber($ticket->getTicketNumber());
			$capture->setUserId($actorUid);
			$capture->setState(TcTimeCaptures::STATE_RUNNING);
			$capture->setStartedAt($nowText);
			$capture->setAccumulatedSeconds(0);
			$capture->setSyncState(TcTimeCaptures::SYNC_NONE);
			$capture->setSyncAttempts(0);
			$capture->setCreatedAt($nowText);
			$capture->setUpdatedAt($nowText);

			$this->db->beginTransaction();
			try {
				foreach ($this->captureMapper->findRunningByUser($actorUid) as $running) {
					$this->assertSegmentInvariant($running);
					$this->pauseCaptureInTransaction($running, $now);
				}
				$inserted = $this->captureMapper->insert($capture);
				$segment = new TcTimeCaptureSegments();
				$segment->setCaptureId((int)$inserted->getId());
				$segment->setStartedAt($nowText);
				$this->segmentMapper->insert($segment);
				$this->db->commit();
				return $inserted;
			} catch (DbException $e) {
				$this->db->rollBack();
				if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					$winner = $this->captureMapper->findByUuid($clientCaptureId);
					if ($winner !== null) {
						$this->assertCreateReplay($winner, $actorUid, $payloadHash);
						return $winner;
					}
				}
				throw $e;
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		});
	}

	public function createManualCapture(int $ticketId, string $actorUid, string $clientCaptureId, string $workDate, int $durationMinutes, string $description, ?int $pcProjectId, string $workDateTimezone = 'UTC'): TcTimeCaptures
	{
		$this->assertFeatureEnabled();
		$this->assertUuid($clientCaptureId, 'clientCaptureId');
		[$workDate, $durationMinutes, $description, $pcProjectId] = $this->validatedBookingInput($workDate, $durationMinutes, $description, $pcProjectId, $workDateTimezone);
		$ticket = $this->loadTicket($ticketId);
		$payloadHash = $this->creationHash('manual', $ticketId, $actorUid, $workDate, $durationMinutes, $pcProjectId, $description);

		return $this->withUserLock($actorUid, function () use ($ticketId, $actorUid, $clientCaptureId, $workDate, $durationMinutes, $description, $pcProjectId, $payloadHash, $ticket): TcTimeCaptures {
			$capture = null;
			$existing = $this->captureMapper->findByUuid($clientCaptureId);
			if ($existing !== null) {
				$this->assertCreateReplay($existing, $actorUid, $payloadHash);
				$capture = $existing;
			} else {
				$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
				$nowText = $now->format('Y-m-d H:i:s');
				$capture = new TcTimeCaptures();
				$capture->setUuid($clientCaptureId);
				$capture->setCreatePayloadHash($payloadHash);
				$capture->setTicketId($ticketId);
				$capture->setTicketNumber($ticket->getTicketNumber());
				$capture->setUserId($actorUid);
				$capture->setState(TcTimeCaptures::STATE_BOOKED);
				$capture->setStartedAt($nowText);
				$capture->setAccumulatedSeconds($durationMinutes * 60);
				$capture->setStoppedAt($nowText);
				$capture->setWorkDate($workDate);
				$capture->setDurationMinutes($durationMinutes);
				$capture->setDescription($description);
				$capture->setPcProjectId($pcProjectId);
				$capture->setSyncState($pcProjectId === null ? TcTimeCaptures::SYNC_NONE : TcTimeCaptures::SYNC_PENDING);
				$capture->setSyncAttempts(0);
				$capture->setCreatedAt($nowText);
				$capture->setUpdatedAt($nowText);
				try {
					$capture = $this->captureMapper->insert($capture);
				} catch (DbException $e) {
					if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
						$winner = $this->captureMapper->findByUuid($clientCaptureId);
						if ($winner !== null) {
							$this->assertCreateReplay($winner, $actorUid, $payloadHash);
							$capture = $winner;
						}
					}
					if ($capture->getId() === null) {
						throw $e;
					}
				}
			}

			if ($capture->getSyncState() === TcTimeCaptures::SYNC_PENDING) {
				$this->syncBookedCapture($capture);
				return $this->captureMapper->findById((int)$capture->getId()) ?? $capture;
			}
			return $capture;
		});
	}


	public function pauseCapture(int $captureId, string $actorUid, string $expectedUpdatedAt = ''): TcTimeCaptures
	{
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid, $expectedUpdatedAt): TcTimeCaptures {
			return $this->stateTransitionLocked($captureId, $actorUid, $expectedUpdatedAt, TcTimeCaptures::STATE_RUNNING, TcTimeCaptures::STATE_PAUSED, function (TcTimeCaptures $capture, \DateTimeImmutable $now): void {
				$this->closeOpenSegmentEvidence($capture, $now);
				$capture->setState(TcTimeCaptures::STATE_PAUSED);
			});
		});
	}

	public function resumeCapture(int $captureId, string $actorUid, string $expectedUpdatedAt = ''): TcTimeCaptures
	{
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid, $expectedUpdatedAt): TcTimeCaptures {
			$capture = $this->loadOwnedCapture($captureId, $actorUid);
			if ($capture->getState() === TcTimeCaptures::STATE_RUNNING) {
				return $capture;
			}
			if ($capture->getState() !== TcTimeCaptures::STATE_PAUSED) {
				throw new ValidationException(['state' => 'invalid_capture_state'], 'invalid_capture_state');
			}
			if ($expectedUpdatedAt !== '') {
				$this->assertExpectedToken($capture, $expectedUpdatedAt);
			}

			$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
			$nowText = $now->format('Y-m-d H:i:s');
			$originalUpdatedAt = $capture->getUpdatedAt();
			$capture->setState(TcTimeCaptures::STATE_RUNNING);
			$capture->setUpdatedAt(TcTimeCaptures::nextUpdatedAt($originalUpdatedAt, $now));

			$this->db->beginTransaction();
			try {
				foreach ($this->captureMapper->findRunningByUser($actorUid) as $running) {
					if ((int)$running->getId() !== $captureId) {
						$this->assertSegmentInvariant($running);
						$this->pauseCaptureInTransaction($running, $now);
					}
				}
				$segment = new TcTimeCaptureSegments();
				$segment->setCaptureId($captureId);
				$segment->setStartedAt($nowText);
				$this->segmentMapper->insert($segment);
				$affected = $this->captureMapper->updateGuarded($capture, TcTimeCaptures::STATE_PAUSED, $originalUpdatedAt);
				if ($affected !== 1) {
					throw new CaptureVersionConflictException();
				}
				$this->db->commit();
				return $capture;
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		});
	}


	public function stopCapture(int $captureId, string $actorUid, string $expectedUpdatedAt = ''): TcTimeCaptures
	{
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid, $expectedUpdatedAt): TcTimeCaptures {
			$capture = $this->loadOwnedCapture($captureId, $actorUid);
			if ($capture->getState() === TcTimeCaptures::STATE_STOPPED) {
				return $capture;
			}
			if (!in_array($capture->getState(), [TcTimeCaptures::STATE_RUNNING, TcTimeCaptures::STATE_PAUSED], true)) {
				throw new ValidationException(['state' => 'invalid_capture_state'], 'invalid_capture_state');
			}
			return $this->stateTransitionLocked($captureId, $actorUid, $expectedUpdatedAt, $capture->getState(), TcTimeCaptures::STATE_STOPPED, function (TcTimeCaptures $capture, \DateTimeImmutable $now): void {
				$this->closeOpenSegmentEvidence($capture, $now);
				$capture->setState(TcTimeCaptures::STATE_STOPPED);
				$capture->setStoppedAt($now->format('Y-m-d H:i:s'));
			});
		});
	}

	public function bookCapture(int $captureId, string $actorUid, string $expectedUpdatedAt, string $workDate, int $durationMinutes, string $description, ?int $pcProjectId, string $workDateTimezone = 'UTC'): TcTimeCaptures
	{
		[$workDate, $durationMinutes, $description, $pcProjectId] = $this->validatedBookingInput($workDate, $durationMinutes, $description, $pcProjectId, $workDateTimezone);
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid, $expectedUpdatedAt, $workDate, $durationMinutes, $description, $pcProjectId): TcTimeCaptures {
			$capture = $this->loadOwnedCapture($captureId, $actorUid);
			if ($this->rawEvidenceSeconds($capture) > self::MAX_SECONDS) {
				throw new ValidationException(['durationMinutes' => 'duration_exceeds_entry_limit'], 'duration_exceeds_entry_limit');
			}
			$capture = $this->stateTransitionLocked($captureId, $actorUid, $expectedUpdatedAt, TcTimeCaptures::STATE_STOPPED, TcTimeCaptures::STATE_BOOKED, function (TcTimeCaptures $capture) use ($workDate, $durationMinutes, $description, $pcProjectId): void {
				$capture->setState(TcTimeCaptures::STATE_BOOKED);
				$capture->setWorkDate($workDate);
				$capture->setDurationMinutes($durationMinutes);
				$capture->setDescription($description);
				$capture->setPcProjectId($pcProjectId);
				$capture->setSyncState($pcProjectId === null ? TcTimeCaptures::SYNC_NONE : TcTimeCaptures::SYNC_PENDING);
				$capture->setSyncError(null);
				$capture->setSyncNextAt(null);
			}, true);
			if ($capture->getSyncState() === TcTimeCaptures::SYNC_PENDING) {
				$this->syncBookedCapture($capture);
				return $this->captureMapper->findById($captureId) ?? $capture;
			}
			return $capture;
		});
	}


	public function correctCapture(int $captureId, string $actorUid, string $expectedUpdatedAt, string $workDate, int $durationMinutes, string $description, ?int $pcProjectId, bool $confirmRemoveAccounting = false, string $workDateTimezone = 'UTC'): TcTimeCaptures
	{
		[$workDate, $durationMinutes, $description, $pcProjectId] = $this->validatedBookingInput($workDate, $durationMinutes, $description, $pcProjectId, $workDateTimezone);
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid, $expectedUpdatedAt, $workDate, $durationMinutes, $description, $pcProjectId, $confirmRemoveAccounting): TcTimeCaptures {
			$current = $this->loadOwnedCapture($captureId, $actorUid);
			$this->assertExpectedToken($current, $expectedUpdatedAt);
			$this->guardProjectCheckLink($current);

			$removingAccounting = $current->getPcProjectId() !== null && $pcProjectId === null && $current->getPcTimeEntryId() !== null;
			if ($removingAccounting && !$confirmRemoveAccounting) {
				throw new ValidationException(['pcProjectId' => 'accounting_removal_not_allowed'], 'accounting_removal_not_allowed');
			}
			if ($removingAccounting) {
				$result = $this->projectCheck->deleteCapture($actorUid, (int)$current->getPcTimeEntryId());
				if (!$result['ok'] && ($result['code'] ?? '') !== 'missing') {
					$this->markSyncFailure($current, (string)($result['code'] ?? 'unavailable'));
					throw new ValidationException(['pcProjectId' => $this->wireCode((string)($result['code'] ?? 'projectcheck_unavailable'))], $this->wireCode((string)($result['code'] ?? 'projectcheck_unavailable')));
				}
			}

			$capture = $this->stateTransitionLocked($captureId, $actorUid, $expectedUpdatedAt, TcTimeCaptures::STATE_BOOKED, TcTimeCaptures::STATE_BOOKED, function (TcTimeCaptures $capture) use ($workDate, $durationMinutes, $description, $pcProjectId, $removingAccounting): void {
				$capture->setWorkDate($workDate);
				$capture->setDurationMinutes($durationMinutes);
				$capture->setDescription($description);
				$capture->setPcProjectId($pcProjectId);
				if ($removingAccounting) {
					$capture->setPcTimeEntryId(null);
				}
				$capture->setSyncState($pcProjectId === null ? TcTimeCaptures::SYNC_NONE : TcTimeCaptures::SYNC_PENDING);
				$capture->setSyncError(null);
				$capture->setSyncNextAt(null);
			}, true);
			if ($capture->getSyncState() === TcTimeCaptures::SYNC_PENDING) {
				$this->syncBookedCapture($capture);
				return $this->captureMapper->findById($captureId) ?? $capture;
			}
			return $capture;
		});
	}



	/** Counts for deletion impact analysis; categories must remain distinct for operator copy. */
	public function deletionImpact(int $ticketId): array
	{
		$rows = $this->captureMapper->findAllByTicket($ticketId);
		$out = ['unbooked' => 0, 'booked_synced' => 0, 'booked_unsynced' => 0, 'total' => count($rows)];
		foreach ($rows as $capture) {
			if ($capture->getState() === TcTimeCaptures::STATE_BOOKED) {
				if (in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_PENDING, TcTimeCaptures::SYNC_FAILED, TcTimeCaptures::SYNC_BLOCKED], true)) {
					$out['booked_unsynced']++;
				} else {
					$out['booked_synced']++;
				}
			} elseif ($capture->getState() !== TcTimeCaptures::STATE_CANCELLED) {
				$out['unbooked']++;
			}
		}
		return $out;
	}

	/**
	 * Ticket deletion precondition + cleanup. Booked unsynced rows block deletion;
	 * active/stopped unbooked evidence is cancelled and billing defaults are removed.
	 * ProjectCheck rows are never deleted here.
	 */
	public function prepareTicketDeletion(int $ticketId): void
	{
		$impact = $this->deletionImpact($ticketId);
		if ($impact['booked_unsynced'] > 0) {
			throw new \InvalidArgumentException('capture_sync_unresolved');
		}
		$rows = $this->captureMapper->findAllByTicket($ticketId);
		foreach ($rows as $capture) {
			if (!in_array($capture->getState(), [TcTimeCaptures::STATE_RUNNING, TcTimeCaptures::STATE_PAUSED, TcTimeCaptures::STATE_STOPPED], true)) {
				continue;
			}
			try {
				$this->cancelCapture((int)$capture->getId(), (string)$capture->getUserId(), (string)$capture->getUpdatedAt());
			} catch (\Throwable $e) {
				throw new \InvalidArgumentException('capture_cancel_failed', 0, $e);
			}
		}
		$this->billingProjectMapper->deleteByTicketId($ticketId);
	}

	/** Delete local capture evidence rows for a ticket. Caller must already hold the ticket-delete transaction. */
	public function deleteRowsForTicket(int $ticketId): void
	{
		foreach ($this->captureMapper->findAllByTicket($ticketId) as $capture) {
			$this->segmentMapper->deleteByCaptureId((int)$capture->getId());
			$this->captureMapper->delete($capture);
		}
	}

	/** Merge unbooked captures/defaults into the survivor inside the merge transaction. */
	public function transferOnMerge(int $sourceTicketId, int $targetTicketId): void
	{
		$rows = $this->captureMapper->findAllByTicket($sourceTicketId);
		foreach ($rows as $capture) {
			if ($capture->getState() === TcTimeCaptures::STATE_BOOKED) {
				continue;
			}
			$capture->setTicketId($targetTicketId);
			$capture->setUpdatedAt(TcTimeCaptures::nextUpdatedAt($capture->getUpdatedAt(), new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
			$this->captureMapper->update($capture);
		}
		$sourceDefault = $this->billingProjectMapper->findByTicketId($sourceTicketId);
		if ($sourceDefault !== null) {
			if ($this->billingProjectMapper->findByTicketId($targetTicketId) === null) {
				$sourceDefault->setTicketId($targetTicketId);
				$this->billingProjectMapper->update($sourceDefault);
			} else {
				$this->billingProjectMapper->deleteByTicketId($sourceTicketId);
			}
		}
	}

	public function cancelCapture(int $captureId, string $actorUid, string $expectedUpdatedAt): TcTimeCaptures
	{
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid, $expectedUpdatedAt): TcTimeCaptures {
			$capture = $this->loadOwnedCapture($captureId, $actorUid);
			if ($capture->getState() === TcTimeCaptures::STATE_CANCELLED) {
				return $capture;
			}
			if (!in_array($capture->getState(), [TcTimeCaptures::STATE_RUNNING, TcTimeCaptures::STATE_PAUSED, TcTimeCaptures::STATE_STOPPED], true)) {
				throw new ValidationException(['state' => 'invalid_capture_state'], 'invalid_capture_state');
			}
			return $this->stateTransitionLocked($captureId, $actorUid, $expectedUpdatedAt, $capture->getState(), TcTimeCaptures::STATE_CANCELLED, function (TcTimeCaptures $capture, \DateTimeImmutable $now): void {
				$this->closeOpenSegmentEvidence($capture, $now);
				$capture->setState(TcTimeCaptures::STATE_CANCELLED);
				$capture->setStoppedAt($now->format('Y-m-d H:i:s'));
				$capture->setSyncState(TcTimeCaptures::SYNC_NONE);
			});
		});
	}


	public function voidCapture(int $captureId, string $actorUid, string $expectedUpdatedAt): TcTimeCaptures
	{
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid, $expectedUpdatedAt): TcTimeCaptures {
			$capture = $this->loadOwnedCapture($captureId, $actorUid);
			if ($capture->getState() !== TcTimeCaptures::STATE_BOOKED) {
				throw new ValidationException(['state' => 'invalid_capture_state'], 'invalid_capture_state');
			}
			$missingAlready = $capture->getSyncState() === TcTimeCaptures::SYNC_BLOCKED && $capture->getSyncError() === 'projectcheck_entry_missing';
			if (!in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_NONE, TcTimeCaptures::SYNC_SYNCED], true) && !$missingAlready) {
				throw new ValidationException(['syncState' => 'invalid_capture_state'], 'invalid_capture_state');
			}
			$this->assertExpectedToken($capture, $expectedUpdatedAt);
			if ($capture->getPcTimeEntryId() !== null && !$missingAlready) {
				$this->guardProjectCheckLink($capture);
			}
			if ($capture->getPcTimeEntryId() !== null && !$missingAlready) {
				$result = $this->projectCheck->deleteCapture($actorUid, (int)$capture->getPcTimeEntryId());
				if (!$result['ok'] && ($result['code'] ?? '') !== 'missing') {
					$this->markSyncFailure($capture, (string)($result['code'] ?? 'unavailable'));
					throw new ValidationException(['projectCheck' => $this->wireCode((string)($result['code'] ?? 'projectcheck_unavailable'))], $this->wireCode((string)($result['code'] ?? 'projectcheck_unavailable')));
				}
			}
			return $this->stateTransitionLocked($captureId, $actorUid, $expectedUpdatedAt, TcTimeCaptures::STATE_BOOKED, TcTimeCaptures::STATE_CANCELLED, function (TcTimeCaptures $capture, \DateTimeImmutable $now): void {
				$capture->setState(TcTimeCaptures::STATE_CANCELLED);
				$capture->setStoppedAt($now->format('Y-m-d H:i:s'));
				$capture->setPcTimeEntryId(null);
				$capture->setSyncState(TcTimeCaptures::SYNC_NONE);
				$capture->setSyncError(null);
				$capture->setSyncNextAt(null);
			}, false);
		});
	}


	public function retrySync(int $captureId, string $actorUid): TcTimeCaptures
	{
		return $this->withUserLock($actorUid, function () use ($captureId, $actorUid): TcTimeCaptures {
			$capture = $this->captureMapper->findById($captureId);
			if ($capture === null || !hash_equals($capture->getUserId(), $actorUid)) {
				throw new CaptureNotFoundException();
			}
			if ($capture->getState() !== TcTimeCaptures::STATE_BOOKED || !in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_PENDING, TcTimeCaptures::SYNC_FAILED], true)) {
				throw new ValidationException(['syncState' => 'invalid_capture_state'], 'invalid_capture_state');
			}
			$this->withCaptureLock($captureId, function () use ($capture): void {
				$this->syncBookedCapture($capture);
			});
			return $this->captureMapper->findById($captureId) ?? $capture;
		});
	}

	/** Attempt one outbox-style ProjectCheck write; local capture state remains authoritative evidence. */
	public function syncBookedCapture(TcTimeCaptures $capture): void
	{
		if ($capture->getPcProjectId() === null || $capture->getDurationMinutes() === null || $capture->getWorkDate() === null) {
			return;
		}
		$description = trim((string)$capture->getDescription());
		if ($description === '') {
			$description = 'Ticket ' . $capture->getTicketNumber();
		}
		$result = $this->projectCheck->upsertCapture(
			$capture->getUserId(),
			$capture->getPcTimeEntryId(),
			(int)$capture->getPcProjectId(),
			(string)$capture->getWorkDate(),
			(int)$capture->getDurationMinutes(),
			$description,
			$capture->getUuid()
		);
		$fresh = $this->captureMapper->findById((int)$capture->getId());
		if ($fresh === null) {
			return;
		}
		if ($result['ok']) {
			$expectedUpdatedAt = $fresh->getUpdatedAt();
			$pcId = (int)(($result['data']['pcTimeEntryId'] ?? 0));
			$this->captureMapper->updateSyncFieldsGuarded((int)$fresh->getId(), $expectedUpdatedAt, [
				'pc_time_entry_id' => $pcId > 0 ? $pcId : $fresh->getPcTimeEntryId(),
				'sync_state' => TcTimeCaptures::SYNC_SYNCED,
				'sync_error' => null,
				'sync_attempts' => 0,
				'sync_next_at' => null,
				'updated_at' => TcTimeCaptures::nextUpdatedAt($expectedUpdatedAt, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
			]);
			return;
		}
		$this->markSyncFailure($fresh, (string)($result['code'] ?? 'unavailable'));
	}

	private function markSyncFailure(TcTimeCaptures $capture, string $code): void
	{
		$blocked = in_array($code, ['billing_locked', 'modified_externally', 'missing'], true);
		$transient = in_array($code, ['unavailable', 'conflict'], true);
		$attempts = $capture->getSyncAttempts() + 1;
		$state = $blocked ? TcTimeCaptures::SYNC_BLOCKED : ($transient && $attempts < 8 ? TcTimeCaptures::SYNC_PENDING : TcTimeCaptures::SYNC_FAILED);
		$backoffMinutes = [5, 15, 60, 240][min($attempts - 1, 3)] ?? 60;
		if ($attempts > 4) {
			$backoffMinutes = 60;
		}
		$next = $state === TcTimeCaptures::SYNC_PENDING
			? (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+' . $backoffMinutes . ' minutes')->format('Y-m-d H:i:s')
			: null;
		$this->captureMapper->updateSyncFieldsGuarded((int)$capture->getId(), $capture->getUpdatedAt(), [
			'sync_state' => $state,
			'sync_error' => $this->wireCode($code),
			'sync_attempts' => $attempts,
			'sync_next_at' => $next,
			'updated_at' => TcTimeCaptures::nextUpdatedAt($capture->getUpdatedAt(), new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
		]);
	}

	/** Caller must already hold the per-user capture lock. */
	private function stateTransitionLocked(int $captureId, string $actorUid, string $expectedUpdatedAt, string $expectedState, string $targetState, callable $mutate, bool $closeOpenSegments = true): TcTimeCaptures
	{
		$capture = $this->loadOwnedCapture($captureId, $actorUid);
		if ($capture->getState() === $targetState && $targetState !== TcTimeCaptures::STATE_BOOKED) {
			return $capture;
		}
		if ($capture->getState() !== $expectedState) {
			throw new ValidationException(['state' => 'invalid_capture_state'], 'invalid_capture_state');
		}
		return $this->transitionLocked($capture, $expectedUpdatedAt, $expectedState, $mutate, $closeOpenSegments, $capture->getState() === TcTimeCaptures::STATE_PAUSED && $targetState === TcTimeCaptures::STATE_RUNNING);
	}

	private function transitionLocked(TcTimeCaptures $capture, string $expectedUpdatedAt, string $expectedState, callable $mutate, bool $closeOpenSegments, bool $openSegment = false): TcTimeCaptures
	{
		if ($expectedUpdatedAt !== '') {
			$this->assertExpectedToken($capture, $expectedUpdatedAt);
		}
		$originalState = $capture->getState();
		$originalUpdatedAt = $capture->getUpdatedAt();
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$mutate($capture, $now);
		$capture->setUpdatedAt(TcTimeCaptures::nextUpdatedAt($originalUpdatedAt, $now));

		$this->db->beginTransaction();
		try {
			$nowText = $now->format('Y-m-d H:i:s');
			if ($closeOpenSegments) {
				$this->segmentMapper->closeOpenSegments((int)$capture->getId(), $nowText);
			}
			if ($openSegment) {
				$segment = new TcTimeCaptureSegments();
				$segment->setCaptureId((int)$capture->getId());
				$segment->setStartedAt($nowText);
				$this->segmentMapper->insert($segment);
			}
			$affected = $this->captureMapper->updateGuarded($capture, $originalState, $originalUpdatedAt);
			if ($affected !== 1) {
				throw new CaptureVersionConflictException();
			}
			$this->db->commit();
			return $capture;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function closeOpenSegmentEvidence(TcTimeCaptures $capture, \DateTimeImmutable $now): void
	{
		$open = $this->segmentMapper->findOpenByCaptureId((int)$capture->getId());
		if ($open !== null) {
			$capture->setAccumulatedSeconds($capture->getAccumulatedSeconds() + $this->openSegmentElapsedSeconds($open, $now->getTimestamp()));
		}
	}

	private function pauseCaptureInTransaction(TcTimeCaptures $capture, \DateTimeImmutable $now): void
	{
		$this->closeOpenSegmentEvidence($capture, $now);
		$this->segmentMapper->closeOpenSegments((int)$capture->getId(), $now->format('Y-m-d H:i:s'));
		$originalUpdatedAt = $capture->getUpdatedAt();
		$capture->setState(TcTimeCaptures::STATE_PAUSED);
		$capture->setUpdatedAt(TcTimeCaptures::nextUpdatedAt($originalUpdatedAt, $now));
		$affected = $this->captureMapper->updateGuarded($capture, TcTimeCaptures::STATE_RUNNING, $originalUpdatedAt);
		if ($affected !== 1) {
			throw new CaptureTransitionBusyException('capture_transition_busy');
		}
	}

	private function enforceCap(TcTimeCaptures $capture): void
	{
		$open = $this->segmentMapper->findOpenByCaptureId((int)$capture->getId());
		if ($open === null) {
			return;
		}
		$baseSeconds = (int)$capture->getAccumulatedSeconds();
		if ($baseSeconds > self::MAX_SECONDS) {
			// A legitimate running timer crosses the cap through its open segment.
			// Closed-segment evidence already beyond the cap is corruption and must
			// not be silently truncated into a bookable 24h row.
			$this->logger?->warning('TicketCheck: capture closed-segment evidence exceeds duration cap', [
				'captureId' => (int)$capture->getId(),
				'accumulatedSeconds' => $baseSeconds,
			]);
			return;
		}
		$elapsed = $this->rawEvidenceSeconds($capture);
		if ($elapsed < self::MAX_SECONDS) {
			return;
		}
		$capOpenSeconds = self::MAX_SECONDS - $baseSeconds;
		$startTs = strtotime((string)$open->getStartedAt() . ' UTC');
		if ($startTs === false) {
			$this->logger?->warning('TicketCheck: capture segment has unparseable start time', ['captureId' => (int)$capture->getId()]);
			return;
		}
		$capAt = $startTs + $capOpenSeconds;
		$capText = gmdate('Y-m-d H:i:s', $capAt);
		$expectedState = TcTimeCaptures::STATE_RUNNING;
		$expectedUpdatedAt = $capture->getUpdatedAt();

		// Do not mutate the caller-visible entity until the guarded write wins.
		// Cap evaluation can happen on a read path concurrently with a transition;
		// the CAS row predicate is the anti-corruption boundary for that race.
		$capped = clone $capture;
		$capped->setAccumulatedSeconds(self::MAX_SECONDS);
		$capped->setState(TcTimeCaptures::STATE_STOPPED);
		$capped->setStoppedAt($capText);
		$capped->setUpdatedAt(TcTimeCaptures::nextUpdatedAt($expectedUpdatedAt, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
		$this->db->beginTransaction();
		try {
			$this->segmentMapper->closeOpenSegments((int)$capture->getId(), $capText);
			$affected = $this->captureMapper->updateGuarded($capped, $expectedState, $expectedUpdatedAt);
			if ($affected !== 1) {
				throw new CaptureVersionConflictException();
			}
			$this->db->commit();
			$capture->setAccumulatedSeconds(self::MAX_SECONDS);
			$capture->setState(TcTimeCaptures::STATE_STOPPED);
			$capture->setStoppedAt($capText);
			$capture->setUpdatedAt($capped->getUpdatedAt());
		} catch (\Throwable $e) {
			$this->db->rollBack();
			$this->logger?->info('TicketCheck: capture duration cap race lost or write failed', ['captureId' => (int)$capture->getId(), 'error' => $e::class]);
		}
	}

	/**
	 * @param TcTimeCaptures[] $rows
	 * @return array<int,array<string,mixed>> inspected ProjectCheck rows keyed by pcTimeEntryId
	 */
	private function reconcileVisibleLinks(string $actorUid, array $rows): array
	{
		$ids = [];
		foreach ($rows as $capture) {
			if ($capture->getPcTimeEntryId() !== null && hash_equals($capture->getUserId(), $actorUid) && in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_SYNCED, TcTimeCaptures::SYNC_BLOCKED], true)) {
				$ids[] = (int)$capture->getPcTimeEntryId();
			}
		}
		if ($ids === []) {
			return [];
		}
		$links = $this->projectCheck->inspectCaptureLinks($actorUid, array_slice($ids, 0, 50));
		foreach ($rows as $capture) {
			$id = (int)($capture->getPcTimeEntryId() ?? 0);
			$state = $id > 0 ? (string)($links[$id]['state'] ?? '') : '';
			if ($state === 'modified_externally') {
				$this->setBlockedLinkState($capture, 'projectcheck_link_broken');
			} elseif ($state === 'missing') {
				$this->setBlockedLinkState($capture, 'projectcheck_entry_missing');
			}
		}
		return $links;
	}

	/** @param array<int,array<string,mixed>> $links */
	private function visibleLinkForCapture(TcTimeCaptures $capture, array $links): ?array
	{
		$id = (int)($capture->getPcTimeEntryId() ?? 0);
		$row = $id > 0 ? ($links[$id] ?? null) : null;
		return is_array($row) ? $row : null;
	}

	private function guardProjectCheckLink(TcTimeCaptures $capture): void
	{
		if ($capture->getPcTimeEntryId() === null) {
			return;
		}
		$links = $this->projectCheck->inspectCaptureLinks($capture->getUserId(), [(int)$capture->getPcTimeEntryId()]);
		$state = (string)($links[(int)$capture->getPcTimeEntryId()]['state'] ?? '');
		if ($state === 'modified_externally') {
			$this->setBlockedLinkState($capture, 'projectcheck_link_broken');
			throw new ValidationException(['projectCheck' => 'projectcheck_link_broken'], 'projectcheck_link_broken');
		}
		if ($state === 'missing') {
			$this->setBlockedLinkState($capture, 'projectcheck_entry_missing');
			throw new ValidationException(['projectCheck' => 'projectcheck_entry_missing'], 'projectcheck_entry_missing');
		}
	}

	private function setBlockedLinkState(TcTimeCaptures $capture, string $code): void
	{
		if ($capture->getSyncState() === TcTimeCaptures::SYNC_BLOCKED && $capture->getSyncError() === $code) {
			return;
		}
		$this->captureMapper->updateSyncFieldsGuarded((int)$capture->getId(), $capture->getUpdatedAt(), [
			'sync_state' => TcTimeCaptures::SYNC_BLOCKED,
			'sync_error' => $code,
			'sync_next_at' => null,
			'updated_at' => TcTimeCaptures::nextUpdatedAt($capture->getUpdatedAt(), new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
		]);
		$capture->setSyncState(TcTimeCaptures::SYNC_BLOCKED);
		$capture->setSyncError($code);
	}

	/** Reconcile one owner-visible ProjectCheck link through the read facade; direct delete/edit stays authoritative. */
	public function reconcileCaptureLink(TcTimeCaptures $capture): void
	{
		if ($capture->getPcTimeEntryId() === null || !in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_SYNCED, TcTimeCaptures::SYNC_BLOCKED], true)) {
			return;
		}
		$links = $this->projectCheck->inspectCaptureLinks($capture->getUserId(), [(int)$capture->getPcTimeEntryId()]);
		$state = (string)($links[(int)$capture->getPcTimeEntryId()]['state'] ?? '');
		if ($state === 'modified_externally') {
			$this->setBlockedLinkState($capture, 'projectcheck_link_broken');
		} elseif ($state === 'missing') {
			$this->setBlockedLinkState($capture, 'projectcheck_entry_missing');
		}
	}

	public function serializeCapture(TcTimeCaptures $capture, string $actorUid, ?array $linkInfo = null, ?array $projectInfo = null): array
	{
		$segments = array_map(static fn(TcTimeCaptureSegments $segment): array => $segment->toApiArray(), $this->segmentMapper->findByCaptureId((int)$capture->getId()));
		$elapsed = $segments === [] ? null : $this->evidenceSeconds($capture);
		$isOwner = hash_equals($capture->getUserId(), $actorUid);
		$state = $capture->getState();
		$retryable = in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_PENDING, TcTimeCaptures::SYNC_FAILED], true);
		$link = $this->captureLinkInfo($capture, $actorUid, $linkInfo);
		$billingStatus = $this->captureBillingStatus($link);
		$conflictReason = $this->captureConflictReason($capture, $link);
		$syncError = $capture->getSyncError();
		if ($isOwner && $capture->getPcProjectId() !== null && $projectInfo === null) {
			$projectInfo = $this->projectCheck->describeProjects($actorUid, [(int)$capture->getPcProjectId()])[(int)$capture->getPcProjectId()] ?? null;
		}
		$projectIdentity = $capture->getPcProjectId() === null ? null : $this->projectIdentityWire((int)$capture->getPcProjectId(), $isOwner ? $projectInfo : null);
		return [
			'timeCaptureWireVersion' => 1,
			'id' => (int)$capture->getId(),
			'uuid' => $capture->getUuid(),
			'ticketId' => (int)$capture->getTicketId(),
			'ticketNumber' => $capture->getTicketNumber(),
			'userId' => $capture->getUserId(),
			'state' => $state,
			'startedAt' => $this->rfc3339((string)$capture->getStartedAt()),
			'elapsedSeconds' => $elapsed,
			'isRunning' => $state === TcTimeCaptures::STATE_RUNNING,
			'canPause' => $isOwner && $state === TcTimeCaptures::STATE_RUNNING,
			'canResume' => $isOwner && $state === TcTimeCaptures::STATE_PAUSED,
			'canStop' => $isOwner && in_array($state, [TcTimeCaptures::STATE_RUNNING, TcTimeCaptures::STATE_PAUSED], true),
			'canBook' => $isOwner && $state === TcTimeCaptures::STATE_STOPPED,
			'canCorrect' => $isOwner && $state === TcTimeCaptures::STATE_BOOKED,
			'canCancel' => $isOwner && in_array($state, [TcTimeCaptures::STATE_RUNNING, TcTimeCaptures::STATE_PAUSED, TcTimeCaptures::STATE_STOPPED], true),
			'canVoid' => $isOwner && $state === TcTimeCaptures::STATE_BOOKED,
			'canRetrySync' => $isOwner && $state === TcTimeCaptures::STATE_BOOKED && $retryable,
			'workDate' => $capture->getWorkDate(),
			'durationMinutes' => $capture->getDurationMinutes(),
			'description' => $capture->getDescription(),
			'pcProjectId' => $capture->getPcProjectId() === null ? null : (int)$capture->getPcProjectId(),
			'pcTimeEntryId' => $capture->getPcTimeEntryId() === null ? null : (int)$capture->getPcTimeEntryId(),
			'billingStatus' => $billingStatus,
			'conflictReason' => $conflictReason,
			'syncState' => $capture->getSyncState(),
			'syncErrorCode' => $syncError,
			'segments' => $segments,
			'project' => $capture->getPcProjectId() === null ? null : [
				'projectId' => (int)$capture->getPcProjectId(),
				'pcTimeEntryId' => $capture->getPcTimeEntryId() === null ? null : (int)$capture->getPcTimeEntryId(),
				'billingStatus' => $billingStatus,
				'conflictReason' => $conflictReason,
				'name' => $projectIdentity['name'],
				'customerId' => $projectIdentity['customerId'],
				'customerName' => $projectIdentity['customerName'],
				'bookable' => $projectIdentity['bookable'],
				'identityState' => $projectIdentity['identityState'],
			],
			'sync' => [
				'state' => $capture->getSyncState(),
				'error' => $syncError,
				'attempts' => (int)$capture->getSyncAttempts(),
				'nextRetryAt' => $capture->getSyncNextAt() === null ? null : $this->rfc3339((string)$capture->getSyncNextAt()),
			],
			'updatedAt' => $this->rfc3339((string)$capture->getUpdatedAt()),
		];
	}

	/** @param array<int,array<string,mixed>> $projectIdentities */
	private function projectIdentityForCapture(TcTimeCaptures $capture, string $actorUid, array $projectIdentities): ?array
	{
		if ($capture->getPcProjectId() === null || !hash_equals($capture->getUserId(), $actorUid)) {
			return null;
		}
		$projectId = (int)$capture->getPcProjectId();
		return $projectIdentities[$projectId] ?? [
			'projectId' => $projectId,
			'state' => 'unavailable',
			'bookable' => false,
			'name' => null,
			'customerId' => null,
			'customerName' => null,
		];
	}

	/**
	 * Normalize ProjectCheck facade identity data for wire consumers. Labels are
	 * data strings only; web uses textContent and the companion React text renderer,
	 * never HTML injection.
	 *
	 * @param array<string,mixed>|null $info
	 * @return array{projectId:int,name:?string,customerId:?int,customerName:?string,bookable:bool,identityState:string}
	 */
	private function projectIdentityWire(int $projectId, ?array $info): array
	{
		$name = trim((string)($info['name'] ?? ''));
		$customerName = trim((string)($info['customerName'] ?? ''));
		$bookable = (bool)($info['bookable'] ?? false) && (string)($info['state'] ?? '') === 'available';
		$customerId = $info['customerId'] ?? null;
		return [
			'projectId' => $projectId,
			'name' => $name === '' ? null : $name,
			'customerId' => is_numeric($customerId) && (int)$customerId > 0 ? (int)$customerId : null,
			'customerName' => $customerName === '' ? null : $customerName,
			'bookable' => $bookable,
			'identityState' => $bookable ? 'available' : 'unavailable',
		];
	}

	/** @param array<string,mixed>|null $linkInfo Batch-inspected facade row supplied by listCaptures. */
	private function captureLinkInfo(TcTimeCaptures $capture, string $actorUid, ?array $linkInfo): ?array
	{
		if (!hash_equals($capture->getUserId(), $actorUid)) {
			return null;
		}
		if ($linkInfo !== null) {
			return $linkInfo;
		}
		$pcTimeEntryId = $capture->getPcTimeEntryId();
		if ($pcTimeEntryId === null || !in_array($capture->getSyncState(), [TcTimeCaptures::SYNC_SYNCED, TcTimeCaptures::SYNC_BLOCKED], true)) {
			return null;
		}
		$links = $this->projectCheck->inspectCaptureLinks($capture->getUserId(), [(int)$pcTimeEntryId]);
		$row = $links[(int)$pcTimeEntryId] ?? null;
		return is_array($row) ? $row : null;
	}

	private function captureBillingStatus(?array $linkInfo): ?string
	{
		$status = strtolower(trim((string)($linkInfo['billingStatus'] ?? '')));
		return in_array($status, ['open', 'invoiced', 'paid', 'excluded'], true) ? $status : null;
	}

	private function captureConflictReason(TcTimeCaptures $capture, ?array $linkInfo): ?string
	{
		$state = (string)($linkInfo['state'] ?? '');
		if ($state === 'modified_externally') {
			return 'modified_externally';
		}
		if ($state === 'missing') {
			return 'missing_in_projectcheck';
		}
		return match ((string)$capture->getSyncError()) {
			'projectcheck_link_broken' => 'modified_externally',
			'projectcheck_entry_missing' => 'missing_in_projectcheck',
			default => null,
		};
	}

	public function mutationPayloadHash(string $action, int $captureId, array $payload): string
	{
		ksort($payload);
		return hash('sha256', json_encode(['v1', $action, $captureId, $payload], JSON_THROW_ON_ERROR));
	}

	private function evidenceSeconds(TcTimeCaptures $capture): int
	{
		return min($this->rawEvidenceSeconds($capture), self::MAX_SECONDS);
	}

	private function rawEvidenceSeconds(TcTimeCaptures $capture): int
	{
		$seconds = (int)$capture->getAccumulatedSeconds();
		foreach ($this->segmentMapper->findByCaptureId((int)$capture->getId()) as $segment) {
			if ($segment->getEndedAt() === null) {
				$seconds += $this->openSegmentElapsedSeconds($segment);
			}
		}
		return $seconds;
	}

	private function openSegmentElapsedSeconds(TcTimeCaptureSegments $segment, ?int $nowTs = null): int
	{
		$startTs = strtotime((string)$segment->getStartedAt() . ' UTC');
		if ($startTs === false) {
			$this->logger?->warning('TicketCheck: capture segment has unparseable start time', ['captureId' => (int)$segment->getCaptureId()]);
			return 0;
		}
		$elapsed = ($nowTs ?? time()) - $startTs;
		if ($elapsed < 0) {
			$this->logger?->warning('TicketCheck: server clock moved backwards; clamping open capture segment elapsed at zero', [
				'captureId' => (int)$segment->getCaptureId(),
				'negativeElapsedSeconds' => $elapsed,
			]);
			return 0;
		}
		return $elapsed;
	}

	/** @return array{string,int,string,?int} */
	private function validatedBookingInput(string $workDate, int $durationMinutes, string $description, ?int $pcProjectId, string $workDateTimezone = 'UTC'): array
	{
		$zone = $this->workDateZone($workDateTimezone);
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $workDate, new \DateTimeZone('UTC'));
		if (!$date || $date->format('Y-m-d') !== $workDate || self::workDateIsFutureInZone($workDate, $zone, new \DateTimeImmutable('now', new \DateTimeZone('UTC')))) {
			throw new ValidationException(['workDate' => 'invalid_work_date'], 'invalid_work_date');
		}
		if ($durationMinutes < 1 || $durationMinutes > 1440) {
			throw new ValidationException(['durationMinutes' => 'invalid_duration_minutes'], 'invalid_duration_minutes');
		}
		$description = trim($description);
		if (strlen($description) > 1000) {
			throw new ValidationException(['description' => 'invalid_description'], 'invalid_description');
		}
		if ($pcProjectId !== null && $pcProjectId <= 0) {
			throw new ValidationException(['pcProjectId' => 'invalid_project'], 'invalid_project');
		}
		if ($pcProjectId === null && $this->projectCheck->isProjectRequired()) {
			throw new ValidationException(['pcProjectId' => 'invalid_project'], 'invalid_project');
		}
		return [$workDate, $durationMinutes, $description, $pcProjectId];
	}

	/** Calendar-day future predicate exposed for the server/client wire-contract tests. */
	public static function workDateIsFutureInZone(string $workDate, \DateTimeZone $zone, \DateTimeImmutable $now): bool
	{
		$actorToday = $now->setTimezone($zone)->format('Y-m-d');
		return strcmp($workDate, $actorToday) > 0;
	}

	/**
	 * workDate is a zoneless calendar day in the actor's declared timezone.
	 * Clients send the IANA zone that produced their date input; absent legacy
	 * clients keep the historical UTC authority. The server never guesses from
	 * a maximum worldwide offset, so a future actor-local date stays invalid.
	 */
	private function workDateZone(string $timezone): \DateTimeZone
	{
		$timezone = trim($timezone) === '' ? 'UTC' : trim($timezone);
		try {
			return new \DateTimeZone($timezone);
		} catch (\Throwable) {
			throw new ValidationException(['workDateTimezone' => 'invalid_work_date_timezone'], 'invalid_work_date_timezone');
		}
	}

	private function loadTicket(int $ticketId): \OCA\Ticketcheck\Db\Ticket
	{
		try {
			return $this->ticketMapper->find($ticketId);
		} catch (DoesNotExistException|\OCP\AppFramework\Db\MultipleObjectsReturnedException) {
			throw new CaptureNotFoundException();
		}
	}

	private function loadOwnedCapture(int $captureId, string $actorUid): TcTimeCaptures
	{
		$capture = $this->captureMapper->findById($captureId);
		if ($capture === null || !hash_equals($capture->getUserId(), $actorUid)) {
			throw new CaptureNotFoundException();
		}
		if ($capture->getState() === TcTimeCaptures::STATE_RUNNING) {
			$this->enforceCap($capture);
			$capture = $this->captureMapper->findById($captureId) ?? $capture;
		}
		$this->assertSegmentInvariant($capture);
		return $capture;
	}

	private function assertSegmentInvariant(TcTimeCaptures $capture): void
	{
		$openCount = $this->segmentMapper->countOpenByCaptureId((int)$capture->getId());
		$expected = $capture->getState() === TcTimeCaptures::STATE_RUNNING ? 1 : 0;
		if ($openCount !== $expected) {
			$this->logger?->warning('TicketCheck: inconsistent capture segment state', [
				'captureId' => (int)$capture->getId(),
				'state' => $capture->getState(),
				'openSegments' => $openCount,
				'expectedOpenSegments' => $expected,
			]);
			throw new ValidationException(['state' => 'capture_inconsistent'], 'capture_inconsistent');
		}
	}

	private function assertExpectedToken(TcTimeCaptures $capture, string $expectedUpdatedAt): void
	{
		if ($expectedUpdatedAt === '' || !hash_equals($this->rfc3339((string)$capture->getUpdatedAt()), $expectedUpdatedAt) && !hash_equals((string)$capture->getUpdatedAt(), $expectedUpdatedAt)) {
			throw new CaptureVersionConflictException();
		}
	}

	private function assertUuid(string $uuid, string $field): void
	{
		if ($uuid === '') {
			throw new ValidationException([$field => 'missing_capture_uuid'], 'missing_capture_uuid');
		}
		if (!preg_match(self::UUID_PATTERN, $uuid)) {
			throw new ValidationException([$field => 'invalid_capture_uuid'], 'invalid_capture_uuid');
		}
	}

	private function creationHash(string $kind, int $ticketId, string $actorUid, string $workDate, int $minutes, ?int $pcProjectId, string $description = ''): string
	{
		return hash('sha256', implode("\n", ['v1', $kind, (string)$ticketId, $actorUid, $workDate, (string)$minutes, (string)($pcProjectId ?? ''), trim($description)]));
	}

	private function assertCreateReplay(TcTimeCaptures $capture, string $actorUid, string $payloadHash): void
	{
		if (!hash_equals($capture->getUserId(), $actorUid) || !hash_equals((string)$capture->getCreatePayloadHash(), $payloadHash)) {
			throw new CaptureIdempotencyMismatchException();
		}
	}

	private function wireCode(string $facadeCode): string
	{
		return match ($facadeCode) {
			'permission_denied' => 'projectcheck_permission_denied',
			'validation_failed' => 'projectcheck_validation_failed',
			'billing_locked' => 'projectcheck_entry_locked',
			'missing' => 'projectcheck_entry_missing',
			'modified_externally' => 'projectcheck_link_broken',
			default => 'projectcheck_unavailable',
		};
	}

	private function assertFeatureEnabled(): void
	{
		if (!$this->projectCheck->isTimeCaptureEnabled()) {
			throw new ValidationException(['timeCapture' => 'capture_not_editable'], 'capture_not_editable');
		}
	}

	private function now(): string
	{
		return gmdate('Y-m-d H:i:s');
	}

	private function rfc3339(string $mysql): string
	{
		$ts = strtotime($mysql . ' UTC');
		return $ts === false ? $mysql : gmdate('c', $ts);
	}

	/** @template T @param callable():T $callback @return T */
	private function withCaptureLock(int $captureId, callable $callback): mixed
	{
		$key = 'tc/timecap-capture/' . $captureId;
		try {
			$this->locking->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE, 'TicketCheck time capture sync');
		} catch (LockedException $e) {
			throw new CaptureTransitionBusyException('capture_transition_busy', 0, $e);
		}
		try {
			return $callback();
		} finally {
			try {
				$this->locking->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			} catch (\Throwable) {
				// Lock release failures must not mask the domain result.
			}
		}
	}

	/** @template T @param callable():T $callback @return T */
	private function withUserLock(string $actorUid, callable $callback): mixed
	{
		$key = 'tc/timecap/' . substr(hash('sha256', $actorUid), 0, 32);
		try {
			$this->locking->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE, 'TicketCheck time capture');
		} catch (LockedException $e) {
			throw new CaptureTransitionBusyException('capture_transition_busy', 0, $e);
		}
		try {
			return $callback();
		} finally {
			try {
				$this->locking->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			} catch (\Throwable) {
				// Lock release failures must not mask the domain result.
			}
		}
	}
}
