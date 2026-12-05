<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\TcRateBucketMapper;
use OCA\Ticketcheck\Exception\CompanionRateLimitException;

/**
 * DB-backed fixed-window mutation budget for app-password companion clients.
 * Uses the same 60 mutations/minute budget as scoped agent tokens, but keyed
 * by account because companion app-passwords have no per-token rate row.
 * Bucket keys are hashes; no raw uid or IP is persisted.
 */
class CompanionRateLimitService
{
	public const MUTATION_BUDGET_PER_WINDOW = 60;
	public const RATE_WINDOW_SECONDS = 60;
	private const RETENTION_SECONDS = 3600;

	public function __construct(
		private readonly TcRateBucketMapper $buckets,
	) {
	}

	/** @return int|null retry-after seconds when over budget, null when allowed */
	public function consumeMutationSlot(string $subject, int $now): ?int
	{
		$windowStart = $now - ($now % self::RATE_WINDOW_SECONDS);
		$bucket = hash('sha256', 'companion-mutation:' . $subject);
		$count = $this->buckets->incrementAndGet($bucket, $windowStart);
		$this->buckets->purgeOlderThan($windowStart - self::RETENTION_SECONDS);
		if ($count <= self::MUTATION_BUDGET_PER_WINDOW) {
			return null;
		}
		return max(1, $windowStart + self::RATE_WINDOW_SECONDS - $now);
	}

	public function assertMutationAllowed(string $subject, int $now): void
	{
		$retryAfter = $this->consumeMutationSlot($subject, $now);
		if ($retryAfter !== null) {
			throw new CompanionRateLimitException($retryAfter);
		}
	}
}
