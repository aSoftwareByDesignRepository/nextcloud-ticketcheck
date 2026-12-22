<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\InboundMessageMapper;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCP\App\IAppManager;
use OCP\IConfig;

/**
 * Read-only mail diagnostics (W5 / PM-08).
 *
 * Joins what the app already persists - inbound message rows and the mail
 * outbox ledger - into one admin view, plus a redacted diagnostic bundle.
 * Never returns message contents, raw addresses, tokens or attachment names:
 * recipients are hashed, payloads/subjects are not read.
 */
final class MailDiagnosticsService
{
	public const DEFAULT_LIMIT = 50;

	public function __construct(
		private readonly InboundMessageMapper $inbound,
		private readonly MailOutboxMapper $outbox,
		private readonly InboundMailConfigService $mailboxConfig,
		private readonly IConfig $config,
		private readonly IAppManager $appManager,
	) {
	}

	/**
	 * @return array{
	 *   events: list<array{direction: string, event: string, transport: string,
	 *     reason: string, recipient: string, attachments_count: ?int,
	 *     attachments_bytes: ?int, timestamp: string}>,
	 *   review_count: int, outbox_pending: int, outbox_failed: int, limit: int
	 * }
	 */
	public function overview(int $limit = self::DEFAULT_LIMIT): array
	{
		$limit = max(1, min(200, $limit));
		$events = [];
		foreach ($this->inbound->findRecentForDiagnostics($limit) as $row) {
			$events[] = [
				'direction' => 'in',
				'event' => (string)$row->getAction(),
				'transport' => (string)$row->getChannel(),
				'reason' => self::machineCode((string)($row->getError() ?? '')),
				'recipient' => self::hashAddress((string)($row->getFromAddr() ?? '')),
				// Not persisted in the inbound table - null renders as "not recorded".
				'attachments_count' => null,
				'attachments_bytes' => null,
				'timestamp' => $row->getReceivedAt()->format(\DateTimeInterface::ATOM),
			];
		}
		foreach ($this->outbox->findRecentForDiagnostics($limit) as $row) {
			$events[] = [
				'direction' => 'out',
				'event' => (string)$row->getTemplate(),
				'transport' => 'outbox',
				'reason' => self::machineCode((string)($row->getErrorCode() ?? $row->getStatus())),
				'recipient' => self::hashAddress((string)$row->getToEmail()),
				'attachments_count' => null,
				'attachments_bytes' => null,
				'timestamp' => $row->getCreatedAt()->format(\DateTimeInterface::ATOM),
			];
		}
		usort($events, static fn (array $a, array $b): int => strcmp($b['timestamp'], $a['timestamp']));

		return [
			'events' => array_slice($events, 0, $limit),
			'review_count' => $this->mailboxConfig->ignoredReviewCount(),
			'outbox_pending' => $this->outbox->countPending(),
			'outbox_failed' => $this->outbox->countByStatus('failed'),
			'limit' => $limit,
		];
	}

	/**
	 * Redacted support bundle: presence booleans, versions and machine codes.
	 * No address, filename, subject, body, token or secret.
	 *
	 * @return array<string, mixed>
	 */
	public function diagnosticBundle(): array
	{
		$status = $this->mailboxConfig->status();
		$lastErrors = [];
		foreach ($this->inbound->findRecentForDiagnostics(self::DEFAULT_LIMIT) as $row) {
			$error = self::machineCode((string)($row->getError() ?? ''));
			if ($error !== '') {
				$lastErrors[$error] = true;
			}
		}
		foreach ($this->outbox->findRecentForDiagnostics(self::DEFAULT_LIMIT) as $row) {
			$error = self::machineCode((string)($row->getErrorCode() ?? ''));
			if ($error !== '') {
				$lastErrors[$error] = true;
			}
		}
		$lastErrors = array_keys($lastErrors);
		sort($lastErrors);

		return [
			'generated_at' => gmdate('c'),
			'app_version' => $this->appManager->getAppVersion('ticketcheck'),
			'nextcloud_version' => (string)$this->config->getSystemValue('version', ''),
			'php_version' => PHP_VERSION,
			'config_presence' => [
				'inbound_configured' => (bool)($status['configured'] ?? false),
				'inbound_enabled' => (bool)($status['enabled'] ?? false),
				'has_imap_secret' => (bool)($status['has_password'] ?? false),
				'has_oauth_tokens' => (bool)($status['has_oauth_tokens'] ?? false),
				'mailbox_smtp_configured' => (string)($status['smtp']['host'] ?? '') !== '',
				'send_via_smtp' => (bool)($status['send_via_smtp'] ?? false),
				'require_reply_token' => (bool)($status['require_reply_token'] ?? false),
				'static_reply_to' => (bool)($status['static_reply_to'] ?? false),
				'trusted_relays' => count((array)($status['trusted_relays'] ?? [])),
			],
			'outbox' => [
				'pending' => $this->outbox->countPending(),
				'failed' => $this->outbox->countByStatus('failed'),
			],
			'last_error_codes' => $lastErrors,
			// What today's tables do not persist - named so absence is never
			// mistaken for "nothing happened".
			'not_recorded' => [
				'attachment_count_bytes',
				'part_ids (only free-text error codes are persisted)',
				'message_contents',
			],
		];
	}

	/**
	 * Only short machine codes reach the page/bundle: a free-text error that
	 * ever captured a filename or address degrades to `other` (PM-08-AC3).
	 */
	private static function machineCode(string $value): string
	{
		$value = strtolower(trim($value));
		if ($value === '') {
			return '';
		}

		return preg_match('/^[a-z0-9_.:-]{1,64}$/', $value) === 1 ? $value : 'other';
	}

	/** Short, non-reversible recipient key - never the address (NN-06). */
	public static function hashAddress(string $address): string
	{
		$address = strtolower(trim($address));

		return $address === '' ? '' : substr(hash('sha256', $address), 0, 12);
	}
}
