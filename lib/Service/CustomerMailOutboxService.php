<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Support\Mail\InstanceMailerTransport;
use OCA\Ticketcheck\Support\Mail\MailboxSmtpTransport;
use OCA\Ticketcheck\Support\Mail\MailTransport;
use OCA\Ticketcheck\Support\Mail\TicketMail;
use OCP\IConfig;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Durable queue for fully automated customer mail (W4 / PM-07, amended by
 * BQ-W4-1): automated notifications may leave the request asynchronously,
 * while agent-triggered replies stay synchronous so the `mail_attachments`
 * honesty report keeps describing what was actually mailed.
 *
 * Rows live in the existing `helpdesk_mail_outbox` (claim/lease/backoff
 * shared with the guest outbox) under the `custmail:` key prefix and the
 * `customer_mail` template. The payload is the serialized envelope minus
 * attachment bytes; attachments are never part of queued automated mail in
 * this slice.
 */
final class CustomerMailOutboxService
{
	public const TEMPLATE = 'customer_mail';
	public const KEY_PREFIX = MailOutboxMapper::CUSTOMER_MAIL_KEY_PREFIX;
	public const MAX_ATTEMPTS = 5;

	public function __construct(
		private readonly MailOutboxMapper $outbox,
		private readonly IMailer $mailer,
		private readonly ?InboundSmtpSendService $inboundSmtp,
		private readonly LoggerInterface $logger,
		private readonly ?AttachmentMapper $attachments = null,
		private readonly ?AttachmentDeliveryService $delivery = null,
		private readonly ?IConfig $config = null,
		private readonly ?IFactory $l10nFactory = null,
	) {
	}

