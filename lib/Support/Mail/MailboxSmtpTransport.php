<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

use OCA\Ticketcheck\Service\OutboundMailBudgetService;

/**
 * Transport adapter for the shared-mailbox SMTP builder (PM-04).
 *
 * Maps the envelope onto the existing InboundSmtpSendService arguments - it
 * never re-derives an address, header or filename. The SMTP builder supports
 * exactly one To recipient today; every current caller sends one, so more is
 * a programming error, not a runtime condition. The durable outbound abuse
 * boundary is crossed before the SMTP call and released after definite failure.
 */
final class MailboxSmtpTransport implements MailTransport
{
	public function __construct(
		private readonly MailboxMailSender $smtp,
		private readonly OutboundMailBudgetService $outboundMailBudget,
	) {
	}

	public function send(TicketMail $mail): bool
	{
		if (count($mail->to) !== 1) {
			throw new \InvalidArgumentException('Mailbox SMTP transport supports exactly one To recipient');
		}

		$budgetTokens = $this->reserveBudget($mail);
		if ($budgetTokens === null) {
			return false;
		}

		$to = (string)array_key_first($mail->to);
		try {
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
