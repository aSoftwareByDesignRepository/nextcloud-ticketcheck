<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\HelpdeskCustomer;
use OCA\Ticketcheck\Db\HelpdeskCustomerMapper;
use OCA\Ticketcheck\Db\InboundMessage;
use OCA\Ticketcheck\Db\InboundMessageMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\InboundEmailService;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Real-DB proof of W1 sender trust (PM-01/PM-02): an unverified From never
 * binds a stored customer identity, a scoped DMARC pass does, and the review
 * policy quarantines instead of creating. Ground truth is the MariaDB row,
 * not a mock.
 */
final class SenderTrustIntegrationTest extends TestCase
{
	private InboundEmailService $service;
	private TicketMapper $ticketMapper;
	private HelpdeskCustomerMapper $customerMapper;
	private InboundMessageMapper $inboundMapper;
	private IAppConfig $appConfig;
	/** @var array<string, string> */
	private array $previous = [];
	/** @var list<int> */
	private array $ticketIds = [];
	private ?int $customerId = null;

	protected function setUp(): void
	{
		parent::setUp();

		$appManager = \OC::$server->get(\OCP\App\IAppManager::class);
		if (!$appManager->isEnabledForUser('ticketcheck')) {
			$installer = \OC::$server->get(\OC\Installer::class);
			$installer->installApp('ticketcheck');
			$appManager->enableApp('ticketcheck');
		}

		$this->service = \OC::$server->get(InboundEmailService::class);
		$this->ticketMapper = \OC::$server->get(TicketMapper::class);
		$this->customerMapper = \OC::$server->get(HelpdeskCustomerMapper::class);
		$this->inboundMapper = \OC::$server->get(InboundMessageMapper::class);
		$this->appConfig = \OC::$server->get(IAppConfig::class);

		foreach (['inbound_imap_address', 'inbound_imap_relay_authserv', 'inbound_imap_verify_policy'] as $key) {
			$this->previous[$key] = $this->appConfig->getValueString('ticketcheck', $key, '', lazy: true);
		}
		$this->appConfig->setValueString('ticketcheck', 'inbound_imap_address', 'support@example.com');

		$db = \OC::$server->get(IDBConnection::class);
		$db->getQueryBuilder()->delete('helpdesk_inbound_msgs')->executeStatement();
	}

	protected function tearDown(): void
	{
		$db = \OC::$server->get(IDBConnection::class);
		foreach ($this->ticketIds as $ticketId) {
			foreach (['helpdesk_comments', 'helpdesk_inbound_msgs'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('ticket_id', $qb->createNamedParameter($ticketId)));
				if ($table === 'helpdesk_inbound_msgs') {
					$qb->orWhere($qb->expr()->eq('mailbox_id', $qb->createNamedParameter('default')));
				}
				$qb->executeStatement();
			}
			try {
				$this->ticketMapper->delete($this->ticketMapper->find($ticketId));
			} catch (\Throwable) {
				// Already gone — teardown must not fail the test.
			}
		}
		if ($this->customerId !== null) {
			try {
				$this->customerMapper->delete($this->customerMapper->find($this->customerId));
			} catch (\Throwable) {
			}
		}
		foreach ($this->previous as $key => $value) {
			$this->appConfig->setValueString('ticketcheck', $key, $value);
		}
		parent::tearDown();
	}

	private function seedCustomer(string $email): HelpdeskCustomer
	{
		$customer = new HelpdeskCustomer();
		$customer->setName('Known Customer');
		$customer->setEmail($email);
		$customer->setCreatedAt(new \DateTime());
		$customer->setUpdatedAt(new \DateTime());
		$customer->setCreatedBy('sender-trust-test');
		$saved = $this->customerMapper->insert($customer);
		$this->customerId = (int)$saved->getId();
		return $saved;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function msg(string $from, array $overrides = []): array
	{
		return array_merge([
			'from' => $from,
			'fromName' => 'Sender',
			'to' => ['support@example.com'],
			'cc' => [],
			'subject' => 'Sender trust fixture',
			'text' => 'Real database body.',
			'html' => '',
			'messageId' => '<st-' . bin2hex(random_bytes(8)) . '@client.example>',
			'internalDate' => null,
		], $overrides);
	}

	public function testUnverifiedCreateDoesNotBindCustomerInRealDatabase(): void
	{
		$email = 'st-known-' . bin2hex(random_bytes(4)) . '@example.com';
		$customer = $this->seedCustomer($email);

		$result = $this->service->processInboundMessage($this->msg($email), InboundMessage::CHANNEL_IMAP, 9201, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $result['action']);
		$ticketId = (int)$result['ticket_id'];
		$this->ticketIds[] = $ticketId;

		$ticket = $this->ticketMapper->find($ticketId);
		self::assertNull($ticket->getCustomerId(), 'unverified From must never bind customer_id');
		self::assertTrue($ticket->getSenderUnverified());
		self::assertSame($email, $ticket->getCustomerEmail(), 'claimed address stays on the ticket');
		self::assertNotSame((int)$customer->getId(), (int)$ticket->getCustomerId());
	}

	public function testScopedDmarcPassBindsCustomerInRealDatabase(): void
	{
		$email = 'st-verified-' . bin2hex(random_bytes(4)) . '@example.com';
		$customer = $this->seedCustomer($email);
		$this->appConfig->setValueString('ticketcheck', 'inbound_imap_relay_authserv', 'mx.example.com');

		$result = $this->service->processInboundMessage($this->msg($email, [
			'rawHeader' => "From: {$email}\r\n"
				. "Authentication-Results: mx.example.com; dmarc=pass header.from=example.com\r\n",
		]), InboundMessage::CHANNEL_IMAP, 9202, 1);
		self::assertSame(InboundMessage::ACTION_TICKET_CREATED, $result['action']);
		$ticketId = (int)$result['ticket_id'];
		$this->ticketIds[] = $ticketId;

		$ticket = $this->ticketMapper->find($ticketId);
		self::assertSame((int)$customer->getId(), (int)$ticket->getCustomerId());
		self::assertFalse((bool)$ticket->getSenderUnverified());
	}

	public function testReviewPolicyQuarantinesWithoutTicket(): void
	{
		$email = 'st-review-' . bin2hex(random_bytes(4)) . '@example.com';
		$this->appConfig->setValueString('ticketcheck', 'inbound_imap_verify_policy', 'review');

		$msg = $this->msg($email);
		$result = $this->service->processInboundMessage($msg, InboundMessage::CHANNEL_IMAP, 9203, 1);
		self::assertSame(InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED, $result['action']);
		self::assertArrayNotHasKey('ticket_id', $result);

		$row = $this->inboundMapper->findByMsgHash(
			\OCA\Ticketcheck\Service\InboundMailClassifier::msgHash(
				$msg['messageId'],
				$email,
				'Sender trust fixture',
				null,
				9203
			)
		);
		self::assertNotNull($row);
		self::assertSame(InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED, $row->getAction());
		self::assertNotContains(InboundMessage::ACTION_IGNORED_SENDER_UNVERIFIED, \OCA\Ticketcheck\Service\InboundMailSyncService::seenActions());
	}
}
