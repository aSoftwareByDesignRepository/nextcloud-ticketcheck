<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Db\Comment;
use OCA\Ticketcheck\Db\HelpdeskCustomerMapper;
use OCA\Ticketcheck\Db\HelpdeskProjectMapper;
use OCA\Ticketcheck\Db\InboundMessage;
use OCA\Ticketcheck\Db\InboundMessageMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Service\InboundEmailService;
use OCA\Ticketcheck\Service\InboundMailConfigService;
use OCA\Ticketcheck\Service\ReplyTokenService;
use OCA\Ticketcheck\Service\TicketService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\L10N\IFactory as L10NFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * End-to-end pipeline through the mocked dedupe mapper: claim semantics,
 * the action state machine, caps, routing, and terminal outcomes.
 */
class InboundEmailServicePipelineTest extends TestCase
{
	/** @var array<string, string> */
	private array $store = [];
	private TicketService $ticketService;
	private InboundMessageMapper $inboundMapper;
	private HelpdeskProjectMapper $projectMapper;
	private HelpdeskCustomerMapper $customerMapper;
	private LoggerInterface $logger;
	/** @var list<array{0: string, 1: array<string, mixed>}> */
	private array $logRecords = [];
	private InboundEmailService $service;
	private ?string $finishedAction = null;
	private ?string $finishedError = null;
	private ?InboundMessage $claimedRow = null;
	private array $senderCapArgs = [];
	private int $senderCreates = 0;
	private int $globalCreates = 0;
	private int $relayCreates = 0;

