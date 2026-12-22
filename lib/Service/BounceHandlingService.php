<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Hard/soft bounce handling for the customer-mail outbox (W4 follow-up,
 * PM-07-AC3). A DSN is machine mail: it never becomes a ticket. A hard bounce
 * marks the original outbox row `bounced` (or ledgers a bounce row when the
 * original is gone) and suppresses the address once the configured threshold
 * is reached. The address is never logged.
 */
final class BounceHandlingService
{
	public const DEFAULT_SUPPRESS_THRESHOLD = 1;
	public const SUPPRESS_THRESHOLD_KEY = 'external_bounce_suppress_threshold';

	public function __construct(
		private readonly MailOutboxMapper $outbox,
		private readonly ExternalMailOptoutService $optout,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param array{recipient: string, action: string, status: string, hard: bool, originalMessageId: string} $dsn
	 * @return array{hard: bool, outbox_id: ?int, suppressed: bool}
	 */
	public function handle(array $dsn): array
	{
		$recipient = strtolower(trim($dsn['recipient']));
		$row = $dsn['originalMessageId'] !== ''
			? $this->outbox->findByPayloadMessageId($dsn['originalMessageId'])
			: null;
		if ($recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
			$row ??= $this->outbox->findLatestSentForAddress($recipient);
		} elseif ($row !== null) {
			$recipient = strtolower((string)$row->getToEmail());
		}

		if (!$dsn['hard']) {
			// 4.x.x delay: no row change, no suppression.
			$this->logger->info('ticketcheck.bounce: transient delivery delay', [
				'app' => 'ticketcheck',
				'status' => $dsn['status'],
			]);
			return ['hard' => false, 'outbox_id' => $row !== null ? (int)$row->getId() : null, 'suppressed' => false];
		}

		$outboxId = null;
		if ($row !== null) {
			$outboxId = (int)$row->getId();
			$this->outbox->markBounced($outboxId, $dsn['status'] !== '' ? $dsn['status'] : 'bounced');
		} elseif ($recipient !== '') {
			// No queued row survives (purged or never queued): still count the
			// bounce so a repeatedly bouncing address is suppressed.
			$this->outbox->recordBounce($recipient, $dsn['status']);
		}

		$suppressed = false;
		if ($recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
			$threshold = max(1, (int)$this->config->getAppValue(
				'ticketcheck',
				self::SUPPRESS_THRESHOLD_KEY,
				(string)self::DEFAULT_SUPPRESS_THRESHOLD,
			));
			if ($this->outbox->countBouncedForAddress($recipient) >= $threshold) {
				$this->optout->optOutGlobal($recipient);
				$suppressed = true;
			}
		}

		$this->logger->info('ticketcheck.bounce: hard bounce handled', [
			'app' => 'ticketcheck',
			'outbox_id' => $outboxId,
			'status' => $dsn['status'],
			'suppressed' => $suppressed,
		]);

		return ['hard' => true, 'outbox_id' => $outboxId, 'suppressed' => $suppressed];
	}
}
