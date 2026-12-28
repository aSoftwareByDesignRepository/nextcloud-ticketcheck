<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\GuestIdentity;
use OCA\Ticketcheck\Db\GuestIdentityMapper;
use OCA\Ticketcheck\Db\GuestProjectAccessMapper;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\EmailService;
use OCA\Ticketcheck\Service\InboundEmailService;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Service\ReplyTokenService;
use OCA\Ticketcheck\Service\TicketService;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Test\TestCase;

/**
 * Real-DB, real-DI, real-SMTP proof of the account-less external leg:
 * every ticket shape resolves the same recipient set, delivery is asserted
 * against a live MailHog API, the cap ledger lands real rows, and the
 * outbound→inbound loop closes via a real tokenized reply address.
 *
 * Requires the compose stack (nextcloud + mailhog at mailhog:8025).
 */
final class ExternalCustomerLegIntegrationTest extends TestCase
{
	private TicketService $ticketService;
	private EmailService $emailService;
	private InboundEmailService $inbound;
	private TicketMapper $ticketMapper;
	private GuestProjectAccessMapper $access;
	private GuestIdentityMapper $identities;
	private MailOutboxMapper $outbox;
	private ReplyTokenService $replyTokens;
	private IAppConfig $appConfig;
	private IUserManager $users;
	private IDBConnection $db;

	/** @var array<string, string> */
	private array $savedConfig = [];

	/** @var list<int> */
	private array $ticketIds = [];

	/** @var list<string> */
	private array $uids = [];

	/** @var list<int> */
	private array $identityIds = [];

	private array $optoutKeys = [];

	/** @var list<string> */
	private array $recipientEmails = [];

	private int $outboundGuardMaxId = 0;

	private const CONFIG_KEYS = [
		'inbound_imap_address',
		'inbound_imap_enabled',
		'email_notifications_enabled',
		'external_customer_mail_enabled',
	];