	protected function setUp(): void
	{
		parent::setUp();
		$this->store = ['inbound_imap_address' => 'support@example.com'];
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')
			->willReturnCallback(fn (string $app, string $key, string $default = '') => $this->store[$key] ?? $default);
		$appConfig->method('setValueString')
			->willReturnCallback(function (string $app, string $key, string $value): bool {
				$this->store[$key] = $value;
				return true;
			});
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(fn (string $k, $d = '') => $k === 'secret' ? 'test-secret' : $d);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'ENC(' . $v . ')');
		$crypto->method('decrypt')->willReturnCallback(fn (string $v) => str_starts_with($v, 'ENC(') ? substr($v, 4, -1) : '');
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $k) => $k);
		$mailboxConfig = new InboundMailConfigService($appConfig, $config, $crypto, $l);

		$this->ticketService = $this->createMock(TicketService::class);
		$this->projectMapper = $this->createMock(HelpdeskProjectMapper::class);
		$this->inboundMapper = $this->createMock(InboundMessageMapper::class);
		$this->inboundMapper->method('claim')
			->willReturnCallback(function (InboundMessage $row) {
				$this->claimedRow = $row;
				$this->claimedHashes[] = $row->getMsgHash();
				return ['row' => $row, 'status' => 'claimed'];
			});
		$this->inboundMapper->method('finish')
			->willReturnCallback(function (InboundMessage $row, string $action, ?int $ticketId = null, ?int $commentId = null, ?string $error = null) {
				$this->finishedAction = $action;
				$this->finishedError = $error;
				return $row;
			});
		$this->inboundMapper->method('countTicketCreationsBySender')
			->willReturnCallback(function (string $addr) {
				$this->senderCapArgs[] = $addr;
				return $this->senderCreates;
			});
		$this->inboundMapper->method('countTicketCreationsSince')
			->willReturnCallback(fn () => $this->globalCreates);
		$this->inboundMapper->method('countTicketCreationsByRelay')
			->willReturnCallback(fn () => $this->relayCreates);
		$l10nFactory = $this->createMock(L10NFactory::class);
		$l10nFactory->method('get')->willReturn($l);

		$this->service = new InboundEmailService(
			$this->ticketService,
			$this->logger = $this->createMock(LoggerInterface::class),
			$mailboxConfig,
			$this->inboundMapper,
			new ReplyTokenService($config),
			$this->customerMapper = $this->createMock(HelpdeskCustomerMapper::class),
			$this->projectMapper,
			$l10nFactory,
		);
		$this->logger->method('info')->willReturnCallback(function (string $message, array $context = []): void {
			$this->logRecords[] = [$message, $context];
		});
	}

	private function msg(array $overrides = []): array
	{
		return array_merge([
			'from' => 'customer@example.com',
			'fromName' => 'Customer',
			'to' => ['support@example.com'],
			'cc' => [],
			'subject' => 'Need help',
			'text' => 'Please help me with this.',
			'html' => '',
			'messageId' => '<m' . bin2hex(random_bytes(6)) . '@x>',
		], $overrides);
	}

	// ---------- create path ----------

	public function testCreatesTicketForUnknownSender(): void
	{
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) =>
				$d['customer_email'] === 'customer@example.com'
				&& $d['project_id'] === null
				&& $d['sender_unverified'] === true
				&& str_contains($d['description'], 'Please help me')
			))
			->willReturn($ticket);

		$r = $this->service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
		self::assertSame(55, $r['ticket_id']);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $this->finishedAction);
	}

	public function testUnverifiedSenderNeverBindsStoredCustomer(): void
	{
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === null && $d['sender_unverified'] === true))
			->willReturn($ticket);

		$r = $this->service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);

		$unverifiedLogs = array_values(array_filter(
			$this->logRecords,
			static fn (array $rec): bool => ($rec[1]['action'] ?? '') === 'sender_unverified'
		));
		self::assertCount(1, $unverifiedLogs, 'one structured marker line for an unverified create');
		self::assertSame(55, $unverifiedLogs[0][1]['ticket_id']);
		self::assertStringNotContainsString('customer@example.com', (string)json_encode($unverifiedLogs[0][1]));
	}

	public function testScopedDmarcPassBindsStoredCustomer(): void
	{
		$this->store['inbound_imap_relay_authserv'] = 'mx.example.com';
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === 77 && $d['sender_unverified'] === false))
			->willReturn($ticket);

		$this->service->processInboundMessage($this->msg([
			'rawHeader' => "From: customer@example.com\r\n"
				. "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), 'imap', 10, 1);
	}

	public function testWebhookChannelWithoutProofIsUnverified(): void
	{
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === null && $d['sender_unverified'] === true))
			->willReturn($ticket);

		$this->service->processInboundMessage($this->msg(), 'webhook', 0, 0);
	}

	public function testWebhookChannelWithScopedDmarcBinds(): void
	{
		$this->store['inbound_imap_relay_authserv'] = 'mx.example.com';
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === 77 && $d['sender_unverified'] === false))
			->willReturn($ticket);

		$this->service->processInboundMessage($this->msg([
			'rawHeader' => "From: customer@example.com\r\n"
				. "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), 'webhook', 0, 0);
	}

	public function testWebhookWithoutRawFromHeaderNeverBindsEvenWithDmarc(): void
	{
		// The headers blob carries a pass but no From line: "single From
		// addr-spec equals the effective sender" cannot be proven → no bind.
		$this->store['inbound_imap_relay_authserv'] = 'mx.example.com';
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === null && $d['sender_unverified'] === true))
			->willReturn($ticket);

		$this->service->processInboundMessage($this->msg([
			'rawHeader' => "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), 'webhook', 0, 0);
	}

	public function testWebhookHeaderFromDisagreeingWithPayloadNeverBinds(): void
	{
		$this->store['inbound_imap_relay_authserv'] = 'mx.example.com';
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === null && $d['sender_unverified'] === true))
			->willReturn($ticket);

		// Payload says customer@; the relayed headers evaluate attacker@.
		$this->service->processInboundMessage($this->msg([
			'rawHeader' => "From: attacker@example.com\r\n"
				. "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), 'webhook', 0, 0);
	}

	public function testAmbiguousFromHeaderNeverBinds(): void
	{
		$this->store['inbound_imap_relay_authserv'] = 'mx.example.com';
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === null && $d['sender_unverified'] === true))
			->willReturn($ticket);

		// Two From headers: the MTA evaluates one, a loose parser another.
		$this->service->processInboundMessage($this->msg([
			'rawHeader' => "From: customer@example.com\r\n"
				. "From: victim@example.com\r\n"
				. "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), 'imap', 10, 1);
	}

	public function testFromHeaderDisagreeingWithParsedSenderNeverBinds(): void
	{
		$this->store['inbound_imap_relay_authserv'] = 'mx.example.com';
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_id'] === null && $d['sender_unverified'] === true))
			->willReturn($ticket);

		// The pipeline parsed a different mailbox than the raw From header.
		$this->service->processInboundMessage($this->msg([
			'rawHeader' => "From: attacker@example.com\r\n"
				. "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), 'imap', 10, 1);
	}

	public function testReviewPolicyQuarantinesUnverifiedSender(): void
	{
		$this->store['inbound_imap_verify_policy'] = 'review';
		$this->ticketService->expects(self::never())->method('createTicketFromEmail');

		$r = $this->service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED, $r['action']);
		self::assertSame(InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED, $this->finishedAction);
		self::assertSame('sender_unverified', $this->finishedError);
	}

	public function testReviewPolicyLetsVerifiedSenderThrough(): void
	{
		$this->store['inbound_imap_verify_policy'] = 'review';
		$this->store['inbound_imap_relay_authserv'] = 'mx.example.com';
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())->method('createTicketFromEmail')->willReturn($ticket);

		$r = $this->service->processInboundMessage($this->msg([
			'rawHeader' => "From: customer@example.com\r\n"
				. "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
	}

	public function testUnknownSenderIgnorePolicy(): void
	{
		$this->store['inbound_imap_unknown_sender_policy'] = 'ignore';
		$this->ticketService->expects(self::never())->method('createTicketFromEmail');
		$r = $this->service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_POLICY, $r['action']);
	}

	public function testAutomatedMailIgnored(): void
	{
		$this->ticketService->expects(self::never())->method('createTicketFromEmail');
		$r = $this->service->processInboundMessage($this->msg([
			'from' => 'mailer-daemon@example.com',
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_AUTO, $r['action']);
	}

	public function testEmptyBodyIgnored(): void
	{
		$r = $this->service->processInboundMessage($this->msg(['text' => '', 'html' => '']), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_EMPTY, $r['action']);
	}

	public function testInvalidSenderIgnored(): void
	{
		$r = $this->service->processInboundMessage($this->msg(['from' => 'not-an-email']), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_EMPTY, $r['action']);
	}

	public function testSenderCapIgnored(): void
	{
		$this->senderCreates = 99;
		$r = $this->service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_CAP, $r['action']);
		self::assertSame(InboundMessage::ACTION_IGNORED_CAP, $this->finishedAction);
	}

	public function testGlobalCapIgnored(): void
	{
		$this->globalCreates = 999;
		$r = $this->service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_CAP, $r['action']);
	}

	// ---------- routing ----------

	public function testRoutingPlusTagToProject(): void
	{
		$this->store['inbound_imap_routing_json'] = json_encode([
			'billing' => ['project_id' => 7, 'category' => 'finance'],
		]);
		$project = $this->createMock(\OCA\Ticketcheck\Db\HelpdeskProject::class);
		$this->projectMapper->method('find')->willReturn($project);
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['project_id'] === 7 && $d['category'] === 'finance'))
			->willReturn($ticket);

		$r = $this->service->processInboundMessage($this->msg([
			'to' => ['support+billing@example.com'],
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
	}

	public function testRoutingToMissingProjectFallsBack(): void
	{
		$this->store['inbound_imap_routing_json'] = json_encode([
			'gone' => ['project_id' => 999, 'category' => 'x'],
		]);
		$this->projectMapper->method('find')->willThrowException(new \RuntimeException('not found'));
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['project_id'] === null && $d['category'] === Ticket::CATEGORY_GENERAL))
			->willReturn($ticket);

		$r = $this->service->processInboundMessage($this->msg([
			'to' => ['support+gone@example.com'],
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
	}

	// ---------- reply path ----------

	public function testTokenizedReplyCreatesComment(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(fn (string $k, $d = '') => $k === 'secret' ? 'test-secret' : $d);
		$token = (new ReplyTokenService($config))->token(42, 'customer@example.com');

		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$comment = new Comment();
		$comment->setId(9);
		$this->ticketService->method('getActiveTicket')->with(42)->willReturn($ticket);
		$this->ticketService->expects(self::once())->method('addCommentFromEmail')->willReturn($comment);

		$r = $this->service->processInboundMessage($this->msg([
			'to' => ["support+42-{$token}@example.com"],
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_COMMENT, $r['action']);
		self::assertSame(9, $r['comment_id']);
	}

	public function testReplyToMissingTicketIgnored(): void
	{
		$this->ticketService->method('getActiveTicket')->willThrowException(new \RuntimeException('gone'));
		$r = $this->service->processInboundMessage($this->msg([
			'to' => ['support+77@example.com'],
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_NO_TICKET, $r['action']);
	}

	public function testSubjectFallbackReply(): void
	{
		$ticket = new Ticket();
		$ticket->setId(33);
		$ticket->setCustomerEmail('customer@example.com');
		$comment = new Comment();
		$comment->setId(1);
		$this->ticketService->method('getActiveTicket')->with(33)->willReturn($ticket);
		$this->ticketService->expects(self::once())->method('addCommentFromEmail')->willReturn($comment);

		$r = $this->service->processInboundMessage($this->msg([
			'subject' => 'Re: ticket #33 update',
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_COMMENT, $r['action']);
	}

	public function testSubjectFallbackDisabledWhenTokenRequired(): void
	{
		$this->store['inbound_imap_require_reply_token'] = 'yes';
		$this->ticketService->expects(self::never())->method('getActiveTicket');
		// No address target + token required + only a #subject → create path.
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->method('createTicketFromEmail')->willReturn($ticket);
		$r = $this->service->processInboundMessage($this->msg([
			'subject' => 'Re: ticket #33 update',
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
	}

	// ---------- thread fallback (NH-04) ----------

	private function ticketToken(int $ticketId, string $customerEmail): string
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(fn (string $k, $d = '') => $k === 'secret' ? 'test-secret' : $d);
		return (new ReplyTokenService($config))->token($ticketId, $customerEmail);
	}

	public function testThreadReferenceReplyCreatesComment(): void
	{
		$token = $this->ticketToken(42, 'customer@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$comment = new Comment();
		$comment->setId(9);
		$this->ticketService->method('getActiveTicket')->with(42)->willReturn($ticket);
		$this->ticketService->expects(self::once())->method('addCommentFromEmail')->willReturn($comment);

		// Gateway-mangled recipient (no +tag) but intact threading headers.
		$r = $this->service->processInboundMessage($this->msg([
			'rawHeader' => "In-Reply-To: <tc.ticket.42-{$token}@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_COMMENT, $r['action']);
		self::assertSame(42, $r['ticket_id']);
	}

	public function testThreadUniqueSuffixMessageIdMatches(): void
	{
		$token = $this->ticketToken(42, 'customer@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$comment = new Comment();
		$comment->setId(9);
		$this->ticketService->method('getActiveTicket')->willReturn($ticket);
		$this->ticketService->expects(self::once())->method('addCommentFromEmail')->willReturn($comment);

		$r = $this->service->processInboundMessage($this->msg([
			'rawHeader' => "References: <tc.ticket.42-{$token}@example.com>\r\n"
				. "In-Reply-To: <tc.ticket.42-{$token}.a1b2c3d4@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_COMMENT, $r['action']);
	}

	public function testForgedThreadReferenceIsBadToken(): void
	{
		// Anyone can write In-Reply-To — the token must verify against the
		// ACTIVE ticket's customer before a comment is even attempted.
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$this->ticketService->method('getActiveTicket')->willReturn($ticket);
		$this->ticketService->expects(self::never())->method('addCommentFromEmail');

		$r = $this->service->processInboundMessage($this->msg([
			'rawHeader' => "In-Reply-To: <tc.ticket.42-deadbeef00@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_BAD_TOKEN, $r['action']);
		self::assertSame(InboundMessage::ACTION_IGNORED_BAD_TOKEN, $this->finishedAction);
	}

	public function testThreadReferenceWrongSenderUnauthorized(): void
	{
		// Valid token for the ticket's customer — but From is someone else
		// (e.g. forwarded notification answered by a third party).
		$token = $this->ticketToken(42, 'customer@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$this->ticketService->method('getActiveTicket')->willReturn($ticket);
		$this->ticketService->expects(self::never())->method('addCommentFromEmail');

		$r = $this->service->processInboundMessage($this->msg([
			'from' => 'stranger@example.com',
			'rawHeader' => "In-Reply-To: <tc.ticket.42-{$token}@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_UNAUTHORIZED, $r['action']);
	}

	public function testThreadReferenceBeatsSubjectFallback(): void
	{
		// Subject says #99 (mangled/forwarded) but threading says 42 —
		// the token-bound reference is the stronger signal.
		$token = $this->ticketToken(42, 'customer@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$comment = new Comment();
		$comment->setId(1);
		$this->ticketService->method('getActiveTicket')->with(42)->willReturn($ticket);
		$this->ticketService->expects(self::once())->method('addCommentFromEmail')->willReturn($comment);

		$r = $this->service->processInboundMessage($this->msg([
			'subject' => 'Re: ticket #99 update',
			'rawHeader' => "In-Reply-To: <tc.ticket.42-{$token}@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_COMMENT, $r['action']);
		self::assertSame(42, $r['ticket_id']);
	}

	public function testThreadReferenceWorksWhenTokenRequired(): void
	{
		// require_reply_token disables the From-only subject fallback but
		// NOT the token-bound thread anchor — it carries the token itself.
		$this->store['inbound_imap_require_reply_token'] = 'yes';
		$token = $this->ticketToken(42, 'customer@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$comment = new Comment();
		$comment->setId(2);
		$this->ticketService->method('getActiveTicket')->with(42)->willReturn($ticket);
		$this->ticketService->expects(self::once())->method('addCommentFromEmail')->willReturn($comment);

		$r = $this->service->processInboundMessage($this->msg([
			'rawHeader' => "In-Reply-To: <tc.ticket.42-{$token}@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_COMMENT, $r['action']);
	}

	public function testWebhookInReplyToFieldSynthesized(): void
	{
		// Mailgun-style dedicated field (not inside the headers blob) must
		// route the same as a parsed header line.
		$token = $this->ticketToken(42, 'customer@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('customer@example.com');
		$comment = new Comment();
		$comment->setId(3);
		$this->ticketService->method('getActiveTicket')->willReturn($ticket);
		$this->ticketService->expects(self::once())->method('addCommentFromEmail')->willReturn($comment);

		$r = $this->service->processWebhook([
			'from' => 'customer@example.com',
			'to' => 'support@example.com',
			'subject' => 'Re: your ticket',
			'text' => 'Replying via webhook channel.',
			'in-reply-to' => "garbage <tc.ticket.42-{$token}@example.com> more",
		]);
		self::assertTrue($r['success']);
		self::assertSame(42, $r['ticket_id']);
	}

	public function testWebhookThreadFieldCannotInjectOtherHeaders(): void
	{
		// Free text in the threading field must not become header lines —
		// an "Auto-Submitted" smuggle attempt is reduced to msg-id atoms.
		$this->ticketService->expects(self::once())->method('createTicketFromEmail')
			->willReturnCallback(function () {
				$t = new Ticket();
				$t->setId(5);
				return $t;
			});
		$r = $this->service->processWebhook([
			'from' => 'customer@example.com',
			'to' => 'support@example.com',
			'subject' => 'Hello',
			'text' => 'Real body.',
			'in-reply-to' => "<x@y>\r\nAuto-Submitted: auto-generated",
		]);
		// If the injection worked, isAutomated would classify ignored_auto;
		// instead the mail is processed normally as a new ticket.
		self::assertTrue($r['success']);
		self::assertSame(5, $r['ticket_id']);
	}

	// ---------- trusted relay / effective sender (issue #36) ----------

	private const RELAY = 'form@relay.tld';
	private const RELAY_TOKEN = 'token_aaaaaaaaaaaa';
	/** @var list<string> */
	private array $claimedHashes = [];

	private function enableRelay(bool $dmarc = false, string $token = self::RELAY_TOKEN): void
	{
		$this->store['inbound_imap_trusted_relays_json'] = (string)json_encode([
			['address' => self::RELAY, 'token_enc' => $token !== '' ? 'ENC(' . $token . ')' : '', 'dmarc' => $dmarc],
		]);
	}

	private function relayMsg(array $overrides = []): array
	{
		return $this->msg(array_merge([
			'from' => self::RELAY,
			'fromName' => 'Contact form',
			'replyTo' => 'visitor@example.com',
			'replyToName' => 'Visitor Name',
			'rawHeader' => 'X-Ticketcheck-Relay-Token: ' . self::RELAY_TOKEN . "\r\n",
		], $overrides));
	}

	public function testRelayMailCreatesTicketForVisitorNotRelay(): void
	{
		$this->enableRelay();
		$customer = new \OCA\Ticketcheck\Db\HelpdeskCustomer();
		$customer->setId(77);
		$this->customerMapper->method('findByEmail')->willReturn($customer);
		$ticket = new Ticket();
		$ticket->setId(55);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_email'] === 'visitor@example.com'
				&& $d['customer_name'] === 'Visitor Name'
				&& $d['customer_id'] === null
				// Effects ledger: the dedupe hash travels with the side effect.
				&& $d['inbound_msg_hash'] === $this->claimedRow?->getMsgHash()))
			->willReturn($ticket);

		$r = $this->service->processInboundMessage($this->relayMsg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
		self::assertSame(self::RELAY, $this->claimedRow->getFromAddr(), 'transport From kept for forensics');
		self::assertSame('visitor@example.com', $this->claimedRow->getCustomerAddr());
	}

	public function testRelayEmptyDisplayNameFallsBackToVisitorEmail(): void
	{
		$this->enableRelay();
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_name'] === 'visitor@example.com'))
			->willReturn($ticket);

		$this->service->processInboundMessage($this->relayMsg(['replyToName' => '']), 'imap', 10, 1);
	}

	public function testRelayTrustFailureIsReviewItemNotTicket(): void
	{
		$this->enableRelay();
		$this->ticketService->expects(self::never())->method('createTicketFromEmail');

		$r = $this->service->processInboundMessage(
			$this->relayMsg(['rawHeader' => "X-Ticketcheck-Relay-Token: wrong_token_value_1\r\n"]),
			'imap',
			10,
			1
		);
		self::assertSame(InboundMessage::ACTION_IGNORED_RELAY_AUTH, $r['action']);
		self::assertSame(InboundMessage::ACTION_IGNORED_RELAY_AUTH, $this->finishedAction);
		self::assertSame('token_mismatch', $this->finishedError);
		self::assertSame(self::RELAY, $this->claimedRow->getFromAddr());
		self::assertNull($this->claimedRow->getCustomerAddr());
	}

	public function testRelayAuthFailStaysUnseen(): void
	{
		self::assertNotContains(InboundMessage::ACTION_IGNORED_RELAY_AUTH, \OCA\Ticketcheck\Service\InboundMailSyncService::seenActions());
	}

	public function testSenderUnverifiedStaysUnseen(): void
	{
		self::assertNotContains(InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED, \OCA\Ticketcheck\Service\InboundMailSyncService::seenActions());
	}

	public function testRelayDedupeHashBindsEffectiveSender(): void
	{
		$this->enableRelay();
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->method('createTicketFromEmail')->willReturn($ticket);

		$sharedMid = '<shared@relay.tld>';
		$this->service->processInboundMessage($this->relayMsg(['messageId' => $sharedMid]), 'imap', 1, 1);
		$this->service->processInboundMessage($this->relayMsg([
			'messageId' => $sharedMid,
			'replyTo' => 'other-visitor@example.com',
		]), 'imap', 2, 1);

		self::assertCount(2, $this->claimedHashes);
		self::assertNotSame($this->claimedHashes[0], $this->claimedHashes[1], 'same Message-ID, different claimed customer → distinct dedupe space');
	}

	public function testRelayCapsUseEffectiveSenderAndRelayCompanion(): void
	{
		$this->enableRelay();
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->method('createTicketFromEmail')->willReturn($ticket);

		// Effective-sender cap counts the visitor, never the relay.
		$this->senderCreates = 5;
		$r = $this->service->processInboundMessage($this->relayMsg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_CAP, $r['action']);
		self::assertSame('sender_cap', $this->finishedError);
		self::assertContains('visitor@example.com', $this->senderCapArgs);
		self::assertNotContains(self::RELAY, $this->senderCapArgs);

		// Relay companion cap binds independently of the claimed address.
		$this->senderCreates = 0;
		$this->relayCreates = InboundEmailService::MAX_CREATE_PER_RELAY_PER_DAY;
		$r = $this->service->processInboundMessage($this->relayMsg(), 'imap', 11, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_CAP, $r['action']);
		self::assertSame('relay_cap', $this->finishedError);
	}

	public function testRelayCapDoesNotApplyToOrdinaryMail(): void
	{
		$this->relayCreates = 999;
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->expects(self::once())->method('createTicketFromEmail')->willReturn($ticket);
		$r = $this->service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
	}

	public function testRelayedCommentAuthoredAsVisitor(): void
	{
		$this->enableRelay();
		$token = $this->ticketToken(42, 'visitor@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('visitor@example.com');
		$comment = new Comment();
		$comment->setId(9);
		$this->ticketService->method('getActiveTicket')->with(42)->willReturn($ticket);
		$this->ticketService->expects(self::once())
			->method('addCommentFromEmail')
			->with(42, self::anything(), 'visitor@example.com', 'Visitor Name',
				self::callback(fn (string $h) => $h === $this->claimedRow?->getMsgHash()))
			->willReturn($comment);

		$r = $this->service->processInboundMessage($this->relayMsg([
			'rawHeader' => 'X-Ticketcheck-Relay-Token: ' . self::RELAY_TOKEN . "\r\n"
				. "In-Reply-To: <tc.ticket.42-{$token}@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_COMMENT, $r['action']);
	}

	public function testRelayedCommentFromOtherAddressUnauthorized(): void
	{
		$this->enableRelay();
		$token = $this->ticketToken(42, 'someone-else@example.com');
		$ticket = new Ticket();
		$ticket->setId(42);
		$ticket->setCustomerEmail('someone-else@example.com');
		$this->ticketService->method('getActiveTicket')->willReturn($ticket);
		$this->ticketService->expects(self::never())->method('addCommentFromEmail');

		$r = $this->service->processInboundMessage($this->relayMsg([
			'rawHeader' => 'X-Ticketcheck-Relay-Token: ' . self::RELAY_TOKEN . "\r\n"
				. "In-Reply-To: <tc.ticket.42-{$token}@example.com>\r\n",
		]), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_UNAUTHORIZED, $r['action']);
	}

	public function testRelayReplyToOwnInboundAddressIsAutoIgnored(): void
	{
		$this->enableRelay();
		$r = $this->service->processInboundMessage(
			$this->relayMsg(['replyTo' => 'support@example.com']),
			'imap',
			10,
			1
		);
		self::assertSame(InboundMessage::ACTION_IGNORED_AUTO, $r['action']);
	}

	public function testWebhookIgnoresReplyToField(): void
	{
		// Same address is a trusted relay for IMAP; the webhook channel must
		// never resolve it (different trust model, NN-08).
		$this->enableRelay();
		$ticket = new Ticket();
		$ticket->setId(1);
		$this->ticketService->expects(self::once())
			->method('createTicketFromEmail')
			->with(self::callback(fn (array $d) => $d['customer_email'] === self::RELAY))
			->willReturn($ticket);

		$r = $this->service->processWebhook([
			'from' => self::RELAY,
			'reply_to' => 'victim@example.com',
			'Reply-To' => 'victim@example.com',
			'to' => 'support@example.com',
			'subject' => 'Hello',
			'text' => 'Webhook body.',
		]);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $this->finishedAction, 'webhook must process normally');
		self::assertTrue($r['success']);
	}

	public function testRelayAppliedIsLoggedWithoutSensitiveValues(): void
	{
		$this->enableRelay();
		$ticket = new Ticket();
		$ticket->setId(9);
		$this->ticketService->method('createTicketFromEmail')->willReturn($ticket);

		$this->service->processInboundMessage($this->relayMsg(), 'imap', 10, 1);

		$relayLogs = array_values(array_filter(
			$this->logRecords,
			static fn (array $r): bool => ($r[1]['action'] ?? '') === 'relay_applied',
		));
		self::assertCount(1, $relayLogs);
		self::assertSame(self::RELAY, $relayLogs[0][1]['relay']);
		self::assertSame(9, $relayLogs[0][1]['ticket_id']);
		$flat = (string)json_encode($this->logRecords);
		self::assertStringNotContainsString(self::RELAY_TOKEN, $flat);
		self::assertStringNotContainsString('visitor@example.com', $flat);
	}

	// ---------- dedupe / claim semantics ----------

	public function testDuplicateTerminalRowReturnsStoredResult(): void
	{
		$existing = new InboundMessage();
		$existing->setAction(InboundMessage::ACTION_TICKET_CREATED);
		$existing->setTicketId(88);
		$this->inboundMapper = $this->createMock(InboundMessageMapper::class);
		$this->inboundMapper->method('claim')
			->willReturn(['row' => $existing, 'status' => 'duplicate']);
		$service = $this->rebuildService();

		$r = $service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertTrue($r['duplicate']);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $r['action']);
		self::assertSame(88, $r['ticket_id']);
	}

	public function testDuplicateActiveProcessingRowIsRetryable(): void
	{
		$existing = new InboundMessage();
		$existing->setAction(InboundMessage::ACTION_PROCESSING);
		$this->inboundMapper = $this->createMock(InboundMessageMapper::class);
		$this->inboundMapper->method('claim')
			->willReturn(['row' => $existing, 'status' => 'duplicate']);
		$service = $this->rebuildService();

		$r = $service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_ERROR_RETRYABLE, $r['action']);
		self::assertArrayNotHasKey('duplicate', $r);
	}

	public function testDuplicateRetryableRowIsRetryableNotSuccess(): void
	{
		// A redelivery hitting an error_retryable row must NOT report
		// success — that would kill the provider retry AND never reprocess.
		$existing = new InboundMessage();
		$existing->setAction(InboundMessage::ACTION_ERROR_RETRYABLE);
		$this->inboundMapper = $this->createMock(InboundMessageMapper::class);
		$this->inboundMapper->method('claim')
			->willReturn(['row' => $existing, 'status' => 'duplicate']);
		$service = $this->rebuildService();

		$r = $service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_ERROR_RETRYABLE, $r['action']);
		self::assertArrayNotHasKey('duplicate', $r);
	}

	public function testAttemptsExceededPoisonsOut(): void
	{
		$existing = new InboundMessage();
		$existing->setAction(InboundMessage::ACTION_PROCESSING);
		$existing->setAttempts(4);
		$this->inboundMapper = $this->createMock(InboundMessageMapper::class);
		$this->inboundMapper->method('claim')
			->willReturn(['row' => $existing, 'status' => 'reclaim']);
		$this->inboundMapper->method('finish')
			->willReturnCallback(function (InboundMessage $row, string $action) {
				$this->finishedAction = $action;
				return $row;
			});
		$service = $this->rebuildService();

		$r = $service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_ERROR_PERMANENT, $r['action']);
		self::assertSame(InboundMessage::ACTION_ERROR_PERMANENT, $this->finishedAction);
	}

	public function testProcessingExceptionIsRetryableThenPermanent(): void
	{
		$this->ticketService->method('createTicketFromEmail')
			->willThrowException(new \RuntimeException('db gone'));
		$row = new InboundMessage();
		$row->setAttempts(1);
		$this->inboundMapper = $this->createMock(InboundMessageMapper::class);
		$this->inboundMapper->method('claim')->willReturn(['row' => $row, 'status' => 'claimed']);
		$this->inboundMapper->method('finish')
			->willReturnCallback(function (InboundMessage $r, string $action) {
				$this->finishedAction = $action;
				return $r;
			});
		$service = $this->rebuildService();

		$r = $service->processInboundMessage($this->msg(), 'imap', 10, 1);
		self::assertSame(InboundMessage::ACTION_ERROR_RETRYABLE, $r['action']);
	}

	private function rebuildService(): InboundEmailService
	{
		// Rebuild with the current mapper mock (tests swap it per-case).
		$ref = new \ReflectionClass($this->service);
		$prop = $ref->getProperty('inboundMapper');
		$prop->setValue($this->service, $this->inboundMapper);
		return $this->service;
	}

	// ---------- delivery-status notifications (W4 follow-up) ----------

	public function testDeliveryStatusNeverCreatesATicket(): void
	{
		$r = $this->service->processInboundMessage($this->msg([
			'from' => 'mailer-daemon@example.com',
			'rawHeader' => "Content-Type: multipart/report; report-type=delivery-status; boundary=x\r\n"
				. "X-Failed-Recipients: gone@example.com\r\n",
			'text' => "Action: failed\nStatus: 5.1.1\nFinal-Recipient: rfc822; gone@example.com\n",
		]), InboundMessage::CHANNEL_WEBHOOK);

		self::assertSame(InboundMessage::ACTION_IGNORED_BOUNCE, $r['action']);
		self::assertSame(InboundMessage::ACTION_IGNORED_BOUNCE, $this->finishedAction);
		self::assertSame('hard_bounce', $this->finishedError);
		$this->ticketService->expects(self::never())->method('createTicketFromEmail');
	}
}
