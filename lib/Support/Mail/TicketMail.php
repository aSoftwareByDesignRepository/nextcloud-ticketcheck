<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

/**
 * One outbound mail, described once (PM-04).
 *
 * This is the only place that decides what an outbound mail contains: both
 * transports map this envelope 1:1. Header-bound strings are normalized in
 * the constructor so the instance mailer and the mailbox SMTP builder can
 * never receive different bytes for the same mail.
 */
final class TicketMail
{
	public const MAX_ATTACHMENT_NAME = 180;

	/** @var array<string,string> address => display name */
	public readonly array $to;

	/** @var array<string,string> address => display name */
	public readonly array $cc;

	public readonly string $subject;
	public readonly string $textBody;
	public readonly string $htmlBody;

	/** @var list<array{filename: string, mime: string, data: string}> */
	public readonly array $attachments;

	/** @var array{messageId: string, references: string, autoSubmitted: string, xAutoResponseSuppress: string, replyTo: string} */
	public readonly array $headers;

	public readonly string $from;
	public readonly string $fromName;

	/**
	 * Workflow-classified durable-mail-guard context. `dedupeKey` is stable
	 * across transport-level attachment retries; when a caller does not supply
	 * one, the recipient-visible subject/body/attachment content is hashed
	 * here. Recipient identity
	 * is deliberately not stored on the shared envelope — the transport that
	 * knows the concrete recipient derives that dimension.
	 *
	 * @var array{kind:string,actor:string,dedupeKey:string,entityType:string,entityId:?int,reservationToken?:string}
	 */
	public readonly array $budget;

	/**
	 * @param array<string,string> $to address => display name
	 * @param array<string,string> $cc address => display name
	 * @param list<array{filename?: string, mime?: string, data?: string}> $attachments
	 * @param array{messageId?: string, references?: string, autoSubmitted?: string, xAutoResponseSuppress?: string, replyTo?: string} $headers
	 * @param array{kind?:string,actor?:string,dedupeKey?:string,entityType?:string,entityId?:?int,reservationToken?:string} $budget
	 */
	public function __construct(
		array $to,
		array $cc,
		string $subject,
		string $textBody,
		string $htmlBody,
		array $attachments,
		array $headers,
		string $from,
		string $fromName,
		array $budget = [],
	) {
		$this->to = self::normalizeAddresses($to);
		$this->cc = self::normalizeAddresses($cc);
		$this->subject = self::oneLine($subject);
		$this->textBody = $textBody;
		$this->htmlBody = $htmlBody;
		$this->attachments = self::normalizeAttachments($attachments);
		$this->headers = [
			'messageId' => self::oneLine((string)($headers['messageId'] ?? '')),
			'references' => self::oneLine((string)($headers['references'] ?? '')),
			'autoSubmitted' => self::oneLine((string)($headers['autoSubmitted'] ?? '')),
			'xAutoResponseSuppress' => self::oneLine((string)($headers['xAutoResponseSuppress'] ?? '')),
			'replyTo' => self::oneLine((string)($headers['replyTo'] ?? '')),
		];
		$this->from = trim(self::oneLine($from));
		$this->fromName = self::oneLine($fromName);
		$this->budget = self::normalizeBudget($budget, self::logicalContentHash(
			$this->subject,
			$this->textBody,
			$this->htmlBody,
			$this->attachments,
			$this->cc,
			$this->from,
			$this->fromName,
			$this->headers['replyTo'],
		));
	}

	/**
	 * The same envelope with no files (the Wave 0 retry-once-without-files
	 * path). Every other field is preserved.
	 */
	public function withoutAttachments(): self
	{
		return new self(
			$this->to,
			$this->cc,
			$this->subject,
			$this->textBody,
			$this->htmlBody,
			[],
			$this->headers,
			$this->from,
			$this->fromName,
			$this->budget,
		);
	}

	/**
	 * One wire-size estimate for every transport (PM-04): bodies as sent,
	 * attachments base64-inflated (4/3), plus a fixed part/header overhead.
	 * Both adapters report this same number - the choice of transport can
	 * never change the accounting.
	 */
	public function wireEstimateBytes(): int
	{
		$attachmentBytes = 0;
		foreach ($this->attachments as $attachment) {
			$attachmentBytes += (int)ceil(strlen($attachment['data']) * 4 / 3);
		}

		return strlen($this->textBody)
			+ strlen($this->htmlBody)
			+ $attachmentBytes
			+ 512 * count($this->attachments)
			+ 1024;
	}


