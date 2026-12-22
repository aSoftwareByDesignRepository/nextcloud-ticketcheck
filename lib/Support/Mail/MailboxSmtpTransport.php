<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

use OCA\Ticketcheck\Support\Mail\MailboxMailSender;

/**
 * Transport adapter for the shared-mailbox SMTP builder (PM-04).
 *
 * Maps the envelope onto the existing InboundSmtpSendService arguments - it
 * never re-derives an address, header or filename. The SMTP builder supports
 * exactly one To recipient today; every current caller sends one, so more is
 * a programming error, not a runtime condition.
 */
final class MailboxSmtpTransport implements MailTransport
{
	public function __construct(
		private readonly MailboxMailSender $smtp,
	) {
	}

	public function send(TicketMail $mail): void
	{
		if (count($mail->to) !== 1) {
			throw new \InvalidArgumentException('Mailbox SMTP transport supports exactly one To recipient');
		}
		$to = (string)array_key_first($mail->to);
		$this->smtp->send(
			$to,
			$mail->to[$to],
			$mail->subject,
			$mail->textBody,
			$mail->htmlBody,
			$mail->headers['replyTo'],
			array_keys($mail->cc),
			$mail->headers['messageId'] !== '' ? $mail->headers['messageId'] : null,
			$mail->headers['references'] !== '' ? $mail->headers['references'] : null,
			$mail->attachments,
			$mail->headers['autoSubmitted'],
			$mail->headers['xAutoResponseSuppress'],
		);
	}
}
