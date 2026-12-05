<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Exception;

class CompanionRateLimitException extends \Exception
{
	public function __construct(private readonly int $retryAfter)
	{
		parent::__construct('RATE_LIMITED');
	}

	public function getRetryAfter(): int
	{
		return $this->retryAfter;
	}
}
