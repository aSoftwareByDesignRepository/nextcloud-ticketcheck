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
	 * @param array<string,string> $to address => display name
	 * @param array<string,string> $cc address => display name
	 * @param list<array{filename?: string, mime?: string, data?: string}> $attachments
	 * @param array{messageId?: string, references?: string, autoSubmitted?: string, xAutoResponseSuppress?: string, replyTo?: string} $headers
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
