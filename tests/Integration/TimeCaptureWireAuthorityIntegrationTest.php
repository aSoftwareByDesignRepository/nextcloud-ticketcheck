<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\ProjectCheck\Service\CustomerService as PcCustomerService;
use OCA\ProjectCheck\Service\ProjectService as PcProjectService;
use OCA\Ticketcheck\Db\TcTimeCaptureMapper;
use OCA\Ticketcheck\Db\TcTimeCaptureSegmentMapper;
use OCA\Ticketcheck\Db\TcTimeCaptures;
use OCA\Ticketcheck\Db\TcTicketPcProjectMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Exception\ValidationException;
use OCA\Ticketcheck\Service\ProjectCheckIntegrationService;
use OCA\Ticketcheck\Service\TimerStateMachine;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use Test\TestCase;

/**
 * Executed DB proof for the r83 TimeCapture contract defects: positive-zone
 * workDate authority and durable ProjectCheck link fields through correction.
 */
final class TimeCaptureWireAuthorityIntegrationTest extends TestCase
{
	private const ADMIN = 'admin';

	private TicketMapper $tickets;
	private TcTimeCaptureMapper $captures;
	private TcTimeCaptureSegmentMapper $segments;
	private TcTicketPcProjectMapper $billingProjects;
	private TimerStateMachine $machine;
	private ProjectCheckIntegrationService $projectCheckBridge;
	private PcCustomerService $pcCustomers;
	private PcProjectService $pcProjects;
	private IConfig $config;

