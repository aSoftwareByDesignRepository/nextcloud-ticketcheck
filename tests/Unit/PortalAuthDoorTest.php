<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\PortalAuthController;
use OCA\Ticketcheck\Db\GuestAudit;
use OCA\Ticketcheck\Db\GuestAuditMapper;
use OCA\Ticketcheck\Db\GuestIdentity;
use OCA\Ticketcheck\Db\GuestIdentityMapper;
use OCA\Ticketcheck\Db\GuestProjectAccessMapper;
use OCA\Ticketcheck\Service\GuestAuthConfig;
use OCA\Ticketcheck\Service\GuestMailOutboxService;
use OCA\Ticketcheck\Service\GuestPortalPageService;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\PortalActorResolver;
use OCA\Ticketcheck\Service\PortalOtpService;
use OCA\Ticketcheck\Service\PortalSessionService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Security\Bruteforce\IThrottler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-24 (#24): the external-customer door (PermissionService::
 * externalCustomerAccessEnabled) gates every portal auth leg. While off:
 * send/verify/magic are uniform no-ops that mint and consume nothing,
 * resend is refused with PORTAL_ACCESS_OFF, the login page is the 403
 * unavailable page, and a config error fails closed. Revoking an existing
 * session stays allowed — the door blocks entry, not exit.
 */
class PortalAuthDoorTest extends TestCase
{
	/** @var IRequest&MockObject */
	private IRequest $request;
	/** @var PortalOtpService&MockObject */
	private PortalOtpService $otp;
	/** @var PortalSessionService&MockObject */
	private PortalSessionService $sessions;
	/** @var PortalActorResolver&MockObject */
	private PortalActorResolver $actors;
	/** @var GuestIdentityMapper&MockObject */
	private GuestIdentityMapper $identities;
	/** @var GuestMailOutboxService&MockObject */
	private GuestMailOutboxService $outbox;
	/** @var GuestAuthConfig&MockObject */
	private GuestAuthConfig $authConfig;
	/** @var GuestAuditMapper&MockObject */
	private GuestAuditMapper $audit;
	/** @var IURLGenerator&MockObject */
	private IURLGenerator $urlGenerator;
	/** @var IFactory&MockObject */
	private IFactory $l10nFactory;
	/** @var IThrottler&MockObject */
	private IThrottler $throttler;
	/** @var GuestPortalPageService&MockObject */
	private GuestPortalPageService $portalPages;
	/** @var PermissionService&MockObject */
	private PermissionService $permissions;
	private PortalAuthController $controller;

	protected function setUp(): void
	{
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->otp = $this->createMock(PortalOtpService::class);
		$this->sessions = $this->createMock(PortalSessionService::class);
		$this->actors = $this->createMock(PortalActorResolver::class);
		$this->identities = $this->createMock(GuestIdentityMapper::class);
		$this->outbox = $this->createMock(GuestMailOutboxService::class);
		$this->authConfig = $this->createMock(GuestAuthConfig::class);
		$this->audit = $this->createMock(GuestAuditMapper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->throttler = $this->createMock(IThrottler::class);
		$this->portalPages = $this->createMock(GuestPortalPageService::class);
		$this->permissions = $this->createMock(PermissionService::class);

		$this->request->method('getParam')->willReturnCallback(
			static fn (string $k, $d = null) => match ($k) {
				'email' => 'guest@example.com',
				'code' => '123456',
				default => $d,
			}
		);
		$this->request->method('getRemoteAddress')->willReturn('10.0.0.1');
		$this->request->method('getHeader')->willReturn('');
		// #37: login-unavailable renders build a safe core-login URL from the URI.
		$this->request->method('getRequestUri')
			->willReturn('/index.php/apps/ticketcheck/portal/login');

		$this->actors->method('isGuest')->willReturn(false);
		$this->actors->method('kind')->willReturn('anonymous');

		$this->identities->method('findByEmail')->willReturn($this->activeIdentity());
		$this->audit->method('log')->willReturn(new GuestAudit());

		$this->urlGenerator->method('linkToRoute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => 'link:' . $route
		);
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => 'linkabs:' . $route
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => $text
		);
		$this->l10nFactory->method('get')->willReturn($l10n);

		// Door OFF for every test in this class unless a test says otherwise.
		$this->permissions->method('externalCustomerAccessEnabled')->willReturn(false);

		$this->controller = $this->makeController();
	}

	private function makeController(): PortalAuthController
	{
		return new PortalAuthController(
			'ticketcheck',
			$this->request,
			$this->otp,
			$this->sessions,
			$this->actors,
			$this->identities,
			$this->outbox,
			$this->authConfig,
			$this->audit,
			$this->urlGenerator,
			$this->l10nFactory,
			$this->throttler,
			$this->portalPages,
			null,
			$this->permissions,
		);
	}

