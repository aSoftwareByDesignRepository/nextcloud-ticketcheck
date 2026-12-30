<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\BackgroundJob\CustomerMailOutboxJob;
use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\CustomerMailOutboxService;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Support\Mail\TicketMail;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * PM-07 (amended by BQ-W4-1): automated customer mail is queued durably and
 * drained through the W3 envelope transports; agent replies never use it.
 */
class CustomerMailOutboxServiceTest extends TestCase
{
	private function allowMailBudget(): OutboundMailBudgetService
	{
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturnCallback(static function (
			string $kind,
			string $actorKey,
			string $recipientKey,
			string $dedupeKey,
			string $entityType = '',
			?int $entityId = null,
		): string {
			return OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
				$kind,
				$actorKey,
				$recipientKey,
				$dedupeKey,
				$entityType,
				$entityId,
			));
		});
		$budget->method('verifyQueued')->willReturn(true);
		return $budget;
	}

	private function mail(array $overrides = []): TicketMail
	{
		return new TicketMail(
			$overrides['to'] ?? ['customer@example.com' => 'Customer'],
			$overrides['cc'] ?? [],
			$overrides['subject'] ?? 'Ticket #42 updated',
			$overrides['textBody'] ?? 'Your ticket changed.',
			$overrides['htmlBody'] ?? '<p>Your ticket changed.</p>',
			$overrides['attachments'] ?? [],
			[
				'messageId' => 'tc.ticket.42-abcdef0123.ab12cd34@example.com',
				'references' => 'tc.ticket.42-abcdef0123@example.com',
				'autoSubmitted' => 'auto-generated',
				'xAutoResponseSuppress' => 'All',
				'replyTo' => 'support+42-abcdef0123@example.com',
			],
			'support@example.com',
			'Support',
		);
	}

	private function service(
		MailOutboxMapper $outbox,
		?IMailer $mailer = null,
		?AttachmentMapper $attachments = null,
		?AttachmentDeliveryService $delivery = null,
		?IConfig $config = null,
		?IFactory $l10nFactory = null,
		?OutboundMailBudgetService $outboundMailBudget = null,
	): CustomerMailOutboxService {
		return new CustomerMailOutboxService(
			$outbox,
			$mailer ?? $this->createMock(IMailer::class),
			null,
			$this->createMock(LoggerInterface::class),
			$attachments,
			$delivery,
			$config,
			$l10nFactory,
			$outboundMailBudget ?? $this->allowMailBudget(),
		);
	}

	private function attachmentRow(int $id, string $name, string $mime = 'application/pdf'): Attachment
	{
		$row = new Attachment();
		$row->setId($id);
		$row->setTicketId(42);
		$row->setFileName($name);
		$row->setFilePath('stored-' . $id . '.bin');
		$row->setMimeType($mime);
		$row->setFileSize(5);
		return $row;
	}

	private function l10nFactory(): IFactory
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $key, array $params = []): string => $key . ($params !== [] ? ':' . implode(',', $params) : '')
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		return $factory;
	}

	private function configuredBudget(int $bytes): IConfig
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'email_attachments_max_total_bytes' ? (string)$bytes : $default
		);
		return $config;
	}

	public function testEnqueueStoresEnvelopeWithoutAttachmentBytes(): void
	{
		$stored = null;
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByIdempotencyKey')->willReturn(null);
		$outbox->expects(self::once())->method('insert')->willReturnCallback(
			static function (MailOutbox $row) use (&$stored): MailOutbox {
				$stored = $row;
				$row->setId(5);
				return $row;
			}
		);

		$id = $this->service($outbox)->enqueue($this->mail(), 42, 'status_changed');

		self::assertSame(5, $id);
		self::assertInstanceOf(MailOutbox::class, $stored);
		self::assertMatchesRegularExpression('/^custmail:42:[0-9a-f]{32}$/', (string)$stored->getIdempotencyKey());
		self::assertSame(CustomerMailOutboxService::TEMPLATE, $stored->getTemplate());
		self::assertSame('pending', $stored->getStatus());
		$payload = json_decode((string)$stored->getPayload(), true);
		self::assertSame(['customer@example.com' => 'Customer'], $payload['to']);
		self::assertSame('Ticket #42 updated', $payload['subject']);
		self::assertArrayNotHasKey('attachments', $payload);
	}

	public function testEnqueueRejectsCcFanoutInsteadOfQueueingAnUnderBudgetedEdge(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->expects(self::never())->method('insert');
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->expects(self::never())->method('reserve');

		self::assertNull($this->service($outbox, outboundMailBudget: $budget)->enqueue(
			$this->mail(['cc' => ['boss@example.com' => 'Boss']]),
			42,
			'status_changed',
		), 'queued automated mail has a single-recipient serialized reservation token; cc fanout must fail closed rather than bypass recipient budgets');
	}

	public function testExactRepeatNotificationIsCollapsedBeforeEnqueue(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->expects(self::once())->method('insert')->willReturnCallback(
			static function (MailOutbox $row): MailOutbox {
				$row->setId(1);
				return $row;
			}
		);
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$mail = $this->mail();
		$firstToken = OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
			'status_changed',
			$mail->budget['actor'],
			'customer@example.com',
			$mail->budget['dedupeKey'],
			'ticket',
			42,
		));
		$budget->expects(self::exactly(2))->method('reserve')->willReturnOnConsecutiveCalls($firstToken, null);

		$service = $this->service($outbox, outboundMailBudget: $budget);
		self::assertSame(1, $service->enqueue($this->mail(), 42, 'status_changed'));
		self::assertNull($service->enqueue($this->mail(), 42, 'status_changed'), 'the exact repeated recipient-visible edge collapses before a second queue row or SMTP send');
	}

	public function testSameContentOnDistinctTicketsDoesNotCollapse(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->expects(self::exactly(2))->method('insert')->willReturnCallback(
			static function (MailOutbox $row): MailOutbox {
				static $id = 0;
				$id++;
				$row->setId($id);
				return $row;
			}
		);
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$entityIds = [];
		$budget->method('reserve')->willReturnCallback(
			static function (string $kind, string $actor, string $recipient, string $dedupeKey, string $entityType = '', ?int $entityId = null) use (&$entityIds): string {
				$entityIds[] = [$entityType, $entityId];
				return OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
					$kind,
					$actor,
					$recipient,
					$dedupeKey,
					$entityType,
					$entityId,
				));
			}
		);
		$budget->method('verifyQueued')->willReturn(true);

		$service = $this->service($outbox, outboundMailBudget: $budget);
		self::assertSame(1, $service->enqueue($this->mail(), 42, 'status_changed'));
		self::assertSame(2, $service->enqueue($this->mail(), 43, 'status_changed'));
		self::assertSame([['ticket', 42], ['ticket', 43]], $entityIds, 'ticket-scoped queue rows must fallback to their ticket entity before exact-edge dedupe');
	}

	public function testDrainSendsQueuedEnvelopeThroughInstanceTransport(): void
	{
		$stored = null;
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByIdempotencyKey')->willReturn(null);
		$outbox->method('insert')->willReturnCallback(
			static function (MailOutbox $row) use (&$stored): MailOutbox {
				$stored = $row;
				$row->setId(5);
				return $row;
			}
		);
		$outbox->method('dueBatch')->willReturnCallback(
			static function () use (&$stored): array {
				return $stored !== null ? [$stored] : [];
			}
		);
		$outbox->method('claim')->with(5, self::anything())->willReturn(true);
		$outbox->expects(self::once())->method('markSent')->with(5, 1);

		$message = $this->createMock(IMessage::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$message->expects(self::once())->method('setSubject')->with('Ticket #42 updated');
		$message->expects(self::once())->method('setTo')->with(['customer@example.com' => 'Customer']);
		$message->expects(self::once())->method('setPlainBody')->with('Your ticket changed.');
		$message->expects(self::once())->method('setHtmlBody')->with('<p>Your ticket changed.</p>');
		$mailer->expects(self::once())->method('send')->with($message);

		$consumed = [];
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->method('reserve')->willReturnCallback(static function (
			string $kind,
			string $actorKey,
			string $recipientKey,
			string $dedupeKey,
			string $entityType = '',
			?int $entityId = null,
		): string {
			return OutboundMailBudgetService::eventKeyForHash(OutboundMailBudgetService::eventHash(
				$kind,
				$actorKey,
				$recipientKey,
				$dedupeKey,
				$entityType,
				$entityId,
			));
		});
		$budget->method('verifyQueued')->willReturnCallback(static function (string $token) use (&$consumed): bool {
			if (isset($consumed[$token])) {
				return false;
			}
			$consumed[$token] = true;
			return true;
		});

		$service = $this->service($outbox, $mailer, outboundMailBudget: $budget);
		self::assertNotNull($service->enqueue($this->mail(), 42, 'status_changed'));
		self::assertSame([], $consumed, 'queue insertion must not spend the one-time pre-SMTP consumption fence');
		self::assertSame(['sent' => 1, 'failed' => 0, 'deferred' => 0], $service->drainDue());
		self::assertCount(1, $consumed, 'the drain consumes the reservation exactly once immediately before SMTP');
	}

	public function testDrainRetriesOnTransportFailureAndMarksDeadAtTheCap(): void
	{
		$row = new MailOutbox();
		$row->setId(9);
		$row->setToEmail('customer@example.com');
		$row->setTemplate(CustomerMailOutboxService::TEMPLATE);
		$row->setPayload(json_encode([
			'to' => ['customer@example.com' => 'Customer'],
			'subject' => 's',
			'textBody' => 't',
			'htmlBody' => '',
			'headers' => [],
			'from' => 'support@example.com',
			'fromName' => 'Support',
		]));
		$row->setStatus('pending');
		$row->setAttempts(CustomerMailOutboxService::MAX_ATTEMPTS - 1);

		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('dueBatch')->willReturn([$row]);
		$outbox->method('claim')->willReturn(true);
		$outbox->expects(self::once())->method('markFailed')
			->with(9, CustomerMailOutboxService::MAX_ATTEMPTS, true, 'send_error');

		$mailer = $this->createMock(IMailer::class);
		$message = $this->createMock(IMessage::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->method('send')->willThrowException(new \RuntimeException('smtp down'));

		$result = $this->service($outbox, $mailer)->drainDue();
		self::assertSame(1, $result['deferred']);
	}

	public function testDrainFailsInvalidPayloadPermanently(): void
	{
		$row = new MailOutbox();
		$row->setId(11);
		$row->setTemplate(CustomerMailOutboxService::TEMPLATE);
		$row->setPayload('{not json');
		$row->setAttempts(0);

		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('dueBatch')->willReturn([$row]);
		$outbox->method('claim')->willReturn(true);
		$outbox->expects(self::once())->method('markFailed')->with(11, 1, true, 'invalid_payload');

		self::assertSame(1, $this->service($outbox)->drainDue()['failed']);
	}

	public function testLosingTheClaimSkipsTheRow(): void
	{
		$row = new MailOutbox();
		$row->setId(12);
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('dueBatch')->willReturn([$row]);
		$outbox->method('claim')->willReturn(false);
		$outbox->expects(self::never())->method('markSent');
		$outbox->expects(self::never())->method('markFailed');

		self::assertSame(['sent' => 0, 'failed' => 0, 'deferred' => 0], $this->service($outbox)->drainDue());
	}

	public function testBackgroundJobDrainsTheQueue(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->expects(self::once())->method('dueBatch')
			->with(100, [CustomerMailOutboxService::TEMPLATE])->willReturn([]);
		$job = new CustomerMailOutboxJob($this->createMock(ITimeFactory::class), $this->service($outbox));
		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, null);
	}

	public function testEnqueueStoresAttachmentIdsNeverBytes(): void
	{
		$stored = null;
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('insert')->willReturnCallback(
			static function (MailOutbox $row) use (&$stored): MailOutbox {
				$stored = $row;
				$row->setId(5);
				return $row;
			}
		);
		$mail = $this->mail(['attachments' => [['filename' => 'a.pdf', 'mime' => 'application/pdf', 'data' => 'SECRET-BYTES']]]);

		$this->service($outbox)->enqueue($mail, 42, 'status_changed', [7, 8, 8, 0]);

		$payload = (string)$stored->getPayload();
		self::assertSame([7, 8], json_decode($payload, true)['attachment_ids']);
		self::assertStringNotContainsString('SECRET-BYTES', $payload);
		self::assertStringNotContainsString('"attachments"', $payload);
	}

	public function testDrainReResolvesAttachmentsFromDisk(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'tc_mail_');
		self::assertIsString($tmp);
		file_put_contents($tmp, 'FILE-BYTES');

		$row = $this->queueOneRow([5]);
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('dueBatch')->willReturn([$row]);
		$outbox->method('claim')->willReturn(true);
		$outbox->expects(self::once())->method('markSent');

		$attachments = $this->createMock(AttachmentMapper::class);
		$attachments->method('find')->with(5)->willReturn($this->attachmentRow(5, 'beleg.pdf'));
		$delivery = $this->createMock(AttachmentDeliveryService::class);
		$delivery->method('resolveFilesystemPath')->willReturn($tmp);

		$message = $this->createMock(IMessage::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->expects(self::once())->method('createAttachment')
			->with('FILE-BYTES', 'beleg.pdf', 'application/pdf');
		$message->expects(self::once())->method('attach');
		$mailer->expects(self::once())->method('send');

		$this->service($outbox, $mailer, $attachments, $delivery, $this->configuredBudget(1000), $this->l10nFactory())->drainDue();
		unlink($tmp);
	}

	public function testDrainSendsWithoutDeletedAttachmentAndAddsNotice(): void
	{
		$row = $this->queueOneRow([9]);
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('dueBatch')->willReturn([$row]);
		$outbox->method('claim')->willReturn(true);
		$outbox->expects(self::once())->method('markSent');

		$attachments = $this->createMock(AttachmentMapper::class);
		$attachments->method('find')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$delivery = $this->createMock(AttachmentDeliveryService::class);

		$message = $this->createMock(IMessage::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($message);
		$mailer->expects(self::never())->method('createAttachment');
		$mailer->expects(self::once())->method('send');
		$text = '';
		$message->method('setPlainBody')->willReturnCallback(static function (string $body) use (&$text, $message) {
			$text = $body;
			return $message;
		});

		$this->service($outbox, $mailer, $attachments, $delivery, $this->configuredBudget(1000), $this->l10nFactory())->drainDue();
		self::assertStringContainsString('email_attachments_omitted', $text);
	}

	public function testDrainOmitsAttachmentOverBudget(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'tc_mail_');
		self::assertIsString($tmp);
		file_put_contents($tmp, str_repeat('x', 64));

		$row = $this->queueOneRow([5]);
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('dueBatch')->willReturn([$row]);
		$outbox->method('claim')->willReturn(true);
		$outbox->expects(self::once())->method('markSent');

		$attachments = $this->createMock(AttachmentMapper::class);
		$attachments->method('find')->willReturn($this->attachmentRow(5, 'big.pdf'));
		$delivery = $this->createMock(AttachmentDeliveryService::class);
		$delivery->method('resolveFilesystemPath')->willReturn($tmp);

		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
		$mailer->expects(self::never())->method('createAttachment');

		$this->service($outbox, $mailer, $attachments, $delivery, $this->configuredBudget(10), $this->l10nFactory())->drainDue();
		unlink($tmp);
	}

	/** @param list<int> $attachmentIds */
	private function queueOneRow(array $attachmentIds): MailOutbox
	{
		$row = new MailOutbox();
		$row->setId(13);
		$row->setToEmail('customer@example.com');
		$row->setTemplate(CustomerMailOutboxService::TEMPLATE);
		$row->setPayload(json_encode([
			'to' => ['customer@example.com' => 'Customer'],
			'subject' => 's',
			'textBody' => 't',
			'htmlBody' => '',
			'headers' => [],
			'from' => 'support@example.com',
			'fromName' => 'Support',
			'attachment_ids' => $attachmentIds,
		]));
		$row->setStatus('pending');
		$row->setAttempts(0);
		return $row;
	}

	public function testCancelForTicketUsesTheTicketKeyPrefix(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findPendingByKeyPrefix')->with('custmail:55:')->willReturn([]);
		$outbox->expects(self::once())->method('cancelPendingByKeyPrefix')->with('custmail:55:')->willReturn(2);

		self::assertSame(2, $this->service($outbox)->cancelForTicket(55));
	}

	public function testCancelForTicketReleasesOnlyRowsThatReallyCancelled(): void
	{
		$token = OutboundMailBudgetService::eventKeyForHash(hash('sha256', 'cancelled-edge'));
		$candidate = new MailOutbox();
		$candidate->setId(55);
		$candidate->setPayload(json_encode(['budget' => ['reservationToken' => $token]]) ?: '{}');
		$cancelled = new MailOutbox();
		$cancelled->setId(55);
		$cancelled->setStatus('cancelled');

		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findPendingByKeyPrefix')->with('custmail:55:')->willReturn([$candidate]);
		$outbox->method('cancelPendingByKeyPrefix')->with('custmail:55:')->willReturn(1);
		$outbox->method('find')->with(55)->willReturn($cancelled);
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->expects(self::once())->method('release')->with($token);

		self::assertSame(1, $this->service($outbox, outboundMailBudget: $budget)->cancelForTicket(55));
	}

	public function testCancelForTicketDoesNotReleaseAClaimedInFlightReservation(): void
	{
		$token = OutboundMailBudgetService::eventKeyForHash(hash('sha256', 'claimed-edge'));
		$candidate = new MailOutbox();
		$candidate->setId(56);
		$candidate->setPayload(json_encode(['budget' => ['reservationToken' => $token]]) ?: '{}');
		$claimed = new MailOutbox();
		$claimed->setId(56);
		$claimed->setStatus('sending');

		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findPendingByKeyPrefix')->with('custmail:56:')->willReturn([$candidate]);
		$outbox->method('cancelPendingByKeyPrefix')->with('custmail:56:')->willReturn(0);
		$outbox->expects(self::never())->method('find');
		$budget = $this->createMock(OutboundMailBudgetService::class);
		$budget->expects(self::never())->method('release');

		self::assertSame(0, $this->service($outbox, outboundMailBudget: $budget)->cancelForTicket(56));
	}
}
