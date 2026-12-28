<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\MailOutboxMapper;
use Psr\Log\LoggerInterface;

/**
 * Durable outbound-mail abuse boundary.
 *
 * The farm schema is frozen in this lane, so the guard uses the existing
 * helpdesk_mail_outbox ledger honestly instead of adding tables:
 *
 *  - `ombe:` rows are exact recipient-visible edge reservations. Their
 *    deterministic idempotency keys make the existing unique index the
 *    dedupe fence before any SMTP byte leaves the process; `sent_at` is the
 *    atomic one-time pre-dispatch consumption marker, not a delivery claim.
 *  - `ombg:` rows are window counters. `attempts` is the counter value and
 *    is incremented only by a conditional UPDATE ... WHERE attempts < limit,
 *    so two workers racing for the final slot cannot both consume it.
 *
 * Both row shapes carry status `sent` purely so the existing 30-day completed
 * ledger retention reaps them; they are never eligible for the pending-mail
 * worker because that worker selects status/template, not merely the table.
 * Recipient and actor identity in payloads is hashed. Suppression is local to
 * the mail leg and must never fail the ticket workflow that triggered it.
 */
class OutboundMailBudgetService
{
	public const MAX_PER_ACTOR_RECIPIENT_HOUR = 3;
	public const MAX_PER_RECIPIENT_HOUR = 10;
	public const MAX_PER_ACTOR_HOUR = 100;
	public const MAX_PER_ACTOR_DAY = 250;
	public const MAX_PER_ENTITY_DAY = 250;

	/**
	 * Account-less external customer mail has its own documented cap layers:
	 * five sends per (ticket,address)/hour, an address-level cross-ticket cap,
	 * opt-out suppression, and a digest boundary. Applying the generic
	 * actor+recipient pair cap on top silently tightened that contract to
	 * three sends/hour. These kinds therefore keep exact-edge dedupe and the
	 * recipient/actor/entity outer budgets, but do not consume pair_hour.
	 */
	public const KIND_EXTERNAL_CUSTOMER_LEG = 'external_customer_leg';
	public const KIND_EXTERNAL_CUSTOMER_DIGEST = 'external_customer_digest';
	private const DOMAIN_CAPPED_EXTERNAL_KINDS = [
		self::KIND_EXTERNAL_CUSTOMER_LEG,
		self::KIND_EXTERNAL_CUSTOMER_DIGEST,
	];

	public const EVENT_KEY_PREFIX = 'ombe:';
	public const BUDGET_KEY_PREFIX = 'ombg:';
	public const EVENT_TEMPLATE = 'outbound_mail_event';
	public const BUDGET_TEMPLATE = 'outbound_mail_budget';

	private const AGGREGATE_ACTOR = '-';
	private const AGGREGATE_RECIPIENT = '-';
	private const KEY_HASH_CHARS = 56;