	/** @var list<int> */ private array $ticketIds = [];
	/** @var list<int> */ private array $captureIds = [];
	/** @var list<int> */ private array $pcProjectIds = [];
	/** @var list<int> */ private array $pcCustomerIds = [];
	/** @var array<string,string> */ private array $restoreFlags = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$users = \OC::$server->get(IUserManager::class);
		if (!$users->userExists(self::ADMIN)) {
			$this->markTestSkipped('admin user required');
		}
		$user = $users->get(self::ADMIN);
		// Incognito mode (left on by AppAccessGateIntegrationTest teardown)
		// suppresses getUser() even after setUser — clear it first, same
		// pattern as AppAccessGateIntegrationTest::loginAsTestUser().
		\OC_User::setIncognitoMode(false);
		\OC::$server->get(IUserSession::class)->setUser($user);
		\OC_User::setUserId(self::ADMIN);
		$this->tickets = \OC::$server->get(TicketMapper::class);
		$this->captures = \OC::$server->get(TcTimeCaptureMapper::class);
		$this->segments = \OC::$server->get(TcTimeCaptureSegmentMapper::class);
		$this->billingProjects = \OC::$server->get(TcTicketPcProjectMapper::class);
		$this->machine = \OC::$server->get(TimerStateMachine::class);
		$this->projectCheckBridge = \OC::$server->get(ProjectCheckIntegrationService::class);
		$this->pcCustomers = \OC::$server->get(PcCustomerService::class);
		$this->pcProjects = \OC::$server->get(PcProjectService::class);
		$this->config = \OC::$server->get(IConfig::class);
		foreach (['timecapture_enabled' => '1', 'timecapture_projectcheck_enabled' => '1', 'timecapture_require_project' => '0'] as $key => $wanted) {
			$this->restoreFlags[$key] = $this->config->getAppValue('ticketcheck', $key, '');
			$this->config->setAppValue('ticketcheck', $key, $wanted);
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->captureIds as $id) {
			try {
				$this->segments->deleteByCaptureId($id);
				$row = $this->captures->findById($id);
				if ($row !== null) {
					$this->captures->delete($row);
				}
			} catch (\Throwable) {
			}
		}
		foreach ($this->ticketIds as $id) {
			try {
				$this->billingProjects->deleteByTicketId($id);
				$this->tickets->delete($this->tickets->find($id));
			} catch (\Throwable) {
			}
		}
		foreach ($this->pcProjectIds as $id) {
			try {
				$this->pcProjects->deleteProject($id);
			} catch (\Throwable) {
			}
		}
		foreach ($this->pcCustomerIds as $id) {
			try {
				$this->pcCustomers->deleteCustomer($id);
			} catch (\Throwable) {
			}
		}
		foreach ($this->restoreFlags as $key => $value) {
			try {
				if ($value === '') {
					$this->config->deleteAppValue('ticketcheck', $key);
				} else {
					$this->config->setAppValue('ticketcheck', $key, $value);
				}
			} catch (\Throwable) {
			}
		}
		try {
			\OC::$server->get(IUserSession::class)->setUser(null);
			// Restore CLI boot default so later tests in the same process are
			// not order-dependent on this class (reviewer nit, 2026-12-11).
			\OC_User::setIncognitoMode(true);
		} catch (\Throwable) {
		}
		parent::tearDown();
	}

	private function ns(): string
	{
		return 'tkcr83' . substr(bin2hex(random_bytes(5)), 0, 10);
	}

	private function makeTicket(string $ns): Ticket
	{
		$t = new Ticket();
		$t->setTicketNumber('HD-TKC-R83-' . strtoupper(substr($ns, -8)));
		$t->setTitle('r83 wire authority fixture');
		$t->setDescription('r83 wire authority fixture');
		$t->setCustomerEmail($ns . '@example.invalid');
		$t->setCustomerName('r83 fixture');
		$t->setCategory(Ticket::CATEGORY_GENERAL);
		$t->setPriority(Ticket::PRIORITY_NORMAL);
		$t->setStatus(Ticket::STATUS_IN_PROGRESS);
		$t->setCreatedAt(new \DateTime());
		$t->setUpdatedAt(new \DateTime());
		$t->setCreatedBy(self::ADMIN);
		$t->setCreatedByGuest(false);
		$saved = $this->tickets->insert($t);
		$this->ticketIds[] = (int)$saved->getId();
		return $saved;
	}

	private function uuid(): string
	{
		return sprintf(
			'%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
			random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0x0fff),
			random_int(0x8000, 0xbfff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
		);
	}

	private function track(TcTimeCaptures $capture): TcTimeCaptures
	{
		$this->captureIds[] = (int)$capture->getId();
		return $capture;
	}

	public function testPositiveZoneTodayAcceptedAndActorFutureRejectedWithoutMutation(): void
	{
		$ticket = $this->makeTicket($this->ns());
		$zone = new \DateTimeZone('Pacific/Kiritimati');
		$actorToday = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
		$actorTomorrow = (new \DateTimeImmutable('now', $zone))->modify('+1 day')->format('Y-m-d');

		$accepted = $this->track($this->machine->createManualCapture(
			(int)$ticket->getId(), self::ADMIN, $this->uuid(), $actorToday, 15, 'positive zone accepted', null, 'Pacific/Kiritimati'
		));
		self::assertSame($actorToday, $accepted->getWorkDate());
		self::assertSame(TcTimeCaptures::STATE_BOOKED, $accepted->getState());

		$countBefore = count($this->captures->findAllByTicket((int)$ticket->getId()));
		try {
			$this->machine->createManualCapture(
				(int)$ticket->getId(), self::ADMIN, $this->uuid(), $actorTomorrow, 15, 'actor-local future', null, 'Pacific/Kiritimati'
			);
			self::fail('actor-local future date must be denied');
		} catch (ValidationException $e) {
			self::assertContains('invalid_work_date', $e->getErrors());
		}
		self::assertCount($countBefore, $this->captures->findAllByTicket((int)$ticket->getId()));

		try {
			$this->machine->createManualCapture(
				(int)$ticket->getId(), self::ADMIN, $this->uuid(), $actorToday, 15, 'bad zone', null, 'Not/AZone'
			);
			self::fail('invalid IANA zone must be denied');
		} catch (ValidationException $e) {
			self::assertContains('invalid_work_date_timezone', $e->getErrors());
		}
		self::assertCount($countBefore, $this->captures->findAllByTicket((int)$ticket->getId()));
	}

	public function testSyncedWireFieldsAndAccountingRemovalCorrectionAreDurable(): void
	{
		$ns = $this->ns();
		$ticket = $this->makeTicket($ns);
		$projectName = 'PC r83 proj ← ünïçødé & "quote" ' . $ns;
		$customerName = 'PC r83 cust Müller · Kunde ' . $ns;
		$customer = $this->pcCustomers->createCustomer(['name' => $customerName], self::ADMIN);
		$this->pcCustomerIds[] = (int)$customer->getId();
		$project = $this->pcProjects->createProject([
			'name' => $projectName,
			'short_description' => 'r83 fixture',
			'detailed_description' => 'r83 fixture',
			'customer_id' => (int)$customer->getId(),
			'total_budget' => '400',
			'hourly_rate' => '80',
			'cost_rate_mode' => 'project',
			'status' => 'Active',
			'priority' => 'Medium',
			'project_type' => 'client',
			'category' => 'r83',
		]);
		$this->pcProjectIds[] = (int)$project->getId();

		$workDate = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
		$capture = $this->track($this->machine->createManualCapture(
			(int)$ticket->getId(), self::ADMIN, $this->uuid(), $workDate, 15, 'r83 accounting fixture', (int)$project->getId(), 'UTC'
		));
		$capture = $this->captures->findById((int)$capture->getId());
		self::assertSame(TcTimeCaptures::SYNC_SYNCED, $capture->getSyncState(), 'fixture must sync through ProjectCheck facade: ' . (string)$capture->getSyncError());
		$pcTimeEntryId = (int)$capture->getPcTimeEntryId();
		self::assertGreaterThan(0, $pcTimeEntryId);

		$wire = $this->machine->serializeCapture($capture, self::ADMIN);
		self::assertSame(1, $wire['timeCaptureWireVersion']);
		self::assertSame($pcTimeEntryId, $wire['pcTimeEntryId']);
		self::assertSame('open', $wire['billingStatus']);
		self::assertNull($wire['conflictReason']);
		self::assertSame($pcTimeEntryId, $wire['project']['pcTimeEntryId']);
		self::assertSame('open', $wire['project']['billingStatus']);
		self::assertNull($wire['project']['conflictReason']);
		self::assertSame($projectName, $wire['project']['name']);
		self::assertSame($customerName, $wire['project']['customerName']);
		self::assertTrue($wire['project']['bookable']);
		self::assertSame('available', $wire['project']['identityState']);

		try {
			$this->machine->correctCapture(
				(int)$capture->getId(), self::ADMIN, (string)$capture->getUpdatedAt(), $workDate, 15,
				'r83 accounting fixture corrected', null, false, 'UTC'
			);
			self::fail('accounting removal without explicit confirmation must be denied');
		} catch (ValidationException $e) {
			self::assertContains('accounting_removal_not_allowed', $e->getErrors());
		}
		$unchanged = $this->captures->findById((int)$capture->getId());
		self::assertSame($pcTimeEntryId, (int)$unchanged->getPcTimeEntryId());
		self::assertSame((int)$project->getId(), (int)$unchanged->getPcProjectId());

		$corrected = $this->machine->correctCapture(
			(int)$capture->getId(), self::ADMIN, (string)$unchanged->getUpdatedAt(), $workDate, 15,
			'r83 accounting fixture corrected', null, true, 'UTC'
		);
		$reread = $this->captures->findById((int)$corrected->getId());
		self::assertNull($reread->getPcProjectId());
		self::assertNull($reread->getPcTimeEntryId());
		self::assertSame(TcTimeCaptures::SYNC_NONE, $reread->getSyncState());
		$links = $this->projectCheckBridge->inspectCaptureLinks(self::ADMIN, [$pcTimeEntryId]);
		self::assertSame('missing', $links[$pcTimeEntryId]['state'] ?? null, 'confirmed correction must delete the ProjectCheck entry through the facade');
	}
}
