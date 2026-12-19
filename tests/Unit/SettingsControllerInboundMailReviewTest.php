<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\SettingsController;
use OCA\Ticketcheck\Db\EscalationRuleMapper;
use OCA\Ticketcheck\Db\InboundMessage;
use OCA\Ticketcheck\Db\InboundMessageMapper;
use OCA\Ticketcheck\Service\CategoryService;
use OCA\Ticketcheck\Service\EmailHeaderSanitizer;
use OCA\Ticketcheck\Service\EmailService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\InboundMailAuthService;
use OCA\Ticketcheck\Service\InboundMailConfigService;
use OCA\Ticketcheck\Service\InboundMailDetectService;
use OCA\Ticketcheck\Service\InboundMailOAuthService;
use OCA\Ticketcheck\Service\LicenseService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\ProjectService;
use OCA\Ticketcheck\Service\SettingsSectionCatalog;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory as L10NFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SettingsControllerInboundMailReviewTest extends TestCase
{
	private IRequest $request;
	private PermissionService $permissionService;
	private IUserSession $userSession;
	/** @var array<string, string> */
	private array $store = [];
	private InboundMailConfigService $inboundMailConfig;
	private InboundMessageMapper $inboundMessageMapper;
	private bool $canManage = true;

	private function controller(): SettingsController
	{
		$this->request = $this->createMock(IRequest::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->permissionService->method('canManageSettings')->willReturnCallback(fn () => $this->canManage);
		$this->userSession = $this->createMock(IUserSession::class);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(fn (string $app, string $key, string $default = '') => $this->store[$key] ?? $default);
		$appConfig->method('setValueString')
			->willReturnCallback(function (string $app, string $key, string $value): bool {
				$this->store[$key] = $value;
				return true;
			});
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(fn (string $k, $d = '') => $k === 'secret' ? 's' : $d);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'ENC(' . $v . ')');
		$crypto->method('decrypt')->willReturnCallback(fn (string $v) => str_starts_with($v, 'ENC(') ? substr($v, 4, -1) : '');
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static function (string $k, array $p = []) {
			return $k . ($p ? ':' . json_encode($p) : '');
		});
		$this->inboundMessageMapper = $this->createMock(InboundMessageMapper::class);
		$this->inboundMailConfig = new InboundMailConfigService($appConfig, $config, $crypto, $l, $this->inboundMessageMapper);

		$l10nFactory = $this->createMock(L10NFactory::class);
		$l10nFactory->method('get')->willReturn($l);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRoute')->willReturn('/settings/inbound-mail');

		return new SettingsController(
			'ticketcheck',
			$this->request,
			$this->permissionService,
			$this->createMock(EmailService::class),
			$config,
			$url,
			$this->createMock(CategoryService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$l10nFactory,
			$this->createMock(LoggerInterface::class),
			$this->createMock(EscalationRuleMapper::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(LocaleFormatService::class),
			$this->createMock(NavigationContextService::class),
			$this->createMock(FrontEndAssetService::class),
			$this->createMock(LicenseService::class),
			new SettingsSectionCatalog(),
			$this->userSession,
			$this->inboundMailConfig,
			new InboundMailAuthService(
				$this->inboundMailConfig,
				$this->createMock(ITimeFactory::class),
				$this->createMock(LoggerInterface::class),
			),
			new InboundMailDetectService(new InboundMailAuthService(
				$this->inboundMailConfig,
				$this->createMock(ITimeFactory::class),
				$this->createMock(LoggerInterface::class),
			)),
			null,
			$this->createMock(ProjectService::class),
			null,
			null,
			null,
			null,
			null,
			null,
			null,
		);
	}

	public function testDismissIgnoredRequiresManagePermission(): void
	{
		$this->canManage = false;
		$r = $this->controller()->inboundImapDismissIgnored();
		self::assertSame(403, $r->getStatus());
		self::assertSame('', $this->store['inbound_imap_ignored_review_dismissed_at'] ?? '');
	}

	public function testDismissIgnoredStoresTimestampAndReturnsStatus(): void
	{
		$c = $this->controller();
		$this->inboundMessageMapper->method('countReviewItems')->willReturn(0);
		$r = $c->inboundImapDismissIgnored();
		self::assertSame(200, $r->getStatus());
		$data = $r->getData();
		self::assertTrue($data['success']);
		self::assertNotSame('', $this->store['inbound_imap_ignored_review_dismissed_at'] ?? '');
		self::assertSame(0, $data['status']['ignored_review_count']);
		self::assertSame($this->store['inbound_imap_ignored_review_dismissed_at'], $data['status']['ignored_review_dismissed_at']);
	}

	public function testStatusExposesIgnoredReviewCount(): void
	{
		$c = $this->controller();
		$this->inboundMessageMapper->expects(self::once())
			->method('countReviewItems')
			->with('default', self::callback(function (array $actions): bool {
				self::assertContains(InboundMessage::ACTION_IGNORED_CAP, $actions);
				self::assertContains(InboundMessage::ACTION_IGNORED_NO_TICKET, $actions);
				self::assertNotContains(InboundMessage::ACTION_TICKET_CREATED, $actions);
				self::assertNotContains(InboundMessage::ACTION_COMMENT, $actions);
				return true;
			}), self::isNull())
			->willReturn(3);
		$r = $c->inboundImapStatus();
		self::assertSame(200, $r->getStatus());
		self::assertSame(3, $r->getData()['status']['ignored_review_count']);
	}

	public function testStatusPassesDismissTimestampAsSince(): void
	{
		$this->store['inbound_imap_ignored_review_dismissed_at'] = '2026-12-09T10:00:00+00:00';
		$c = $this->controller();
		$this->inboundMessageMapper->expects(self::once())
			->method('countReviewItems')
			->with('default', self::isType('array'), self::callback(function ($since): bool {
				return $since instanceof \DateTime && $since->format('c') === '2026-12-09T10:00:00+00:00';
			}))
			->willReturn(1);
		$r = $c->inboundImapStatus();
		self::assertSame(200, $r->getStatus());
		self::assertSame(1, $r->getData()['status']['ignored_review_count']);
	}

	public function testReviewPageRequiresManagePermission(): void
	{
		$this->canManage = false;
		$r = $this->controller()->inboundMailReview();
		self::assertSame(403, $r->getStatus());
	}

	public function testDismissIgnoredRequiresInboundMailReady(): void
	{
		$c = $this->controller();
		$prop = new \ReflectionProperty(SettingsController::class, 'inboundMailDetect');
		$prop->setValue($c, null);
		$r = $c->inboundImapDismissIgnored();
		self::assertSame(500, $r->getStatus());
		self::assertSame('', $this->store['inbound_imap_ignored_review_dismissed_at'] ?? '');
	}

	public function testReviewPageClampsOffsetBeyondLastPage(): void
	{
		$c = $this->controller();
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $k, $d = null) => match ($k) {
				'offset' => 9999,
				'limit' => 50,
				default => $d,
			}
		);
		$this->inboundMessageMapper->method('countReviewItems')->willReturn(51);
		// 51 rows at limit 50: page starts are 0 and 50 — offset 9999 must
		// clamp to the last page start (50), never query beyond the total.
		$this->inboundMessageMapper->expects(self::once())
			->method('findReviewItems')
			->with('default', self::isType('array'), 50, 50)
			->willReturn([]);
		$r = $c->inboundMailReview();
		$params = $r->getParams();
		self::assertSame(50, $params['reviewOffset'] ?? null);
		self::assertSame(51, $params['reviewTotal'] ?? null);
	}

	public function testReviewPageRendersErrorStateWhenQueryFails(): void
	{
		$c = $this->controller();
		$this->inboundMessageMapper->method('findReviewItems')
			->willThrowException(new \RuntimeException('boom'));
		$r = $c->inboundMailReview();
		self::assertSame(500, $r->getStatus());
		$params = $r->getParams();
		self::assertSame('inbound_review_error', $params['reviewError'] ?? null);
		// Summary params are always supplied so the template head renders
		// mailbox address / last check without undefined-index warnings.
		self::assertArrayHasKey('reviewMailboxAddress', $params);
		self::assertArrayHasKey('reviewLastSyncAt', $params);
	}

	public function testEveryReviewActionHasAnExplicitLabelArm(): void
	{
		$c = $this->controller();
		$method = new \ReflectionMethod(SettingsController::class, 'inboundReviewActionLabel');
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $k) => $k);

		self::assertSame('inbound_review_reason_relay_auth', $method->invoke($c, $l, InboundMessage::ACTION_IGNORED_RELAY_AUTH));
		// Roster equality (persona-config gate rule 3): every action in the
		// review set resolves a named label, never the default fallback.
		foreach (InboundMailConfigService::reviewActions() as $action) {
			self::assertNotSame('inbound_review_reason_unknown', $method->invoke($c, $l, $action), $action);
		}
	}

	public function testReviewPageCarriesClaimedCustomerAndReason(): void
	{
		$c = $this->controller();
		$row = new InboundMessage();
		$row->setId(1);
		$row->setReceivedAt(new \DateTime());
		$row->setFromAddr('form@relay.tld');
		$row->setCustomerAddr('visitor@example.com');
		$row->setSubject('relayed');
		$row->setAction(InboundMessage::ACTION_IGNORED_RELAY_AUTH);
		$row->setError('token_mismatch');
		$this->inboundMessageMapper->method('countReviewItems')->willReturn(1);
		$this->inboundMessageMapper->method('findReviewItems')->willReturn([$row]);

		$r = $c->inboundMailReview();
		$items = $r->getParams()['reviewItems'] ?? [];
		self::assertCount(1, $items);
		self::assertSame('form@relay.tld', $items[0]['from_addr']);
		self::assertSame('visitor@example.com', $items[0]['customer_addr']);
		self::assertSame('token_mismatch', $items[0]['error']);
		self::assertSame('inbound_review_reason_relay_auth', $items[0]['action_label']);
	}

	/**
	 * Render the real review template (no Nextcloud kernel) with a hostile
	 * claimed-customer value: the stored-XSS vector from an attacker-chosen
	 * Reply-To must come out escaped (NN-14).
	 *
	 * @param list<array<string, mixed>> $items
	 */
	private function renderReviewTemplate(array $items): string
	{
		require_once __DIR__ . '/Support/template_stubs.php';
		$l = new class {
			/** @param array<int|string, mixed> $parameters */
			public function t(string $text, array $parameters = []): string
			{
				$out = $text;
				foreach ($parameters as $i => $value) {
					$out = str_replace('%' . ($i + 1) . '$s', (string)$value, $out);
				}
				return $out;
			}
		};
		$_ = [
			'pageId' => 'settings',
			'pageTitle' => 'Inbound mail review',
			'pageHelp' => '',
			'navigation' => [],
			'urls' => [],
			'reviewItems' => $items,
			'reviewTotal' => count($items),
			'reviewLimit' => 50,
			'reviewOffset' => 0,
			'reviewHasPrev' => false,
			'reviewHasNext' => false,
			'reviewBackUrl' => '/back',
			'reviewError' => '',
			'reviewMailboxAddress' => 'support@example.com',
			'reviewLastSyncAt' => '',
		];
		ob_start();
		try {
			include dirname(__DIR__, 2) . '/templates/inbound-mail-review.php';
		} finally {
			$html = (string)ob_get_clean();
		}
		return $html;
	}

	public function testReviewTemplateEscapesClaimedCustomer(): void
	{
		$html = $this->renderReviewTemplate([[
			'id' => 1,
			'received_at' => '2026-12-18 10:00:00',
			'from_addr' => 'form@relay.tld',
			'customer_addr' => '<img src=x onerror=alert(1)>',
			'subject' => 'hello',
			'action' => InboundMessage::ACTION_IGNORED_RELAY_AUTH,
			'action_label' => 'Relay authentication failed',
			'error' => 'token_mismatch',
		]]);
		self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
		self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
		// The column only exists when a claimed customer is present.
		self::assertStringContainsString('<th scope="col">inbound_review_claimed_customer</th>', $html);
	}

	public function testReviewTemplateOmitsClaimedCustomerColumnWithoutClaims(): void
	{
		$html = $this->renderReviewTemplate([[
			'id' => 2,
			'received_at' => '2026-12-18 10:00:00',
			'from_addr' => 'sender@example.com',
			'customer_addr' => '',
			'subject' => 'ordinary',
			'action' => InboundMessage::ACTION_IGNORED_CAP,
			'action_label' => 'Blocked by safety limit',
			'error' => '',
		]]);
		self::assertStringNotContainsString('inbound_review_claimed_customer', $html);
	}
}
