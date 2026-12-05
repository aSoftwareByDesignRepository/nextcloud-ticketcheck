<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\BackgroundJob;

use OCA\Ticketcheck\Db\TcTimeCaptureMapper;
use OCA\Ticketcheck\Service\TimerStateMachine;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Executes due outbox retries; ProjectCheck access remains facade-only inside TimerStateMachine. */
final class TimeCaptureSyncRetryJob extends TimedJob
{
    public function __construct(
        ITimeFactory $time,
        private readonly TcTimeCaptureMapper $captureMapper,
        private readonly TimerStateMachine $stateMachine,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(15 * 60);
    }

    protected function run($argument): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach ($this->captureMapper->findDueForSync(100, $now) as $capture) {
            try {
                // retrySync takes the per-user transition lock internally. A busy owner
                // transition therefore skips this row until the next cron tick.
                $this->stateMachine->retrySync((int)$capture->getId(), $capture->getUserId());
            } catch (\Throwable $e) {
                $this->logger->info('TicketCheck: time capture sync retry skipped', [
                    'app' => 'ticketcheck',
                    'captureId' => (int)$capture->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