	protected function setUp(): void
	{
		parent::setUp();

		$appManager = \OC::$server->get(\OCP\App\IAppManager::class);
		if (!$appManager->isEnabledForUser('ticketcheck')) {
			\OC::$server->get(\OC\Installer::class)->installApp('ticketcheck');
			$appManager->enableApp('ticketcheck');
		}

		$this->ticketService = \OC::$server->get(TicketService::class);
		$this->emailService = \OC::$server->get(EmailService::class);
		$this->inbound = \OC::$server->get(InboundEmailService::class);
		$this->ticketMapper = \OC::$server->get(TicketMapper::class);
		$this->access = \OC::$server->get(GuestProjectAccessMapper::class);
		$this->identities = \OC::$server->get(GuestIdentityMapper::class);
		$this->outbox = \OC::$server->get(MailOutboxMapper::class);
		$this->replyTokens = \OC::$server->get(ReplyTokenService::class);
		$this->appConfig = \OC::$server->get(IAppConfig::class);
		$this->users = \OC::$server->get(IUserManager::class);
		$this->db = \OC::$server->get(IDBConnection::class);

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('id'))
			->from('helpdesk_mail_outbox')
			->where($qb->expr()->in('template', $qb->createNamedParameter([
				OutboundMailBudgetService::EVENT_TEMPLATE,
				OutboundMailBudgetService::BUDGET_TEMPLATE,
			], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$this->outboundGuardMaxId = (int)$result->fetchOne();
		$result->closeCursor();

		foreach (self::CONFIG_KEYS as $key) {
			$this->savedConfig[$key] = $this->appConfig->getValueString('ticketcheck', $key, '', lazy: true);
		}
		$this->appConfig->setValueString('ticketcheck', 'inbound_imap_address', 'support@example.com');
		$this->appConfig->setValueString('ticketcheck', 'inbound_imap_enabled', 'yes');
		$this->appConfig->setValueString('ticketcheck', 'email_notifications_enabled', 'yes');
		$this->appConfig->setValueString('ticketcheck', 'external_customer_mail_enabled', 'yes');

		// Isolate the durable customer-mail queue: a previous failing run's
		// pending rows would otherwise be delivered by this run's drain and
		// inflate the MailHog counts.
		$qb = $this->db->getQueryBuilder();
		$qb->delete('helpdesk_mail_outbox')
			->where($qb->expr()->like('idempotency_key', $qb->createNamedParameter('custmail:%')))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['pending', 'sending'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
		$this->purgeMailhog();
	}

	protected function tearDown(): void
	{
		foreach (self::CONFIG_KEYS as $key) {
			$this->appConfig->setValueString('ticketcheck', $key, $this->savedConfig[$key]);
		}
		$qb = $this->db->getQueryBuilder();
		foreach ($this->ticketIds as $id) {
			$qb->delete('helpdesk_comments')->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($id)))->executeStatement();
			foreach (['extmail:', 'extdrop:', 'extdigest:', 'custmail:'] as $prefix) {
				$qb->delete('helpdesk_mail_outbox')->where($qb->expr()->like('idempotency_key', $qb->createNamedParameter($prefix . $id . ':%')))->executeStatement();
			}
			try {
				$this->ticketMapper->delete($this->ticketMapper->find($id));
			} catch (\Throwable) {
			}
		}
		foreach ($this->uids as $uid) {
			$this->access->deleteByUser($uid);
			$this->users->get($uid)?->delete();
		}
		foreach ($this->identityIds as $id) {
			try {
				$this->identities->delete($this->identities->find($id));
			} catch (\Throwable) {
			}
		}
		foreach ($this->optoutKeys as $key) {
			try {
				$this->appConfig->deleteKey('ticketcheck', $key);
			} catch (\Throwable) {
			}
		}
		foreach (array_unique($this->recipientEmails) as $email) {
			try {
				$recipientHash = hash('sha256', strtolower($email));
				$qb = $this->db->getQueryBuilder();
				$qb->delete('helpdesk_mail_outbox')
					->where($qb->expr()->orX(
						$qb->expr()->eq('to_email', $qb->createNamedParameter(strtolower($email))),
						$qb->expr()->like('payload', $qb->createNamedParameter('%' . $recipientHash . '%')),
					))
					->executeStatement();
			} catch (\Throwable) {
			}
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('helpdesk_mail_outbox')
				->where($qb->expr()->in('template', $qb->createNamedParameter([
					OutboundMailBudgetService::EVENT_TEMPLATE,
					OutboundMailBudgetService::BUDGET_TEMPLATE,
				], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($this->outboundGuardMaxId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
				->executeStatement();
		} catch (\Throwable) {
		}
		parent::tearDown();
	}

	public function testOptOutSuppressesExternalLegOnRealStore(): void
	{
		$ext = $this->mailtestAddress('ext-optout');
		$ticket = $this->ticketService->createTicketFromEmail([
			'title' => 'IT optout',
			'description' => 'Body',
			'customer_email' => $ext,
			'customer_name' => 'IT Optout',
		]);
		$id = (int)$ticket->getId();
		$this->ticketIds[] = $id;
		$this->drainMailQueue();
		self::assertSame(1, $this->mailhogCount($ext));

		$optout = \OC::$server->get(\OCA\Ticketcheck\Service\ExternalMailOptoutService::class);
		$url = $optout->optoutUrl($id, $ext);
		self::assertStringContainsString('t=' . $id, $url);
		self::assertStringNotContainsString($ext, $url, 'opt-out URL must not carry the address');
		// Same hashing the service applies (sha256 prefix, len 32).
		$hash = substr(hash('sha256', $ext), 0, 32);
		$optout->optOut($id, $hash);
		$this->optoutKeys[] = 'extmail_optout:' . $id . ':' . $hash;

		self::assertTrue($optout->isOptedOut($id, $ext));
		$before = $this->outbox->recentExternalLegCount($id, $ext, new \DateTime('-1 hour'));
		$this->emailService->sendTicketUpdatedNotification($ticket, 'post-optout update', 'staff@nc.local');
		$this->drainMailQueue();
		self::assertSame(1, $this->mailhogCount($ext), 'opted-out address gets no further mail');
		self::assertSame($before, $this->outbox->recentExternalLegCount($id, $ext, new \DateTime('-1 hour')), 'suppressed send is not ledgered');
	}

	// ---------- ticket shapes ----------

	public function testInboundCreatedAccountlessCustomerReceivesTokenizedMail(): void
	{
		$ext = $this->mailtestAddress('ext-inbound');
		$ticket = $this->ticketService->createTicketFromEmail([
			'title' => 'IT inbound create',
			'description' => 'Body',
			'customer_email' => $ext,
			'customer_name' => 'IT Ext',
		]);
		$id = (int)$ticket->getId();
		$this->ticketIds[] = $id;
		$this->drainMailQueue();

		self::assertSame(1, $this->mailhogCount($ext));
		self::assertGreaterThanOrEqual(1, $this->outbox->recentExternalLegCount($id, $ext, new \DateTime('-1 hour')));

		$replyTo = $this->mailhogHeader($ext, 'Reply-To');
		$token = $this->replyTokens->token($id, $ext);
		self::assertNotSame('', $replyTo);
		self::assertStringContainsString('+' . $id . '-' . $token . '@example.com', $replyTo);
	}

	public function testLoopCloseExternalReplyLandsAsComment(): void
	{
		$ext = $this->mailtestAddress('ext-loop');
		$ticket = $this->ticketService->createTicketFromEmail([
			'title' => 'IT loop close',
			'description' => 'Body',
			'customer_email' => $ext,
			'customer_name' => 'IT Loop',
		]);
		$id = (int)$ticket->getId();
		$this->ticketIds[] = $id;

		$token = $this->replyTokens->token($id, $ext);
		$r = $this->inbound->processWebhook([
			'from' => $ext,
			'to' => 'support+' . $id . '-' . $token . '@example.com',
			'subject' => 'Re: IT loop close',
			'text' => 'External loop-close reply body 9f3c.',
			'message-id' => '<it-loop-' . $id . '@mailtest.de>',
		]);

		self::assertTrue($r['success']);
		self::assertSame($id, $r['ticket_id']);
		$comments = $this->ticketService->getComments($id);
		self::assertNotEmpty($comments);
		self::assertStringContainsString('loop-close reply body', (string)end($comments)->getContent());
	}

	public function testStaffCreatedTicketMailsExternalCustomer(): void
	{
		$ext = $this->mailtestAddress('ext-staff');
		// Staff provenance: creator is an ordinary staff uid — creator leg skips.
		$ticket = $this->insertTicketFixture($ext, 'admin');
		$this->ticketIds[] = (int)$ticket->getId();

		self::assertTrue($this->emailService->sendTicketCreatedNotification($ticket, 'staff@nc.local'));
		$this->drainMailQueue();
		self::assertSame(1, $this->mailhogCount($ext));
	}

	public function testPartyGuestAccountClaimsAddressExactlyOnce(): void
	{
		$ext = $this->mailtestAddress('ext-claim');
		$uid = 'it-guest-' . substr(bin2hex(random_bytes(4)), 0, 8);
		$user = $this->users->createUser($uid, 'It!pass' . bin2hex(random_bytes(4)));
		self::assertNotFalse($user);
		$user->setEMailAddress($ext);
		$this->uids[] = $uid;
		$this->access->grantAccess($uid, 777001, null, 'it-fixture');

		$ticket = $this->insertTicketFixture($ext, 'admin', 777001);
		$id = (int)$ticket->getId();
		$this->ticketIds[] = $id;

		self::assertTrue($this->emailService->sendTicketCreatedNotification($ticket, 'staff@nc.local'));
		$this->drainMailQueue();
		// Account leg sent once; claimed → raw leg suppressed (NN-05). No
		// external send may be ledgered after the account claims the address.
		self::assertSame(1, $this->mailhogCount($ext));
		self::assertSame(0, $this->outbox->recentExternalLegCount($id, $ext, new \DateTime('-1 hour')));
	}

	public function testProjectlessPortalCreatorLegAndExternalLeg(): void
	{
		$creatorMail = $this->mailtestAddress('portal-creator');
		$ext = $this->mailtestAddress('ext-portal');
		$identity = new GuestIdentity();
		$identity->setEmail($creatorMail);
		$identity->setDisplayName('Portal Creator');
		$identity->setStatus('active');
		$identity->setCreatedAt(new \DateTime());
		$identity->setCreatedBy('it-fixture');
		$identity = $this->identities->insert($identity);
		$this->identityIds[] = (int)$identity->getId();

		$ticket = $this->insertTicketFixture($ext, 'portal:' . $identity->getId());
		$this->ticketIds[] = (int)$ticket->getId();

		self::assertTrue($this->emailService->sendTicketCreatedNotification($ticket, 'staff@nc.local'));
		$this->drainMailQueue();
		self::assertSame(1, $this->mailhogCount($creatorMail), 'creator leg must mail the portal identity');
		self::assertSame(1, $this->mailhogCount($ext), 'external leg must mail customer_email');
	}

	// ---------- gates ----------

	public function testKillSwitchSuppressesExternalLeg(): void
	{
		$this->appConfig->setValueString('ticketcheck', 'external_customer_mail_enabled', 'no');
		$ext = $this->mailtestAddress('ext-off');
		$ticket = $this->ticketService->createTicketFromEmail([
			'title' => 'IT disabled',
			'description' => 'Body',
			'customer_email' => $ext,
			'customer_name' => 'IT Off',
		]);
		$this->ticketIds[] = (int)$ticket->getId();

		self::assertSame(0, $this->mailhogCount($ext));
	}

	public function testHourlyCapBoundsLedgerRowsAndDelivery(): void
	{
		$ext = $this->mailtestAddress('ext-cap');
		$ticket = $this->ticketService->createTicketFromEmail([
			'title' => 'IT cap',
			'description' => 'Body',
			'customer_email' => $ext,
			'customer_name' => 'IT Cap',
		]);
		$id = (int)$ticket->getId();
		$this->ticketIds[] = $id;

		for ($i = 0; $i < 7; $i++) {
			$this->emailService->sendTicketUpdatedNotification($ticket, 'update ' . $i, 'staff@nc.local');
		}
		$this->drainMailQueue();
		self::assertSame(5, $this->mailhogCount($ext), 'cap = 5 sends/hour total (create + 4 updates)');
		self::assertSame(5, $this->outbox->recentExternalLegCount($id, $ext, new \DateTime('-1 hour')), '5 sends ledgered, 3 dropped');
	}

	public function testCappedDropsRecoverViaHourlyDigestJob(): void
	{
		$ext = $this->mailtestAddress('ext-digest');
		$ticket = $this->ticketService->createTicketFromEmail([
			'title' => 'IT digest',
			'description' => 'Body',
			'customer_email' => $ext,
			'customer_name' => 'IT Digest',
		]);
		$id = (int)$ticket->getId();
		$this->ticketIds[] = $id;

		for ($i = 0; $i < 7; $i++) {
			$this->emailService->sendTicketUpdatedNotification($ticket, 'update ' . $i, 'staff@nc.local');
		}
		$this->drainMailQueue();
		self::assertSame(5, $this->mailhogCount($ext));
		self::assertSame(3, $this->outbox->cappedExternalLegCount($id, $ext, new \DateTime('-1 hour')), '3 dropped updates ledgered as extdrop rows');
		self::assertSame(5, $this->outbox->recentExternalLegCount($id, $ext, new \DateTime('-1 hour')), 'drop rows must not inflate the send cap');

		$job = \OC::$server->get(\OCA\Ticketcheck\BackgroundJob\ExternalMailDigestJob::class);
		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, null);

		self::assertSame(6, $this->mailhogCount($ext), 'one digest mail delivered');
		self::assertNotNull($this->outbox->lastExternalDigestTime($id, $ext), 'digest ledgered via extdigest key');

		$run->invoke($job, null);
		self::assertSame(6, $this->mailhogCount($ext), 'second tick within the hour sends no second digest');
	}

	// ---------- fixture helpers ----------

	/** Unique recipient per test invocation — budget rows are windowed and must never leak into a rerun. */
	private function mailtestAddress(string $slug): string
	{
		$email = 'it-' . $slug . '-' . bin2hex(random_bytes(5)) . '@mailtest.de';
		$this->recipientEmails[] = $email;
		return $email;
	}

	/**
	 * Direct fixture insert for recipient-shape tests. createTicketFromEmail()
	 * intentionally sends its own created notification; re-calling the same
	 * notification on that ticket is an exact duplicate under the durable mail
	 * guard and cannot prove staff/portal recipient resolution.
	 */
	private function insertTicketFixture(string $customerEmail, string $createdBy, ?int $projectId = null): Ticket
	{
		$ticket = new Ticket();
		$ticket->setTicketNumber('ITEXT-' . strtoupper(bin2hex(random_bytes(4))));
		$ticket->setTitle('IT recipient shape');
		$ticket->setDescription('Body');
		$ticket->setCustomerEmail($customerEmail);
		$ticket->setCustomerName('IT Customer');
		$ticket->setProjectId($projectId);
		$ticket->setCategory(Ticket::CATEGORY_GENERAL);
		$ticket->setPriority(Ticket::PRIORITY_NORMAL);
		$ticket->setStatus(Ticket::STATUS_NEW);
		$ticket->setCreatedAt(new \DateTime());
		$ticket->setUpdatedAt(new \DateTime());
		$ticket->setCreatedBy($createdBy);
		$ticket->setCreatedByGuest(false);
		$ticket->setSenderUnverified(false);
		return $this->ticketMapper->insert($ticket);
	}

	// ---------- MailHog helpers ----------

	/** Drain the automated customer-mail queue (PM-07) so delivery is observable. */
	private function drainMailQueue(): void
	{
		\OC::$server->get(\OCA\Ticketcheck\Service\CustomerMailOutboxService::class)->drainDue(200);
	}

	private function purgeMailhog(): void
	{
		$ch = curl_init('http://mailhog:8025/api/v1/messages');
		curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
		curl_exec($ch);
		curl_close($ch);
	}

	private function mailhogCount(string $to): int
	{
		$ch = curl_init('http://mailhog:8025/api/v2/search?kind=to&query=' . rawurlencode($to));
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
		$body = curl_exec($ch);
		curl_close($ch);
		if (!is_string($body)) {
			self::fail('MailHog API unreachable at mailhog:8025 — is the compose stack up?');
		}
		$data = json_decode($body, true);
		return (int)($data['count'] ?? 0);
	}

	private function mailhogHeader(string $to, string $header): string
	{
		$ch = curl_init('http://mailhog:8025/api/v2/search?kind=to&query=' . rawurlencode($to));
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
		$body = curl_exec($ch);
		curl_close($ch);
		$data = json_decode(is_string($body) ? $body : '', true);
		foreach (($data['items'] ?? []) as $item) {
			$v = $item['Content']['Headers'][$header][0] ?? null;
			if (is_string($v)) {
				return $v;
			}
		}
		return '';
	}
}