	/**
	 * Queue one envelope for later delivery. Returns the row id (null only for
	 * an envelope with no single recipient).
	 *
	 * The key is unique per notification, not content-derived: two identical
	 * notifications are two legitimate mails today, and collapsing them would
	 * silently drop the second. The unique index fences racing inserts.
	 */
	/**
	 * @param list<int> $attachmentIds stored by reference - never the bytes
	 */
	public function enqueue(TicketMail $mail, ?int $ticketId, string $event, array $attachmentIds = []): ?int
	{
		if (count($mail->to) !== 1) {
			return null;
		}
		$to = strtolower((string)array_key_first($mail->to));
		$ticketPart = $ticketId !== null && $ticketId > 0 ? (string)$ticketId : '0';
		$key = self::KEY_PREFIX . $ticketPart . ':' . $event . ':' . bin2hex(random_bytes(8));
		$row = new MailOutbox();
		$row->setIdempotencyKey($key);
		$row->setToEmail($to);
		$row->setTemplate(self::TEMPLATE);
		$row->setPayload(self::payloadFor($mail, $attachmentIds));
		$row->setStatus('pending');
		$row->setAttempts(0);
		$row->setCreatedAt(new \DateTime());
		try {
			return (int)$this->outbox->insert($row)->getId();
		} catch (\OCP\DB\Exception $e) {
			if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return null; // raced enqueue — the unique key kept one row
			}
			throw $e;
		}
	}

	/**
	 * Drain due customer-mail rows. Concurrent workers are fenced by
	 * MailOutboxMapper::claim().
	 *
	 * @return array{sent: int, failed: int, deferred: int}
	 */
	public function drainDue(int $limit = 50): array
	{
		$result = ['sent' => 0, 'failed' => 0, 'deferred' => 0];
		$lease = new \DateTime('+15 minutes');
		foreach ($this->outbox->dueBatch($limit, [self::TEMPLATE]) as $row) {
			$id = (int)$row->getId();
			$epoch = (int)$row->getAttempts() + 1;
			if (!$this->outbox->claim($id, $lease)) {
				continue;
			}
			$decoded = self::envelopeFromPayload((string)$row->getPayload());
			if ($decoded === null) {
				$this->outbox->markFailed($id, $epoch, true, 'invalid_payload');
				$result['failed']++;
				continue;
			}
			try {
				$mail = $this->withResolvedAttachments($decoded['mail'], $decoded['attachmentIds']);
				$this->transport()->send($mail);
				$this->outbox->markSent($id, $epoch);
				$result['sent']++;
			} catch (\Throwable $e) {
				// No address in logs; the row keeps the machine reason.
				$this->logger->warning('ticketcheck.customer_mail_outbox: send failed', [
					'app' => 'ticketcheck',
					'outbox_id' => $id,
					'attempt' => $epoch,
					'exception' => $e,
				]);
				$this->outbox->markFailed($id, $epoch, $epoch >= self::MAX_ATTEMPTS, 'send_error');
				$result['deferred']++;
			}
		}

		return $result;
	}

	/** Cancel pending queued mail for a deleted ticket (AC-4). */
	public function cancelForTicket(int $ticketId): int
	{
		return $this->outbox->cancelPendingByKeyPrefix(self::KEY_PREFIX . $ticketId . ':');
	}

	private function transport(): MailTransport
	{
		if ($this->inboundSmtp !== null && $this->inboundSmtp->mailboxSmtpActive()) {
			return new MailboxSmtpTransport($this->inboundSmtp);
		}

		return new InstanceMailerTransport($this->mailer);
	}

	/**
	 * @param list<int> $attachmentIds
	 */
	private static function payloadFor(TicketMail $mail, array $attachmentIds = []): string
	{
		$ids = [];
		foreach ($attachmentIds as $attachmentId) {
			$attachmentId = (int)$attachmentId;
			if ($attachmentId > 0) {
				$ids[$attachmentId] = true;
			}
		}

		return json_encode([
			'to' => $mail->to,
			'cc' => $mail->cc,
			'subject' => $mail->subject,
			'textBody' => $mail->textBody,
			'htmlBody' => $mail->htmlBody,
			'headers' => $mail->headers,
			'from' => $mail->from,
			'fromName' => $mail->fromName,
			// Files ride by reference only; the drain re-resolves them.
			'attachment_ids' => array_keys($ids),
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
	}

	/**
	 * Re-resolve attachment ids at send time (PM-07-AC5): a deleted or
	 * unreadable file degrades to one omission line, the mail still goes.
	 * Budget and per-file rules are Wave 0's (MailAttachmentService).
	 */
	/**
	 * @param list<int> $ids
	 */
	private function withResolvedAttachments(TicketMail $mail, array $ids): TicketMail
	{
		if ($this->attachments === null || $this->delivery === null || $ids === []) {
			return $mail;
		}
		$budget = (int)($this->config?->getAppValue('ticketcheck', 'email_attachments_max_total_bytes', '8388608') ?? 8388608);
		$used = 0;
		$items = [];
		$omitted = [];
		foreach ($ids as $attachmentId) {
			try {
				$row = $this->attachments->find((int)$attachmentId);
			} catch (\OCP\AppFramework\Db\DoesNotExistException) {
				// The row is gone: the name is unknowable, the fact is not.
				$omitted[] = '#' . (int)$attachmentId;
				continue;
			}
			$path = $this->delivery->resolveFilesystemPath((int)$row->getTicketId(), $row);
			if ($path === null) {
				$omitted[] = $row->getFileName();
				continue;
			}
			$size = (int)(@filesize($path) ?: 0);
			if ($size <= 0 || $used + $size > $budget) {
				$omitted[] = $row->getFileName();
				continue;
			}
			$data = @file_get_contents($path);
			if (!is_string($data)) {
				$omitted[] = $row->getFileName();
				continue;
			}
			$used += strlen($data);
			$items[] = [
				'filename' => (string)$row->getFileName(),
				'mime' => (string)$row->getMimeType(),
				'data' => $data,
			];
		}
		if ($omitted === []) {
			return $this->rebuild($mail, $items, $mail->textBody, $mail->htmlBody);
		}
		$l = $this->l10nFactory?->get('ticketcheck');
		$notice = $l !== null
			? $l->t('email_attachments_omitted', [implode(', ', $omitted)])
			: 'Not sent by e-mail (too large or unavailable): ' . implode(', ', $omitted);
		$html = $mail->htmlBody !== ''
			? $mail->htmlBody . '<p>' . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') . '</p>'
			: '';

		return $this->rebuild($mail, $items, $mail->textBody . "\n" . $notice . "\n", $html);
	}

	/**
	 * @param list<array{filename: string, mime: string, data: string}> $items
	 */
	private function rebuild(TicketMail $mail, array $items, string $textBody, string $htmlBody): TicketMail
	{
		return new TicketMail(
			$mail->to,
			$mail->cc,
			$mail->subject,
			$textBody,
			$htmlBody,
			$items,
			$mail->headers,
			$mail->from,
			$mail->fromName,
		);
	}

	/**
	 * @return ?array{mail: TicketMail, attachmentIds: list<int>}
	 */
	private static function envelopeFromPayload(string $payload): ?array
	{
		$data = json_decode($payload, true);
		if (!is_array($data) || !is_array($data['to'] ?? null) || $data['to'] === []) {
			return null;
		}
		$attachmentIds = [];
		foreach ((array)($data['attachment_ids'] ?? []) as $id) {
			if ((int)$id > 0) {
				$attachmentIds[] = (int)$id;
			}
		}

		return [
			'mail' => new TicketMail(
				$data['to'],
				is_array($data['cc'] ?? null) ? $data['cc'] : [],
				(string)($data['subject'] ?? ''),
				(string)($data['textBody'] ?? ''),
				(string)($data['htmlBody'] ?? ''),
				[],
				is_array($data['headers'] ?? null) ? $data['headers'] : [],
				(string)($data['from'] ?? ''),
				(string)($data['fromName'] ?? ''),
			),
			'attachmentIds' => $attachmentIds,
		];
	}
}