	public function __construct(
		private readonly MailOutboxMapper $outbox,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	/** Stable exact-edge hash for queue keys and reservation rows. */
	public static function eventHash(
		string $kind,
		string $actorKey,
		string $recipientKey,
		string $dedupeKey,
		string $entityType = '',
		?int $entityId = null,
	): string {
		$recipientHash = hash('sha256', strtolower(trim($recipientKey)));
		return hash('sha256', implode("\x1f", [
			trim($kind),
			trim($actorKey),
			$recipientHash,
			trim($dedupeKey),
			trim($entityType),
			(string)($entityId ?? 0),
		]));
	}

	public static function eventKeyForHash(string $eventHash): string
	{
		return self::EVENT_KEY_PREFIX . substr($eventHash, 0, self::KEY_HASH_CHARS);
	}

	/**
	 * Reserve permission to send one email. Returns the release token (the
	 * exact-edge row key), or null when the edge is a duplicate, over budget,
	 * or the durable guard is unavailable. The caller must release the token
	 * after a definite SMTP failure; successful or deliberately suppressed
	 * mail never fails the surrounding workflow.
	 */
	public function reserve(
		string $kind,
		string $actorKey,
		string $recipientKey,
		string $dedupeKey,
		string $entityType = '',
		?int $entityId = null,
	): ?string {
		$kind = trim($kind);
		$actorKey = trim($actorKey);
		$recipientKey = strtolower(trim($recipientKey));
		$dedupeKey = trim($dedupeKey);
		$entityType = trim($entityType);
		if ($entityId !== null && $entityId <= 0) {
			$entityId = null;
		}
		if ($kind === '' || $actorKey === '' || $recipientKey === '' || $dedupeKey === '') {
			return null;
		}

		$recipientHash = hash('sha256', $recipientKey);
		$eventHash = self::eventHash($kind, $actorKey, $recipientKey, $dedupeKey, $entityType, $entityId);
		$eventKey = self::eventKeyForHash($eventHash);
		$now = gmdate('Y-m-d H:i:s');
		$hourKey = gmdate('YmdH');
		$dayKey = gmdate('Ymd');
		$scopes = $this->scopes($kind, $actorKey, $recipientHash, $entityType, $entityId, $hourKey, $dayKey);
		$counterKeys = [];
		foreach ($scopes as $scope) {
			$counterKeys[] = self::budgetKeyForHash($this->scopeHash($scope));
		}

		$eventPayload = json_encode([
			'version' => 1,
			'ledger' => 'event',
			'kind' => $kind,
			'actor_hash' => hash('sha256', $actorKey),
			'recipient_hash' => $recipientHash,
			'dedupe_key' => $dedupeKey,
			'entity_type' => $entityType !== '' ? $entityType : '-',
			'entity_id' => $entityId,
			'counter_keys' => $counterKeys,
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($eventPayload)) {
			return null;
		}

		try {
			if ($this->outbox->inTransaction()) {
				// SMTP is a post-commit side effect. Joining an outer transaction
				// cannot provide a durable pre-dispatch edge because a later outer
				// rollback would erase the reservation after mail already left.
				$this->logger?->warning('ticketcheck: outbound mail guard refused reservation inside an outer transaction', [
					'app' => 'ticketcheck',
					'kind' => $kind,
				]);
				return null;
			}

			$this->outbox->beginTransaction();
			if (!$this->outbox->insertOutboundBudgetEvent($eventKey, $eventPayload, $now)) {
				$this->outbox->rollBack();
				return null;
			}

			$overBudget = null;
			foreach ($scopes as $index => $scope) {
				if (!$this->outbox->incrementOutboundBudgetCounterWithinLimit(
					$counterKeys[$index],
					$this->counterPayload($scope),
					(int)$scope['limit'],
					$now,
				)) {
					$overBudget = (string)$scope['dimension'];
					break;
				}
			}

			if ($overBudget !== null) {
				$this->outbox->rollBack();
				$this->logger?->warning('ticketcheck: outbound mail budget exceeded; suppressing mail', [
					'app' => 'ticketcheck',
					'kind' => $kind,
					'entity_type' => $entityType !== '' ? $entityType : '-',
					'entity_id' => $entityId,
					'over_budget' => $overBudget,
				]);
				return null;
			}

			$this->outbox->commit();
			return $eventKey;
		} catch (\Throwable $e) {
			try {
				if ($this->outbox->inTransaction()) {
					$this->outbox->rollBack();
				}
			} catch (\Throwable) {
				// Preserve the original storage failure; reservation is already fail-closed.
			}
			$this->logger?->warning('ticketcheck: outbound mail guard unavailable; suppressing mail', [
				'app' => 'ticketcheck',
				'exception' => $e,
			]);
			return null;
		}
	}

	/**
	 * Verify and atomically consume a reservation immediately before dispatch.
	 * A serialized envelope may carry a reservation token across process
	 * boundaries, so the worker re-proves durable state instead of trusting the
	 * payload. Consumption is one-time: a retry after uncertain bookkeeping or a
	 * worker crash cannot pass this fence again and duplicate the SMTP side
	 * effect. Only release() after a definite pre-dispatch SMTP failure removes
	 * the edge row and makes one later honest retry possible.
	 */
	public function verifyQueued(string $releaseToken): bool
	{
		if (!$this->isEventKey($releaseToken)) {
			return false;
		}
		try {
			if ($this->outbox->inTransaction()) {
				// The consumption fence is the final pre-dispatch side-effect
				// boundary. Inside an outer transaction a later rollback could
				// reopen an edge after SMTP bytes already left, so fail closed
				// just like reserve() instead of treating rollbackable state as proof.
				$this->logger?->warning('ticketcheck: outbound mail queued reservation refused inside an outer transaction', [
					'app' => 'ticketcheck',
				]);
				return false;
			}
			return $this->outbox->consumeOutboundBudgetEvent($releaseToken);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Release a reservation after a definite SMTP failure. Both the exact-edge
	 * row and the counter slots are returned, so failure consumes no budget and
	 * a later retry remains possible. Release is best-effort by design: mail
	 * delivery failure must never be escalated into a workflow failure.
	 */
	public function release(string $releaseToken): void
	{
		$releaseToken = trim($releaseToken);
		if (!$this->isEventKey($releaseToken)) {
			return;
		}
		try {
			$row = $this->outbox->findByIdempotencyKey($releaseToken);
			if ($row === null || $row->getTemplate() !== self::EVENT_TEMPLATE) {
				return;
			}
			$payload = json_decode((string)$row->getPayload(), true);
			$counterKeys = [];
			if (is_array($payload)) {
				foreach ((array)($payload['counter_keys'] ?? []) as $key) {
					$key = trim((string)$key);
					if ($key !== '') {
						$counterKeys[$key] = true;
					}
				}
			}

			$ownTransaction = false;
			if (!$this->outbox->inTransaction()) {
				$this->outbox->beginTransaction();
				$ownTransaction = true;
			}
			try {
				// The delete is the exactly-once fence. Two concurrent release
				// callers may both have read the payload, but only the racer that
				// removes the exact-edge row may refund its counter slots.
				if (!$this->outbox->deleteOutboundBudgetEvent($releaseToken)) {
					if ($ownTransaction) {
						$this->outbox->commit();
					}
					return;
				}
				foreach (array_keys($counterKeys) as $counterKey) {
					$this->outbox->decrementOutboundBudgetCounter($counterKey);
				}
				if ($ownTransaction) {
					$this->outbox->commit();
				}
			} catch (\Throwable $e) {
				if ($ownTransaction && $this->outbox->inTransaction()) {
					$this->outbox->rollBack();
				}
				throw $e;
			}
		} catch (\Throwable $e) {
			$this->logger?->warning('ticketcheck: outbound mail reservation release failed', [
				'app' => 'ticketcheck',
				'exception' => $e,
			]);
		}
	}


	private function isEventKey(string $releaseToken): bool
	{
		return preg_match('/^' . preg_quote(self::EVENT_KEY_PREFIX, '/') . '[0-9a-f]{' . self::KEY_HASH_CHARS . '}$/', trim($releaseToken)) === 1;
	}
	/**
	 * @return list<array{dimension:string,window_kind:string,window_key:string,actor_key:string,recipient_hash:string,limit:int,entity_type:string,entity_id:?int}>
	 */
	private function scopes(string $kind, string $actorKey, string $recipientHash, string $entityType, ?int $entityId, string $hourKey, string $dayKey): array
	{
		$scopes = [];
		if ($entityType !== '' && $entityId !== null) {
			$scopes[] = [
				'dimension' => 'entity_day',
				'window_kind' => 'entity_day',
				'window_key' => $dayKey,
				'actor_key' => self::AGGREGATE_ACTOR,
				'recipient_hash' => self::AGGREGATE_RECIPIENT,
				'limit' => self::MAX_PER_ENTITY_DAY,
				'entity_type' => $entityType,
				'entity_id' => $entityId,
			];
		}
		if (!in_array($kind, self::DOMAIN_CAPPED_EXTERNAL_KINDS, true)) {
			$scopes[] = [
				'dimension' => 'pair_hour',
				'window_kind' => 'pair_hour',
				'window_key' => $hourKey,
				'actor_key' => $actorKey,
				'recipient_hash' => $recipientHash,
				'limit' => self::MAX_PER_ACTOR_RECIPIENT_HOUR,
				'entity_type' => '-',
				'entity_id' => null,
			];
		}
		$scopes[] = [
			'dimension' => 'recipient_hour',
			'window_kind' => 'recipient_hour',
			'window_key' => $hourKey,
			'actor_key' => self::AGGREGATE_ACTOR,
			'recipient_hash' => $recipientHash,
			'limit' => self::MAX_PER_RECIPIENT_HOUR,
			'entity_type' => '-',
			'entity_id' => null,
		];
		$scopes[] = [
			'dimension' => 'actor_hour',
			'window_kind' => 'actor_hour',
			'window_key' => $hourKey,
			'actor_key' => $actorKey,
			'recipient_hash' => self::AGGREGATE_RECIPIENT,
			'limit' => self::MAX_PER_ACTOR_HOUR,
			'entity_type' => '-',
			'entity_id' => null,
		];
		$scopes[] = [
			'dimension' => 'actor_day',
			'window_kind' => 'actor_day',
			'window_key' => $dayKey,
			'actor_key' => $actorKey,
			'recipient_hash' => self::AGGREGATE_RECIPIENT,
			'limit' => self::MAX_PER_ACTOR_DAY,
			'entity_type' => '-',
			'entity_id' => null,
		];
		return $scopes;
	}

	/** @param array{window_kind:string,window_key:string,actor_key:string,recipient_hash:string,entity_type:string,entity_id:?int} $scope */
	private function scopeHash(array $scope): string
	{
		return hash('sha256', implode("\x1f", [
			$scope['window_kind'],
			$scope['window_key'],
			$scope['actor_key'],
			$scope['recipient_hash'],
			$scope['entity_type'],
			(string)($scope['entity_id'] ?? 0),
		]));
	}

	public static function budgetKeyForHash(string $scopeHash): string
	{
		return self::BUDGET_KEY_PREFIX . substr($scopeHash, 0, self::KEY_HASH_CHARS);
	}

	/** @param array{dimension:string,window_kind:string,window_key:string,actor_key:string,recipient_hash:string,entity_type:string,entity_id:?int} $scope */
	private function counterPayload(array $scope): string
	{
		return json_encode([
			'version' => 1,
			'ledger' => 'budget',
			'dimension' => $scope['dimension'],
			'window_kind' => $scope['window_kind'],
			'window_key' => $scope['window_key'],
			'actor_hash' => $scope['actor_key'] === self::AGGREGATE_ACTOR ? self::AGGREGATE_ACTOR : hash('sha256', $scope['actor_key']),
			'recipient_hash' => $scope['recipient_hash'],
			'entity_type' => $scope['entity_type'],
			'entity_id' => $scope['entity_id'],
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
	}
}
