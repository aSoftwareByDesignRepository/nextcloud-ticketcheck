<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\MailOutbox;
use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCA\Ticketcheck\Service\CustomerMailOutboxService;
use OCA\Ticketcheck\Service\OutboundMailBudgetService;
use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Support\Mail\TicketMail;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * PM-07-AC4 real-DB proof: deleting a ticket cancels its still-pending queued
 * customer mail and leaves another ticket's rows alone.
 */
final class CustomerMailOutboxIntegrationTest extends TestCase
{
	private TicketService $tickets;
	private MailOutboxMapper $outbox;
	private CustomerMailOutboxService $queue;
	private string $marker;
	private string $actor;
	private string $entityType;

	protected function setUp(): void
	{
		parent::setUp();
		$appManager = \OC::$server->get(\OCP\App\IAppManager::class);
		if (!$appManager->isEnabledForUser('ticketcheck')) {
			$installer = \OC::$server->get(\OC\Installer::class);
			$installer->installApp('ticketcheck');
			$appManager->enableApp('ticketcheck');
		}
		$ms = new \OC\DB\MigrationService('ticketcheck', \OC::$server->get(\OC\DB\Connection::class));
		$ms->migrate('latest');

		$this->tickets = \OC::$server->get(TicketService::class);
		$this->outbox = \OC::$server->get(MailOutboxMapper::class);
		$this->queue = \OC::$server->get(CustomerMailOutboxService::class);
		$this->marker = 'outbox-' . bin2hex(random_bytes(6)) . '@example.com';
		$token = bin2hex(random_bytes(6));
		$this->actor = 'actor:it_customer_outbox_' . $token;
		$this->entityType = 'it_customer_outbox_' . $token;
	}

	protected function tearDown(): void
	{
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->delete('helpdesk_mail_outbox')
			->where($qb->expr()->eq('to_email', $qb->createNamedParameter($this->marker)))
			->executeStatement();

		// The durable mail guard stores its rows under to_email='-' with hashed
		// dimensions in the payload. Clean exactly this test's unique actor,
		// recipient and entity markers; actor-only counter rows have no recipient
		// column to select by.
		foreach (array_unique([
			hash('sha256', strtolower($this->marker)),
			hash('sha256', $this->actor),
			$this->entityType,
		]) as $payloadMarker) {
			$qb = $db->getQueryBuilder();
			$qb->delete('helpdesk_mail_outbox')
				->where($qb->expr()->in('template', $qb->createNamedParameter([
					OutboundMailBudgetService::EVENT_TEMPLATE,
					OutboundMailBudgetService::BUDGET_TEMPLATE,
				], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->like('payload', $qb->createNamedParameter('%' . $payloadMarker . '%')));
			$qb->executeStatement();
		}
		parent::tearDown();
	}

	private function createTicket(string $title): int
	{
		$ticket = $this->tickets->createTicketFromEmail([
			'title' => $title,
			'description' => 'Queue cancellation test.',
			'customer_email' => $this->marker,
			'customer_name' => 'Queue Customer',
		]);

		return (int)$ticket->getId();
	}

	private function envelope(int $ticketId): TicketMail
	{
		return new TicketMail(
			[$this->marker => 'Queue Customer'],
			[],
			'Status changed',
			'Body',
			'',
			[],
			[],
			'support@example.com',
			'Support',
			[
				'kind' => 'integration_customer_mail',
				'actor' => $this->actor,
				'entityType' => $this->entityType,
				'entityId' => $ticketId,
			],
		);
	}

	public function testDueBatchSeparatesCustomerAndGuestTemplates(): void
	{
		$ticketId = $this->createTicket('Due batch ticket');
		$customerRowId = $this->queue->enqueue($this->envelope($ticketId), $ticketId, 'status_changed');
		self::assertNotNull($customerRowId);

		$guest = new MailOutbox();
		$guest->setIdempotencyKey('otp:due-' . bin2hex(random_bytes(4)));
		$guest->setToEmail($this->marker);
		$guest->setTemplate('otp_login');
		$guest->setPayload('{}');
		$guest->setStatus('pending');
		$guest->setAttempts(0);
		$guest->setCreatedAt(new \DateTime());
		$guestRowId = (int)$this->outbox->insert($guest)->getId();

		$ids = static fn (array $rows): array => array_map(static fn (MailOutbox $r): int => (int)$r->getId(), $rows);

		$customerOnly = $ids($this->outbox->dueBatch(500, [CustomerMailOutboxService::TEMPLATE]));
		self::assertContains($customerRowId, $customerOnly);
		self::assertNotContains($guestRowId, $customerOnly);

		$guestOnly = $ids($this->outbox->dueBatch(500, null, [CustomerMailOutboxService::TEMPLATE]));
		self::assertContains($guestRowId, $guestOnly);
		self::assertNotContains($customerRowId, $guestOnly);

		$this->tickets->deleteTicket($ticketId);
	}

	public function testDeletingATicketCancelsOnlyItsPendingQueuedMail(): void
	{
		$keepTicket = $this->createTicket('Keep ticket');
		$deleteTicket = $this->createTicket('Delete ticket');

		$keepRow = $this->queue->enqueue($this->envelope($keepTicket), $keepTicket, 'status_changed');
		$deleteRow = $this->queue->enqueue($this->envelope($deleteTicket), $deleteTicket, 'status_changed');
		self::assertNotNull($keepRow);
		self::assertNotNull($deleteRow);
		self::assertSame('pending', $this->outbox->find($keepRow)->getStatus());
		self::assertSame('pending', $this->outbox->find($deleteRow)->getStatus());

		$this->tickets->deleteTicket($deleteTicket);

		self::assertSame('cancelled', $this->outbox->find($deleteRow)->getStatus());
		self::assertSame('pending', $this->outbox->find($keepRow)->getStatus(), 'another ticket is untouched');

		$this->tickets->deleteTicket($keepTicket);
	}
}
