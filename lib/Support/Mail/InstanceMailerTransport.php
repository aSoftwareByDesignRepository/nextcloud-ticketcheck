<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

use OCA\Ticketcheck\Support\HelpdeskSmtpClient;
use OCP\Mail\IMailer;

/**
 * Transport adapter for the Nextcloud instance mailer (PM-04).
 *
 * Maps the envelope 1:1 onto IMessage. The only transport-specific header
 * work lives here: X-Auto-Response-Suppress and Message-ID/References are
 * reachable only through the concrete OC\Mail\Message, applied best-effort
 * exactly as before.
 */
final class InstanceMailerTransport implements MailTransport
{
	public function __construct(
		private readonly IMailer $mailer,
	) {
	}

	public function send(TicketMail $mail): void
	{
		$message = $this->mailer->createMessage();
		$message->setSubject($mail->subject);
		$message->setTo($mail->to);
		if ($mail->cc !== []) {
			$message->setCc($mail->cc);
		}
		$message->setFrom([$mail->from => $mail->fromName]);
		$message->setHtmlBody($mail->htmlBody);
		$message->setPlainBody($mail->textBody);

		$replyTo = $mail->headers['replyTo'];
		if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
			$message->setReplyTo([$replyTo]);
		}
		if ($mail->headers['autoSubmitted'] !== '') {
			// IMessage only accepts the RFC 3834 literals; anything else is
			// dropped rather than passed as an arbitrary string.
			$autoSubmitted = match ($mail->headers['autoSubmitted']) {
				'auto-generated' => 'auto-generated',
				'auto-replied' => 'auto-replied',
				'no' => 'no',
				default => null,
			};
			if ($autoSubmitted !== null) {
				$message->setAutoSubmitted($autoSubmitted);
			}
		}

		if ($message instanceof \OC\Mail\Message) {
			try {
				$headers = $message->getSymfonyEmail()->getHeaders();
				if ($mail->headers['xAutoResponseSuppress'] !== '') {
					$headers->addTextHeader('X-Auto-Response-Suppress', $mail->headers['xAutoResponseSuppress']);
				}
				$messageId = HelpdeskSmtpClient::normalizeMessageId($mail->headers['messageId']);
				if ($messageId !== '') {
					$headers->addIdHeader('Message-ID', [trim($messageId, '<>')]);
				}
				$references = HelpdeskSmtpClient::normalizeMessageId($mail->headers['references']);
				if ($references !== '') {
					$headers->addIdHeader('References', [trim($references, '<>')]);
				}
			} catch (\Throwable) {
				// Header support is best-effort on older mailer backends.
			}
		}

		foreach ($mail->attachments as $attachment) {
			$message->attach($this->mailer->createAttachment(
				$attachment['data'],
				$attachment['filename'],
				$attachment['mime'],
			));
		}

		$this->mailer->send($message);
	}
}
