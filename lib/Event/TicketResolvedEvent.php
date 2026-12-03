<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alexander Mäule <info@software-by-design.de>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Event;

use OCA\Ticketcheck\Db\Ticket;
use OCP\EventDispatcher\Event;

/**
 * Dispatched after a ticket transitions into the terminal done state.
 *
 * Suite contract (SurveyCheck MH-13): consumers must never type-hint back
 * into TicketCheck, so the payload travels as a plain serialization shape.
 * Internal fields (descriptions, internal notes, assignees) are deliberately
 * absent — the CSAT audience only receives what the invitation needs.
 *
 * Not emitted for structural closes (merge-away, split close): those are
 * not customer-facing resolutions and would double-mail the requester.
 */
class TicketResolvedEvent extends Event
{
	/**
	 * @param array{ticket_id:int,ticket_number:string,customer_id:?int,customer_email:string,customer_name:string,closed_at:string} $snapshot
	 */
	public function __construct(
		private readonly array $snapshot,
		private readonly string $eventId,
	) {
		parent::__construct();
	}

	public static function fromTicket(Ticket $ticket): self
	{
		$closedAt = $ticket->getClosedAt() ?? new \DateTime('now');
		$iso = $closedAt->format('c');
		$id = (int)$ticket->getId();
		return new self(
			[
				'ticket_id' => $id,
				'ticket_number' => (string)$ticket->getTicketNumber(),
				'customer_id' => $ticket->getCustomerId(),
				'customer_email' => (string)$ticket->getCustomerEmail(),
				'customer_name' => (string)$ticket->getCustomerName(),
				'closed_at' => $iso,
				'status' => 'done',
			],
			// closed_at is stable per resolution: retries of the same close
			// collapse on this key, a reopen+re-resolve mints a new one.
			'ticket-resolved:' . $id . ':' . hash('sha256', $iso),
		);
	}

	public function getEventId(): string
	{
		return $this->eventId;
	}

	public function getTicketId(): int
	{
		return $this->snapshot['ticket_id'];
	}

	/** @return array<string,mixed> the CSAT contract payload, nothing else */
	public function getWebhookSerializable(): array
	{
		return ['event_id' => $this->eventId] + $this->snapshot;
	}
}
