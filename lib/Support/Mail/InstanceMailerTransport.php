<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Support\HelpdeskSmtpClient;
use OCP\Mail\IMailer;

/**
 * Transport adapter for the Nextcloud instance mailer (PM-04).
 *
 * Maps the envelope 1:1 onto IMessage. The durable outbound abuse boundary is
 * crossed before the SMTP call: exact-edge dedupe and actor/recipient/entity
 * budgets reserve ledger rows first, and a definite transport failure releases
 * them so retry consumes no budget.
 */
final class InstanceMailerTransport implements MailTransport
{
	public function __construct(
		private readonly IMailer $mailer,
		private readonly OutboundMailBudgetService $outboundMailBudget,
	) {
	}

	public function send(TicketMail $mail): bool
	{
		$budgetTokens = $this->reserveBudget($mail);
		if ($budgetTokens === null) {
			return false;
		}

		try {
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
			return true;
		} catch (\Throwable $e) {
			$this->releaseBudget($budgetTokens);
			throw $e;
		}
	}

	/** @return list<string>|null release tokens, null when dedupe/budget suppresses */
	private function reserveBudget(TicketMail $mail): ?array
	{
		$tokens = [];
		$recipients = [];
		foreach (array_keys($mail->to) as $recipient) {
			$recipients[strtolower((string)$recipient)] = (string)$recipient;
		}
		foreach (array_keys($mail->cc) as $recipient) {
			$recipients[strtolower((string)$recipient)] ??= (string)$recipient;
		}
		$queuedToken = count($recipients) === 1 ? trim((string)($mail->budget['reservationToken'] ?? '')) : '';
		foreach (array_values($recipients) as $recipient) {
			$token = null;
			$expectedToken = OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
				$mail->budget['kind'],
				$mail->budget['actor'],
				(string)$recipient,
				$mail->budget['dedupeKey'],
				$mail->budget['entityType'],
				$mail->budget['entityId'],
			));
			if ($queuedToken !== '' && !hash_equals($expectedToken, $queuedToken)) {
				// Serialized queue payloads are internal, but defense in depth is
				// cheap here: a reservation for another edge must never authorize
				// this recipient-visible SMTP send.
				$this->releaseBudget($tokens);
				return null;
			}
			if ($queuedToken !== '' && $this->outboundMailBudget->verifyQueued($queuedToken)) {
				$token = $queuedToken;
			} else {
				$token = $this->outboundMailBudget->reserve(
					$mail->budget['kind'],
					$mail->budget['actor'],
					(string)$recipient,
					$mail->budget['dedupeKey'],
					$mail->budget['entityType'],
					$mail->budget['entityId'],
				);
				if ($token === null || !$this->outboundMailBudget->verifyQueued($token)) {
					if ($token !== null) {
						$this->outboundMailBudget->release($token);
					}
					$this->releaseBudget($tokens);
					return null;
				}
			}
			$tokens[] = $token;
		}
		return $tokens;
	}

	/** @param list<string> $tokens */
	private function releaseBudget(array $tokens): void
	{
		foreach (array_unique($tokens) as $token) {
			$this->outboundMailBudget->release($token);
		}
	}
}
