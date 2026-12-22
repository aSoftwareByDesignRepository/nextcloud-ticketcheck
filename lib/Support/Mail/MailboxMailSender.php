<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

/**
 * Narrow port for the mailbox-SMTP leg (PM-04).
 *
 * The production implementation is InboundSmtpSendService; the interface
 * exists so the adapter's mapping can be asserted without a socket.
 */
interface MailboxMailSender
{
	/**
	 * @param list<string> $cc
	 * @param list<array{filename: string, mime: string, data: string}> $attachments
	 */
	public function send(
		string $to,
		string $toName,
		string $subject,
		string $textBody,
		string $htmlBody = '',
		string $replyTo = '',
		array $cc = [],
		?string $messageId = null,
		?string $references = null,
		array $attachments = [],
		string $autoSubmitted = '',
		string $xAutoResponseSuppress = '',
	): void;
}
