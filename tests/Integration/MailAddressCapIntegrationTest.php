<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\MailOutboxMapper;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * PM-06 real-DB proof: the address-level cap counts sends to one address
 * across ALL tickets, and cap-drop rows never count toward it.
 */
final class MailAddressCapIntegrationTest extends TestCase
{
	private MailOutboxMapper $outbox;
	private string $email;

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

		$this->outbox = \OC::$server->get(MailOutboxMapper::class);
		$this->email = 'cap-' . bin2hex(random_bytes(6)) . '@example.com';
	}

	protected function tearDown(): void
	{
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->delete('helpdesk_mail_outbox')
			->where($qb->expr()->eq('to_email', $qb->createNamedParameter($this->email)))
			->executeStatement();
		parent::tearDown();
	}

	public function testAddressCapCountsAcrossTicketsAndIgnoresDropRows(): void
	{
		foreach ([101, 102, 103] as $ticketId) {
			for ($i = 0; $i < 5; $i++) {
				self::assertNotNull($this->outbox->recordExternalLegSend($ticketId, $this->email));
			}
		}
		$since = new \DateTime('-1 hour');
		self::assertSame(15, $this->outbox->recentAddressSendCount($this->email, $since));
		// The per-ticket ledger stays ticket-scoped.
		self::assertSame(5, $this->outbox->recentExternalLegCount(101, $this->email, $since));

		$this->outbox->recordAddressCapDrop($this->email);
		self::assertSame(15, $this->outbox->recentAddressSendCount($this->email, $since), 'drop rows never count');
	}

	public function testAddressCapOnlyCountsTheRollingWindow(): void
	{
		$this->outbox->recordExternalLegSend(201, $this->email);
		$this->outbox->recordExternalLegSend(202, $this->email);
		// Age one row out of the window.
		$db = \OC::$server->get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('helpdesk_mail_outbox')
			->set('created_at', $qb->createNamedParameter(new \DateTime('-2 hours'), 'datetime'))
			->where($qb->expr()->eq('to_email', $qb->createNamedParameter($this->email)))
			->andWhere($qb->expr()->like('idempotency_key', $qb->createNamedParameter('extmail:201:%')));
		$qb->executeStatement();

		self::assertSame(1, $this->outbox->recentAddressSendCount($this->email, new \DateTime('-1 hour')));
	}

	public function testAddressCapIsCaseSensitiveOnTheStoredAddress(): void
	{
		// Callers pass the already-lowercased external address; the ledger
		// stores it verbatim, so a mixed-case probe must not silently match.
		$this->outbox->recordExternalLegSend(301, $this->email);
		self::assertSame(1, $this->outbox->recentAddressSendCount($this->email, new \DateTime('-1 hour')));
		self::assertSame(0, $this->outbox->recentAddressSendCount(strtoupper($this->email), new \DateTime('-1 hour')));
	}
}
