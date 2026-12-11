<?php

declare(strict_types=1);

/**
 * Request DTO for {@see CrmHelpdeskWriteFacade::createTicket()} (SU-FM-03).
 *
 * Server-side only. The caller (CustomerCheck support webhook) has already
 * authenticated via its hook token and resolved the CRM company; this DTO
 * carries the TC customer identity to ensure plus the ticket text. The
 * `sourceRef` is stored verbatim on the ticket (`source_ref` column) so
 * replays can be audited; `idempotencyKey` is the caller's request id —
 * dedupe itself is enforced by the caller (CUC requestId window), the TC
 * side only records provenance.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Public;

/**
 * @psalm-immutable
 */
final class CrmHelpdeskTicketCreateRequest
{
	public function __construct(
		public readonly string $actorUid,
		public readonly string $displayName,
		public readonly int $crmCompanyId,
		public readonly string $crmCompanySlug,
		public readonly string $title,
		public readonly string $description,
		public readonly ?string $email = null,
		public readonly ?string $phone = null,
		public readonly ?int $existingTcCustomerId = null,
		public readonly string $category = 'general',
		public readonly string $priority = 'normal',
		public readonly ?string $sourceRef = null,
		public readonly ?string $idempotencyKey = null,
	) {
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public static function fromArray(array $input): self
	{
		$existing = $input['existingTcCustomerId'] ?? null;
		$existingId = $existing === null || $existing === '' ? null : (int)$existing;

		$email = $input['email'] ?? null;
		$emailTrimmed = $email === null ? null : trim((string)$email);

		return new self(
			actorUid: trim((string)($input['actorUid'] ?? '')),
			displayName: trim((string)($input['displayName'] ?? '')),
			crmCompanyId: (int)($input['crmCompanyId'] ?? 0),
			crmCompanySlug: trim((string)($input['crmCompanySlug'] ?? '')),
			title: trim((string)($input['title'] ?? '')),
			description: trim((string)($input['description'] ?? '')),
			email: ($emailTrimmed === null || $emailTrimmed === '') ? null : $emailTrimmed,
			phone: self::nullableString($input['phone'] ?? null),
			existingTcCustomerId: ($existingId !== null && $existingId > 0) ? $existingId : null,
			category: trim((string)($input['category'] ?? 'general')) ?: 'general',
			priority: trim((string)($input['priority'] ?? 'normal')) ?: 'normal',
			sourceRef: self::nullableString($input['sourceRef'] ?? null),
			idempotencyKey: self::nullableString($input['idempotencyKey'] ?? null),
		);
	}

	private static function nullableString(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}
		$trimmed = trim((string)$value);
		return $trimmed === '' ? null : $trimmed;
	}
}
