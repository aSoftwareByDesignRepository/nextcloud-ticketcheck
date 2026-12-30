<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mail;

/**
 * One transport that can deliver a {@see TicketMail} envelope (PM-04).
 *
 * Implementations throw on transport failure and return false only when the
 * durable abuse boundary suppresses the edge before dispatch; the caller owns
 * soft-fail, logging and the retry-once-without-files policy.
 */
interface MailTransport
{
	public function send(TicketMail $mail): bool;
}
