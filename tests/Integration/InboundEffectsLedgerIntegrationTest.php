<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\CommentMapper;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\TicketService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Real-DB proof of the inbound effects ledger (ATLAS ARCH-01): a retried
 * inbound attempt carrying the same dedupe hash recovers the object created
 * by the interrupted attempt instead of duplicating it, because the object
 * insert and the marker are one atomic write under a unique index.
 */
final class InboundEffectsLedgerIntegrationTest extends TestCase
{
	private TicketService $ticketService;
	private TicketMapper $ticketMapper;
	private CommentMapper $commentMapper;
	private string $markerPrefix;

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

		$this->ticketService = \OC::$server->get(TicketService::class);
		$this->ticketMapper = \OC::$server->get(TicketMapper::class);
		$this->commentMapper = \OC::$server->get(CommentMapper::class);
		$this->markerPrefix = 'atlaseffects' . bin2hex(random_bytes(6));
	}

	protected function tearDown(): void
	{
		$db = \OC::$server->get(IDBConnection::class);
		$like = $this->markerPrefix . '%';
		foreach (['helpdesk_comments', 'helpdesk_tickets'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->like('inbound_msg_hash', $qb->createNamedParameter($like)))
				->executeStatement();
		}
		parent::tearDown();
	}

	public function testRetriedCreateRecoversTheSameTicket(): void
	{
		$marker = $this->markerPrefix . '-create';
		$payload = [
			'title' => 'Effects ledger create',
			'description' => 'First delivery.',
			'customer_email' => 'ledger-' . $this->markerPrefix . '@example.com',
			'customer_name' => 'Ledger Customer',
			'inbound_msg_hash' => $marker,
		];

		$first = $this->ticketService->createTicketFromEmail($payload);
		$retry = $this->ticketService->createTicketFromEmail($payload + ['description' => 'Retried delivery.']);

		self::assertSame((int)$first->getId(), (int)$retry->getId(), 'retry must recover, not duplicate');
		self::assertSame($marker, $retry->getInboundMsgHash());
		self::assertSame(1, $this->countByMarker('helpdesk_tickets', $marker));
	}

	public function testRetriedCommentRecoversTheSameComment(): void
	{
		$ticket = $this->ticketService->createTicketFromEmail([
			'title' => 'Effects ledger comment parent',
			'description' => 'Parent.',
			'customer_email' => 'ledger-' . $this->markerPrefix . '@example.com',
			'customer_name' => 'Ledger Customer',
			'inbound_msg_hash' => $this->markerPrefix . '-parent',
		]);
		$ticketId = (int)$ticket->getId();
		$customer = (string)$ticket->getCustomerEmail();
		$marker = $this->markerPrefix . '-comment';

		$first = $this->ticketService->addCommentFromEmail($ticketId, 'Reply body.', $customer, 'Ledger Customer', $marker);
		$retry = $this->ticketService->addCommentFromEmail($ticketId, 'Reply body.', $customer, 'Ledger Customer', $marker);

		self::assertSame((int)$first->getId(), (int)$retry->getId(), 'retry must recover, not duplicate');
		self::assertSame($marker, $retry->getInboundMsgHash());
		self::assertSame(1, $this->countByMarker('helpdesk_comments', $marker));
	}

	private function countByMarker(string $table, string $marker): int
	{
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($table)
			->where($qb->expr()->eq('inbound_msg_hash', $qb->createNamedParameter($marker)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
