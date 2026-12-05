<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\BackgroundJob;

use OCA\Ticketcheck\Db\TcTimeCaptureMapper;
use OCA\Ticketcheck\Service\TimerStateMachine;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Bounded nightly reconciliation of recently active ProjectCheck links; never scans pc_* tables directly. */
final class TimeCaptureReconcileJob extends TimedJob
{
    public function __construct(
        ITimeFactory $time,
        private readonly TcTimeCaptureMapper $captureMapper,
        private readonly TimerStateMachine $stateMachine,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(24 * 60 * 60);
    }

    protected function run($argument): void
    {
        foreach ($this->captureMapper->findLinkedForReconciliation(500) as $capture) {
            try {
                $this->stateMachine->reconcileCaptureLink($capture);
            } catch (\Throwable $e) {
                $this->logger->info('TicketCheck: time capture reconciliation skipped', [
                    'app' => 'ticketcheck',
                    'captureId' => (int)$capture->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