	private function activeIdentity(): GuestIdentity
	{
		$identity = new GuestIdentity();
		$identity->setId(42);
		$identity->setEmail('guest@example.com');
		$identity->setDisplayName('Guest');
		$identity->setStatus('active');
		$identity->setLocale('en');
		return $identity;
	}

	/**
	 * Door-on sendOtp for an unknown address, on fresh mocks: the uniform
	 * 202 shape the door-off path must be indistinguishable from.
	 *
	 * @return array{0:int,1:mixed}
	 */
	private function doorOnUnknownSendOtpShape(): array
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $k, $d = null) => $k === 'email' ? 'guest@example.com' : $d
		);
		$request->method('getRemoteAddress')->willReturn('10.0.0.1');
		$request->method('getHeader')->willReturn('');

		$otp = $this->createMock(PortalOtpService::class);
		$otp->expects(self::never())->method('issue');

		$identities = $this->createMock(GuestIdentityMapper::class);
		$identities->method('findByEmail')->willReturn(null);

		$outbox = $this->createMock(GuestMailOutboxService::class);
		$outbox->expects(self::never())->method('enqueue');

		$audit = $this->createMock(GuestAuditMapper::class);
		$audit->method('log')->willReturn(new GuestAudit());

		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('externalCustomerAccessEnabled')->willReturn(true);

		$controller = new PortalAuthController(
			'ticketcheck',
			$request,
			$otp,
			$this->sessions,
			$this->actors,
			$identities,
			$outbox,
			$this->authConfig,
			$audit,
			$this->urlGenerator,
			$this->l10nFactory,
			$this->createMock(IThrottler::class),
			$this->portalPages,
			null,
			$permissions,
		);

		$resp = $controller->sendOtp();
		return [$resp->getStatus(), $resp->getData()];
	}

	public function testSendOtpUniformNoopWhenDoorOff(): void
	{
		$this->otp->expects(self::never())->method('issue');
		$this->outbox->expects(self::never())->method('enqueue');
		$this->audit->expects(self::once())->method('log')
			->with('anonymous', 'otp_send_portal_off', null, ['email_hash' => hash('sha256', 'guest@example.com')])
			->willReturn(new GuestAudit());

		$resp = $this->controller->sendOtp();

		self::assertSame(202, $resp->getStatus());
		self::assertSame(['sent' => true], $resp->getData());

		// Identical to the door-on answer for an unknown address (no oracle).
		[$onStatus, $onData] = $this->doorOnUnknownSendOtpShape();
		self::assertSame($onStatus, $resp->getStatus());
		self::assertSame($onData, $resp->getData());
	}

	public function testVerifyOtpCorrectCodeMintsNothingWhenDoorOff(): void
	{
		$this->otp->expects(self::never())->method('verify');
		$this->sessions->expects(self::never())->method('create');
		$this->audit->expects(self::once())->method('log')
			->with('anonymous', 'otp_verify_portal_off', null, ['email_hash' => hash('sha256', 'guest@example.com')])
			->willReturn(new GuestAudit());

		// setUp supplies the (would-be correct) code 123456.
		$resp = $this->controller->verifyOtp();

		self::assertSame(401, $resp->getStatus());
		self::assertSame(
			['ok' => false, 'error' => ['code' => 'INVALID_CODE', 'message' => 'portal_code_invalid']],
			$resp->getData()
		);
	}

	public function testMagicConsumeDoesNotConsumeWhenDoorOff(): void
	{
		$this->otp->expects(self::never())->method('consumeMagic');
		$this->sessions->expects(self::never())->method('create');
		$this->throttler->expects(self::once())->method('registerAttempt')
			->with('10.0.0.1', 'tkc_otp_verify', ['action' => 'tkc_otp_verify']);

		$resp = $this->controller->magicConsume('some-magic-token');

		self::assertInstanceOf(RedirectResponse::class, $resp);
		self::assertSame('link:ticketcheck.portalAuth.login', $resp->getRedirectURL());
	}

	public function testExternalAccessFailsClosedOnConfigError(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')
			->willThrowException(new \RuntimeException('config unavailable'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('error')
			->with(
				self::stringContains('[app-access] external customer access check failed; failing closed'),
				['app' => 'ticketcheck']
			);

		$service = new PermissionService(
			$this->createMock(IUserSession::class),
			$this->createMock(IGroupManager::class),
			$config,
			$this->createMock(GuestProjectAccessMapper::class),
			$this->createMock(IDBConnection::class),
			null,
			$logger,
		);

		self::assertFalse($service->externalCustomerAccessEnabled());
	}

	public function testResendMagicBlockedWhenDoorOff(): void
	{
		$this->actors->method('currentIdentity')->willReturn($this->activeIdentity());
		$this->otp->expects(self::never())->method('issue');
		$this->outbox->expects(self::never())->method('enqueue');

		$resp = $this->controller->resendMagic();

		self::assertSame(403, $resp->getStatus());
		self::assertSame(
			['ok' => false, 'error' => ['code' => 'PORTAL_ACCESS_OFF']],
			$resp->getData()
		);
	}

	private function doorOnController(?GuestMailOutboxService $outbox = null, ?GuestAuditMapper $audit = null): PortalAuthController
	{
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('externalCustomerAccessEnabled')->willReturn(true);
		return new PortalAuthController(
			'ticketcheck',
			$this->request,
			$this->otp,
			$this->sessions,
			$this->actors,
			$this->identities,
			$outbox ?? $this->outbox,
			$this->authConfig,
			$audit ?? $this->audit,
			$this->urlGenerator,
			$this->l10nFactory,
			$this->throttler,
			$this->portalPages,
			null,
			$permissions,
		);
	}

	// ---------- PM-10 OTP hardening ----------

	public function testResendMagicOverBudgetIsANoOp(): void
	{
		$this->actors->method('currentIdentity')->willReturn($this->activeIdentity());
		$outbox = $this->createMock(GuestMailOutboxService::class);
		$outbox->method('otpResendAllowed')->willReturn(false);
		$outbox->expects(self::never())->method('enqueue');
		$this->otp->expects(self::never())->method('issue');
		$audit = $this->createMock(GuestAuditMapper::class);
		$audit->expects(self::once())->method('log')
			->with('portal:42', 'otp_resend_capped', null, [])
			->willReturn(new GuestAudit());

		$resp = $this->doorOnController($outbox, $audit)->resendMagic();

		// Uniform answer: the caller cannot tell a capped resend from a send.
		self::assertSame(202, $resp->getStatus());
		self::assertSame(['sent' => true], $resp->getData());
	}

	public function testOtpPathsNeverDrainTheOutboxSynchronously(): void
	{
		$this->actors->method('currentIdentity')->willReturn($this->activeIdentity());
		$outbox = $this->createMock(GuestMailOutboxService::class);
		$outbox->method('otpResendAllowed')->willReturn(true);
		$outbox->expects(self::never())->method('drainDue');
		$controller = $this->doorOnController($outbox);

		$controller->sendOtp();
		$controller->resendMagic();
		// The drain is registered for after the response (shutdown), never inline.
		self::addToAssertionCount(1);
	}

	public function testSignInUnavailableWhenDoorOff(): void
	{
		// The sign-in page is login() (GET); signIn() is the session list for
		// already-signed-in identities and has no door check.
		$this->otp->expects(self::never())->method('issue');
		$this->sessions->expects(self::never())->method('create');

		$resp = $this->controller->login();

		self::assertInstanceOf(TemplateResponse::class, $resp);
		self::assertSame(403, $resp->getStatus());
		self::assertSame('portal/login-unavailable', $resp->getTemplateName());
		$params = $resp->getParams();
		self::assertSame('portal_external_access_off', $params['reason'] ?? null);
		self::assertArrayNotHasKey('token', $params);
		// #37/#38: the unavailable page carries the core-login action and brand.
		self::assertSame('link:core.login.showLoginForm', $params['ncLoginUrl'] ?? null);
		self::assertSame('Nextcloud', $params['instanceName'] ?? null);
	}

	public function testHttpsRequiredUnavailableRenderAlsoCarriesLoginAction(): void
	{
		// Door open, but plain-HTTP non-loopback request → HTTPS-required
		// render of the same unavailable template (pre-existing 200 status).
		$this->request->method('getServerProtocol')->willReturn('http/1.1');

		$resp = $this->doorOnController()->login();

		self::assertInstanceOf(TemplateResponse::class, $resp);
		self::assertSame('portal/login-unavailable', $resp->getTemplateName());
		$params = $resp->getParams();
		self::assertSame('portal_login_https_required', $params['reason'] ?? null);
		self::assertSame('link:core.login.showLoginForm', $params['ncLoginUrl'] ?? null);
		self::assertSame('Nextcloud', $params['instanceName'] ?? null);
	}

	public function testRevokeSessionAllowedWhenDoorOff(): void
	{
		$this->actors->method('currentIdentity')->willReturn($this->activeIdentity());
		$this->sessions->expects(self::once())->method('revokeById')
			->with(7, 42)
			->willReturn(true);
		$this->audit->expects(self::once())->method('log')
			->with('portal:42', 'session_revoked', '7')
			->willReturn(new GuestAudit());

		$resp = $this->controller->revokeSession(7);

		self::assertInstanceOf(JSONResponse::class, $resp);
		self::assertSame(200, $resp->getStatus());
		self::assertSame(['ok' => true], $resp->getData());
	}
}