	/**
	 * @param array{kind?:string,actor?:string,dedupeKey?:string,entityType?:string,entityId?:?int,reservationToken?:string} $budget
	 * @return array{kind:string,actor:string,dedupeKey:string,entityType:string,entityId:?int,reservationToken?:string}
	 */
	private static function normalizeBudget(array $budget, string $fallbackDedupeKey): array
	{
		$entityId = null;
		if (isset($budget['entityId'])) {
			$candidate = (int)$budget['entityId'];
			$entityId = $candidate > 0 ? $candidate : null;
		}
		$dedupeKey = trim((string)($budget['dedupeKey'] ?? ''));
		$out = [
			'kind' => mb_substr(trim((string)($budget['kind'] ?? '')) !== '' ? trim((string)$budget['kind']) : 'unclassified', 0, 64),
			'actor' => mb_substr(trim((string)($budget['actor'] ?? '')) !== '' ? trim((string)$budget['actor']) : 'system:unauthenticated', 0, 191),
			'dedupeKey' => $dedupeKey !== '' ? mb_substr($dedupeKey, 0, 128) : $fallbackDedupeKey,
			'entityType' => mb_substr(trim((string)($budget['entityType'] ?? '')) !== '' ? trim((string)$budget['entityType']) : '-', 0, 32),
			'entityId' => $entityId,
		];
		$reservationToken = trim((string)($budget['reservationToken'] ?? ''));
		if ($reservationToken !== '') {
			$out['reservationToken'] = mb_substr($reservationToken, 0, 64);
		}
		return $out;
	}

	/**
	 * Stable recipient-visible logical-edge hash. Attachment bytes and names are
	 * part of the edge, while attachment order is not; withoutAttachments()
	 * carries the already-normalized budget forward, so the transport-level
	 * no-files retry still collapses onto the same logical mail.
	 *
	 * @param list<array{filename: string, mime: string, data: string}> $attachments
	 * @param array<string,string> $cc
	 */
	private static function logicalContentHash(string $subject, string $textBody, string $htmlBody, array $attachments, array $cc, string $from, string $fromName, string $replyTo): string
	{
		$attachmentHashes = [];
		foreach ($attachments as $attachment) {
			$attachmentHashes[] = hash('sha256', $attachment['filename'] . "\x1f" . $attachment['mime'] . "\x1f" . hash('sha256', $attachment['data']));
		}
		sort($attachmentHashes, SORT_STRING);
		$ccKeys = [];
		foreach ($cc as $address => $name) {
			$ccKeys[] = strtolower((string)$address) . "\x1f" . (string)$name;
		}
		sort($ccKeys, SORT_STRING);
		return hash('sha256', implode("\x1f", [
			$subject,
			$textBody,
			$htmlBody,
			implode("\x1e", $attachmentHashes),
			implode("\x1e", $ccKeys),
			strtolower($from),
			$fromName,
			strtolower($replyTo),
		]));
	}

	/** @param array<string,string> $addresses */
	private static function normalizeAddresses(array $addresses): array
	{
		$out = [];
		foreach ($addresses as $address => $name) {
			$address = trim(self::oneLine((string)$address));
			if ($address === '') {
				continue;
			}
			$out[$address] = self::oneLine((string)$name);
		}

		return $out;
	}

	/**
	 * @param list<array{filename?: string, mime?: string, data?: string}> $attachments
	 * @return list<array{filename: string, mime: string, data: string}>
	 */
	private static function normalizeAttachments(array $attachments): array
	{
		$out = [];
		foreach ($attachments as $attachment) {
			$filename = trim(str_replace(['"', "\0"], '', self::oneLine((string)($attachment['filename'] ?? ''))));
			if ($filename === '' || $filename === '.' || $filename === '..') {
				$filename = 'attachment.bin';
			}
			$filename = mb_substr($filename, 0, self::MAX_ATTACHMENT_NAME);
			$mime = strtolower(trim((string)($attachment['mime'] ?? '')));
			if ($mime === '' || preg_match('/^[a-z0-9.+-]+\/[a-z0-9.+-]+$/', $mime) !== 1) {
				$mime = 'application/octet-stream';
			}
			$out[] = [
				'filename' => $filename,
				'mime' => $mime,
				'data' => (string)($attachment['data'] ?? ''),
			];
		}

		return $out;
	}

	/** Strip every character that could start a new header line. */
	private static function oneLine(string $value): string
	{
		return str_replace(["\r", "\n", "\0"], '', $value);
	}
}
