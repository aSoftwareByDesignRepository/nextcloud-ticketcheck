<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Exception;

/**
 * Thrown when a status write violates the transition graph
 * (Ticket::canTransition) — e.g. done→new, done→waiting. Distinct type so
 * API surfaces can answer a precise 422 instead of a generic 400/500.
 */
final class IllegalStatusTransitionException extends \Exception
{
	public function __construct(
		private readonly string $fromStatus,
		private readonly string $toStatus,
	) {
		parent::__construct('Illegal status transition: ' . $fromStatus . ' -> ' . $toStatus); // l10n-ok — internal diagnostic; catch sites render localized 'status_transition_not_allowed'
	}

	public function getFromStatus(): string
	{
		return $this->fromStatus;
	}

	public function getToStatus(): string
	{
		return $this->toStatus;
	}
}
