<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\TicketService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use Test\TestCase;

/**
 * Persistence half of FM-05 (spec requester-intake-2026-12-09 AC-1): the
 * payload shape the requester branch of `storeTicket` builds really lands in
 * the ticket row — project_id, created_by uid, customer e-mail and the
 * created_by_guest flag. The acceptance/denial half is covered by
 * CustomerPortalControllerRequesterIntakeTest; together they prove the write
 * path end to end without faking HTTP.
 */
final class RequesterIntakeTicketPersistenceIntegrationTest extends TestCase
{
	private TicketService $ticketService;
	private TicketMapper $ticketMapper;
	private IDBConnection $db;
	/** @var list<int> */
	private array $ticketIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->ticketService = \OC::$server->get(TicketService::class);
		$this->ticketMapper = \OC::$server->get(TicketMapper::class);
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->ticketIds = [];

		$user = \OC::$server->get(IUserManager::class)->get('admin');
		self::assertNotNull($user, 'admin user must exist for the persistence proof');
		\OC_User::setIncognitoMode(false);
		\OC::$server->get(IUserSession::class)->setUser($user);
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server)) {
			$purge = new \ReflectionMethod(TicketService::class, 'purgeTicketRowAndDependencies');
			foreach ($this->ticketIds as $id) {
				try {
					$purge->invoke($this->ticketService, $id);
				} catch (\Throwable) {
					// Best-effort cleanup; a failed purge must not mask the test.
				}
			}
			\OC::$server->get(IUserSession::class)->setUser(null);
			\OC_User::setIncognitoMode(true);
		}
		parent::tearDown();
	}

	public function testRequesterPayloadPersistsProjectAndAuthor(): void
	{
		$projectId = 918281;
		$ticket = $this->ticketService->createTicket([
			'title' => 'Intake persistence proof',
			'description' => 'requester intake FM-05',
			'priority' => 'normal',
			'category' => 'general',
			'project_id' => $projectId,
			'customer_name' => 'Req One',
			'customer_email' => 'req1@example.com',
			'created_by_guest' => true,
		], false);
		$this->ticketIds[] = (int)$ticket->getId();

		$row = $this->ticketMapper->find((int)$ticket->getId());
		self::assertSame($projectId, (int)$row->getProjectId());
		self::assertSame('admin', $row->getCreatedBy());
		self::assertSame('req1@example.com', $row->getCustomerEmail());
		self::assertTrue((bool)$row->getCreatedByGuest());
	}

	public function testUnprojectedGeneralRequestStaysNull(): void
	{
		$ticket = $this->ticketService->createTicket([
			'title' => 'Unprojected intake proof',
			'description' => 'requester intake general path',
			'priority' => 'normal',
			'category' => 'general',
			'project_id' => null,
			'customer_name' => 'Req One',
			'customer_email' => 'req1@example.com',
			'created_by_guest' => true,
		], false);
		$this->ticketIds[] = (int)$ticket->getId();

		$row = $this->ticketMapper->find((int)$ticket->getId());
		self::assertNull($row->getProjectId());
		self::assertSame('admin', $row->getCreatedBy());
	}
}
