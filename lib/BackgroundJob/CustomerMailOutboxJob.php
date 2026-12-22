<?php

declare(strict_types=1);

/**
 * Drains the durable automated customer-mail queue (W4 / PM-07, amended by
 * BQ-W4-1). Agent-triggered replies never enter this queue - they stay
 * synchronous so the attachment honesty report is real.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\BackgroundJob;

use OCA\Ticketcheck\Service\CustomerMailOutboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class CustomerMailOutboxJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly CustomerMailOutboxService $outbox,
	) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	protected function run($argument): void
	{
		$this->outbox->drainDue(100);
	}
}
