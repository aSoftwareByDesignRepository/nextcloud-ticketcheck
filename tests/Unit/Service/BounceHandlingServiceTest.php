<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Service\BounceHandlingService;
use OCA\Ticketcheck\Service\ExternalMailOptoutService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * W4 follow-up (PM-07-AC3): hard bounces mark/ledger and suppress, soft
 * bounces do nothing, and the threshold is configurable.
 */
class BounceHandlingServiceTest extends TestCase
{
	private array $appStore = [];

	private function optout(): ExternalMailOptoutService
	{
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = '', bool $lazy = false): string => $this->appStore[$key] ?? $default
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->appStore[$key] = $value;
				return true;
			}
		);
		$appConfig->method('searchKeys')->willReturnCallback(
			fn (string $app, string $prefix = '', bool $lazy = false): array => array_values(array_filter(
				array_keys($this->appStore),
				static fn (string $key): bool => str_starts_with($key, $prefix)
			))
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => $key === 'secret' ? 'bounce-secret' : $default
		);

		return new ExternalMailOptoutService($config, $appConfig, $this->createMock(IURLGenerator::class));
	}

	private function service(MailOutboxMapper $outbox, ?ExternalMailOptoutService $optout = null, string $threshold = '1'): BounceHandlingService
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === BounceHandlingService::SUPPRESS_THRESHOLD_KEY ? $threshold : $default
		);

		return new BounceHandlingService($outbox, $optout ?? $this->optout(), $config, $this->createMock(LoggerInterface::class));
	}

	private function dsn(array $o = []): array
	{
		return array_merge([
			'recipient' => 'gone@example.com',
			'action' => 'failed',
			'status' => '5.1.1',
			'hard' => true,
			'originalMessageId' => 'tc.ticket.42-abcdef0123.ab12cd34@example.com',
		], $o);
	}

	private function outboxRow(int $id, string $to = 'gone@example.com'): MailOutbox
	{
		$row = new MailOutbox();
		$row->setId($id);
		$row->setToEmail($to);
		return $row;
	}

	public function testHardBounceMarksTheOriginalRowAndSuppressesTheAddress(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByPayloadMessageId')->willReturn($this->outboxRow(7));
		$outbox->expects(self::once())->method('markBounced')->with(7, '5.1.1');
		$outbox->method('countBouncedForAddress')->with('gone@example.com')->willReturn(1);
		$optout = $this->optout();

		$result = $this->service($outbox, $optout)->handle($this->dsn());

		self::assertTrue($result['hard']);
		self::assertSame(7, $result['outbox_id']);
		self::assertTrue($result['suppressed']);
		self::assertTrue($optout->isGloballyOptedOut('gone@example.com'));
	}

	public function testSoftBounceChangesNothing(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->expects(self::never())->method('markBounced');
		$outbox->expects(self::never())->method('recordBounce');
		$optout = $this->optout();

		$result = $this->service($outbox, $optout)->handle($this->dsn(['status' => '4.2.2', 'hard' => false]));

		self::assertFalse($result['hard']);
		self::assertFalse($result['suppressed']);
		self::assertFalse($optout->isGloballyOptedOut('gone@example.com'));
	}

	public function testHardBounceWithoutOriginalRowIsLedgered(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByPayloadMessageId')->willReturn(null);
		$outbox->method('findLatestSentForAddress')->willReturn(null);
		$outbox->expects(self::once())->method('recordBounce')->with('gone@example.com', '5.1.1');
		$outbox->method('countBouncedForAddress')->willReturn(1);

		$result = $this->service($outbox)->handle($this->dsn());

		self::assertTrue($result['suppressed']);
	}

	public function testThresholdDefersSuppression(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByPayloadMessageId')->willReturn($this->outboxRow(7));
		$outbox->method('countBouncedForAddress')->willReturn(1);
		$optout = $this->optout();

		$result = $this->service($outbox, $optout, '2')->handle($this->dsn());

		self::assertFalse($result['suppressed'], 'one bounce is below a threshold of two');
		self::assertFalse($optout->isGloballyOptedOut('gone@example.com'));
	}

	public function testUnroutableBounceIsHarmless(): void
	{
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findByPayloadMessageId')->willReturn(null);
		$outbox->expects(self::never())->method('recordBounce');
		$outbox->expects(self::never())->method('countBouncedForAddress');

		$result = $this->service($outbox)->handle($this->dsn(['recipient' => '', 'originalMessageId' => '']));

		self::assertTrue($result['hard']);
		self::assertFalse($result['suppressed']);
		self::assertNull($result['outbox_id']);
	}
}
