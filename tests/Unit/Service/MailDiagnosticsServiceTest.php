<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\InboundMessage;
use OCA\Ticketcheck\Db\InboundMessageMapper;
use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Service\InboundMailConfigService;
use OCA\Ticketcheck\Service\MailDiagnosticsService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/**
 * PM-08: read-only diagnostics over the persisted mail rows, hashed
 * recipients, machine codes only, redacted bundle.
 */
class MailDiagnosticsServiceTest extends TestCase
{
	private function inboundRow(array $o = []): InboundMessage
	{
		$row = new InboundMessage();
		$row->setId($o['id'] ?? 1);
		$row->setChannel($o['channel'] ?? 'imap');
		$row->setAction($o['action'] ?? 'ticket_created');
		$row->setError($o['error'] ?? null);
		$row->setFromAddr($o['from'] ?? 'Victim@Example.com');
		$row->setReceivedAt($o['at'] ?? new \DateTime('2026-12-22 10:00:00'));
		$row->setAttempts(1);
		return $row;
	}

	private function outboundRow(array $o = []): MailOutbox
	{
		$row = new MailOutbox();
		$row->setId($o['id'] ?? 2);
		$row->setTemplate($o['template'] ?? 'customer_mail');
		$row->setStatus($o['status'] ?? 'sent');
		$row->setErrorCode($o['error'] ?? null);
		$row->setToEmail($o['to'] ?? 'customer@example.com');
		$row->setPayload('{"subject":"Secret subject","attachments":[{"filename":"geheim.pdf"}]}');
		$row->setCreatedAt($o['at'] ?? new \DateTime('2026-12-22 11:00:00'));
		$row->setAttempts(1);
		return $row;
	}

	private function mailboxConfig(?InboundMessageMapper $reviewMapper = null): InboundMailConfigService
	{
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = '', bool $lazy = false): string => $default
		);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $k): string => $k);

		return new InboundMailConfigService(
			$appConfig,
			$this->createMock(IConfig::class),
			$this->createMock(ICrypto::class),
			$l,
			$reviewMapper,
		);
	}

	private function service(
		array $inboundRows = [],
		array $outboundRows = [],
		?InboundMessageMapper $reviewMapper = null,
		?IConfig $config = null,
		int $pending = 0,
		int $failed = 0,
	): MailDiagnosticsService {
		$inbound = $this->createMock(InboundMessageMapper::class);
		$inbound->method('findRecentForDiagnostics')->willReturn($inboundRows);
		$outbox = $this->createMock(MailOutboxMapper::class);
		$outbox->method('findRecentForDiagnostics')->willReturn($outboundRows);
		$outbox->method('countPending')->willReturn($pending);
		$outbox->method('countByStatus')->with('failed')->willReturn($failed);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->with('ticketcheck')->willReturn('2.10.0');

		return new MailDiagnosticsService(
			$inbound,
			$outbox,
			$this->mailboxConfig($reviewMapper),
			$config ?? $this->createMock(IConfig::class),
			$appManager,
		);
	}

	public function testOverviewMergesRowsNewestFirstWithHashedRecipients(): void
	{
		$service = $this->service(
			[$this->inboundRow()],
			[$this->outboundRow()],
			null,
			null,
			4,
			2,
		);

		$overview = $service->overview();

		self::assertSame(4, $overview['outbox_pending']);
		self::assertSame(2, $overview['outbox_failed']);
		self::assertCount(2, $overview['events']);
		self::assertSame('out', $overview['events'][0]['direction'], 'newest first');
		self::assertSame('in', $overview['events'][1]['direction']);
		self::assertSame(MailDiagnosticsService::hashAddress('Victim@Example.com'), $overview['events'][1]['recipient']);
		self::assertSame(MailDiagnosticsService::hashAddress('customer@example.com'), $overview['events'][0]['recipient']);
		self::assertNull($overview['events'][0]['attachments_count'], 'not recorded is null, not a fake zero');
		// No raw address anywhere in the rendered data.
		self::assertStringNotContainsString('customer@example.com', json_encode($overview) ?: '');
		self::assertStringNotContainsString('Victim@Example.com', json_encode($overview) ?: '');
	}

	public function testOverviewSurfacesTheReviewCountFromTheMailboxConfig(): void
	{
		$reviewMapper = $this->createMock(InboundMessageMapper::class);
		$reviewMapper->method('countReviewItems')->willReturn(7);
		$overview = $this->service([], [], $reviewMapper)->overview();
		self::assertSame(7, $overview['review_count']);
	}

	public function testRelayAuthRejectionAppearsWithItsReasonCode(): void
	{
		$service = $this->service(
			[$this->inboundRow(['action' => 'ignored_relay_auth', 'error' => 'relay_auth_failed'])],
			[$this->outboundRow(['status' => 'failed', 'error' => 'send_error'])],
		);
		$events = $service->overview()['events'];
		self::assertSame('send_error', $events[0]['reason']);
		self::assertSame('ignored_relay_auth', $events[1]['event']);
		self::assertSame('relay_auth_failed', $events[1]['reason']);
	}

	public function testFreeTextErrorsDegradeToOtherMachineCode(): void
	{
		$service = $this->service(
			[$this->inboundRow(['error' => 'Fetch failed for Anhang Kunde.pdf'])],
			[$this->outboundRow(['error' => 'send_error'])],
		);
		$events = $service->overview()['events'];
		self::assertSame('send_error', $events[0]['reason']);
		self::assertSame('other', $events[1]['reason']);
	}

	public function testDiagnosticBundleIsRedactedAndVersioned(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, mixed $default = null): mixed => $key === 'version' ? '35.0.3.2' : $default
		);
		$service = $this->service(
			[$this->inboundRow(['error' => 'Anhang geheim.pdf von Victim@Example.com'])],
			[$this->outboundRow(['error' => 'send_error'])],
			null,
			$config,
		);

		$bundle = $service->diagnosticBundle();
		$encoded = json_encode($bundle, JSON_UNESCAPED_SLASHES) ?: '';

		self::assertSame('2.10.0', $bundle['app_version']);
		self::assertSame('35.0.3.2', $bundle['nextcloud_version']);
		self::assertSame(PHP_VERSION, $bundle['php_version']);
		self::assertContains('send_error', $bundle['last_error_codes']);
		self::assertContains('other', $bundle['last_error_codes']);
		self::assertArrayHasKey('not_recorded', $bundle);
		self::assertStringNotContainsString('Victim@Example.com', $encoded);
		self::assertStringNotContainsString('geheim.pdf', $encoded);
		self::assertStringNotContainsString('Secret subject', $encoded);
		self::assertStringNotContainsString('customer@example.com', $encoded);
		// Presence booleans only - never the configured mailbox address.
		self::assertArrayHasKey('inbound_configured', $bundle['config_presence']);
	}
}
