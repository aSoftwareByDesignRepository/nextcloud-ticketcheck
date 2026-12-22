<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\GuestIdentity;
use OCA\Ticketcheck\Db\GuestIdentityMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Service\AttachmentCleanupService;
use OCA\Ticketcheck\Service\GuestIdentityService;
use OCA\Ticketcheck\Service\MergeService;
use OCA\Ticketcheck\Service\PortalActorResolver;
use OCA\Ticketcheck\Service\TicketService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use Test\TestCase;

/**
 * PM-09 contract test: every attachment deletion path removes the row AND the
 * bytes; merge keeps exactly one row per file; identity erase removes only the
 * erased identity's uploads (BQ-W5-2); the orphan sweep reports but never
 * deletes without an explicit call (BQ-W5-1).
 */
final class AttachmentLifecycleContractTest extends TestCase
{
	private TicketService $tickets;
	private AttachmentMapper $attachments;
	private AttachmentCleanupService $cleanup;
	private MergeService $merge;
	private GuestIdentityService $identitiesService;
	private GuestIdentityMapper $identities;
	private IConfig $config;
	/** @var list<int> */
	private array $ticketIds = [];
	/** @var array<string,string> */
	private array $accessSnapshot = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$appManager = \OC::$server->get(\OCP\App\IAppManager::class);
		if (!$appManager->isEnabledForUser('ticketcheck')) {
			\OC::$server->get(\OC\Installer::class)->installApp('ticketcheck');
			$appManager->enableApp('ticketcheck');
		}
		$ms = new \OC\DB\MigrationService('ticketcheck', \OC::$server->get(\OC\DB\Connection::class));
		$ms->migrate('latest');

		$this->tickets = \OC::$server->get(TicketService::class);
		$this->attachments = \OC::$server->get(AttachmentMapper::class);
		$this->cleanup = \OC::$server->get(AttachmentCleanupService::class);
		$this->merge = \OC::$server->get(MergeService::class);
		$this->identitiesService = \OC::$server->get(GuestIdentityService::class);
		$this->identities = \OC::$server->get(GuestIdentityMapper::class);
		$this->config = \OC::$server->get(IConfig::class);

		$user = \OC::$server->get(IUserManager::class)->get('admin');
		self::assertNotNull($user, 'admin user must exist for the lifecycle proof');
		\OC_User::setIncognitoMode(false);
		\OC::$server->get(IUserSession::class)->setUser($user);

		// Permission state is process-global and other integration classes flip
		// the access door; pin a permissive baseline for this contract test.
		$appConfig = \OC::$server->get(\OCP\IAppConfig::class);
		foreach (['app_access_helpdesk_admins', 'app_access_helpdesk_agents', 'app_access_helpdesk_customers', 'app_access_extra_groups'] as $key) {
			$this->accessSnapshot[$key] = $appConfig->getValueString('ticketcheck', $key, 'yes');
		}
		$appConfig->setValueString('ticketcheck', 'app_access_helpdesk_admins', 'yes');
		$appConfig->setValueString('ticketcheck', 'app_access_helpdesk_agents', 'yes');
		$appConfig->setValueString('ticketcheck', 'app_access_helpdesk_customers', 'yes');
		$appConfig->setValueString('ticketcheck', 'app_access_extra_groups', '');
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server)) {
			$appConfig = \OC::$server->get(\OCP\IAppConfig::class);
			foreach ($this->accessSnapshot as $key => $value) {
				$appConfig->setValueString('ticketcheck', $key, $value);
			}
			\OC::$server->get(IUserSession::class)->setUser(null);
			\OC_User::setIncognitoMode(true);
			$purge = new \ReflectionMethod(TicketService::class, 'purgeTicketRowAndDependencies');
			foreach ($this->ticketIds as $id) {
				try {
					$purge->invoke($this->tickets, $id);
				} catch (\Throwable) {
				}
			}
		}
		parent::tearDown();
	}

	private function createTicket(string $title): Ticket
	{
		$ticket = $this->tickets->createTicketFromEmail([
			'title' => $title,
			'description' => 'Lifecycle contract.',
			'customer_email' => 'lifecycle-' . bin2hex(random_bytes(4)) . '@example.com',
			'customer_name' => 'Lifecycle Customer',
		]);
		$this->ticketIds[] = (int)$ticket->getId();
		return $ticket;
	}

	private function addFile(int $ticketId, string $name, ?int $commentId = null, string $uploadedBy = 'inbound-email'): Attachment
	{
		$tmp = tempnam(sys_get_temp_dir(), 'tc_life_');
		self::assertIsString($tmp);
		$bytes = 'bytes-of-' . $name . '-' . bin2hex(random_bytes(4));
		file_put_contents($tmp, $bytes);

		return $this->tickets->addAttachmentFromEmail(
			$ticketId,
			$tmp,
			$name,
			strlen($bytes),
			'application/pdf',
			$commentId,
			$uploadedBy,
		);
	}

	private function storedPath(Attachment $attachment): string
	{
		$dataDir = (string)$this->config->getSystemValue('datadirectory', '');
		$file = basename((string)$attachment->getFilePath());
		if ($attachment->getCommentId() !== null && !is_file($dataDir . '/helpdesk_attachments/' . $attachment->getTicketId() . '/' . $file)) {
			return $dataDir . '/helpdesk_attachments/comments/' . $attachment->getCommentId() . '/' . $file;
		}
		return $dataDir . '/helpdesk_attachments/' . $attachment->getTicketId() . '/' . $file;
	}

	private function rowExists(int $id): bool
	{
		try {
			$this->attachments->find($id);
			return true;
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return false;
		}
	}

	private function assertGone(Attachment $attachment, string $label): void
	{
		self::assertFalse($this->rowExists((int)$attachment->getId()), $label . ': row');
		self::assertFileDoesNotExist($this->storedPath($attachment), $label . ': file');
	}

	private function assertKept(Attachment $attachment, string $label): void
	{
		self::assertTrue($this->rowExists((int)$attachment->getId()), $label . ': row');
		self::assertFileExists($this->storedPath($attachment), $label . ': file');
	}

	// ---------- deletion paths ----------

	public function testAttachmentDeleteRemovesRowAndFile(): void
	{
		$ticket = $this->createTicket('Attachment delete');
		$attachment = $this->addFile((int)$ticket->getId(), 'single.pdf');
		self::assertFileExists($this->storedPath($attachment));

		$this->tickets->deleteAttachment((int)$ticket->getId(), (int)$attachment->getId(), null);

		$this->assertGone($attachment, 'attachment delete');
	}

	public function testCommentDeleteRemovesBoundAttachmentRowAndFile(): void
	{
		$ticket = $this->createTicket('Comment delete');
		$ticketId = (int)$ticket->getId();
		$comment = $this->tickets->addCommentFromEmail($ticketId, 'body', (string)$ticket->getCustomerEmail(), 'Customer', 'lifecycle-' . bin2hex(random_bytes(4)));
		$attachment = $this->addFile($ticketId, 'comment.pdf', (int)$comment->getId());
		self::assertFileExists($this->storedPath($attachment));

		$this->tickets->deleteComment($ticketId, (int)$comment->getId());

		$this->assertGone($attachment, 'comment delete');
	}

	public function testTicketDeleteRemovesEveryRowAndFile(): void
	{
		$ticket = $this->createTicket('Ticket delete');
		$ticketId = (int)$ticket->getId();
		$a1 = $this->addFile($ticketId, 't1.pdf');
		$a2 = $this->addFile($ticketId, 't2.pdf');
		$paths = [$this->storedPath($a1), $this->storedPath($a2)];

		$this->tickets->deleteTicket($ticketId);

		self::assertFalse($this->rowExists((int)$a1->getId()));
		self::assertFalse($this->rowExists((int)$a2->getId()));
		foreach ($paths as $path) {
			self::assertFileDoesNotExist($path);
		}
		$this->ticketIds = array_values(array_diff($this->ticketIds, [$ticketId]));
	}

	// ---------- merge / move ----------

	public function testMergeKeepsExactlyOneRowAndFilePerAttachment(): void
	{
		$source = $this->createTicket('Merge source');
		$target = $this->createTicket('Merge target');
		$attachment = $this->addFile((int)$source->getId(), 'merged.pdf');
		$bytes = file_get_contents($this->storedPath($attachment));
		self::assertIsString($bytes);

		// The two real legs MergeService::mergeTicketsLocked composes: bytes are
		// copied to the target before the DB transaction, then rows move. The
		// full method is authorization-gated on ambient admin state (proven
		// separately by MergeAndSplitWorkflowGuardTest), so drive its legs.
		$copy = new \ReflectionMethod(MergeService::class, 'copyAttachmentFiles');
		$copied = $copy->invoke($this->merge, (int)$source->getId(), (int)$target->getId());
		self::assertCount(1, $copied);
		$moved = $this->attachments->moveToTicket((int)$source->getId(), (int)$target->getId());
		self::assertSame(1, $moved);

		$rows = array_values(array_filter(
			$this->attachments->findByTicketId((int)$target->getId()),
			static fn (Attachment $a): bool => $a->getFileName() === 'merged.pdf'
		));
		self::assertCount(1, $rows, 'exactly one row after merge');
		self::assertSame([], $this->attachments->findByTicketId((int)$source->getId()), 'source rows moved');

		$targetDir = dirname($this->storedPath($rows[0]));
		$files = array_values(array_diff(scandir($targetDir) ?: [], ['.', '..']));
		self::assertCount(1, $files, 'exactly one file after merge');
		self::assertSame($bytes, file_get_contents($targetDir . '/' . $files[0]));
	}

	// ---------- storage report + explicit sweep (BQ-W5-1) ----------

	public function testStorageReportIsReadOnlyAndSweepDeletesOnlyOnExplicitCall(): void
	{
		$ticket = $this->createTicket('Storage report');
		$ticketId = (int)$ticket->getId();
		$kept = $this->addFile($ticketId, 'kept.pdf');
		$dir = dirname($this->storedPath($kept));
		$old = $dir . '/orphan-old-' . bin2hex(random_bytes(4)) . '.bin';
		$young = $dir . '/orphan-young-' . bin2hex(random_bytes(4)) . '.bin';
		file_put_contents($old, str_repeat('o', 100));
		touch($old, time() - 3 * 3600);
		file_put_contents($young, str_repeat('y', 50));

		$report = $this->cleanup->storageReport(500, $ticketId);
		self::assertGreaterThanOrEqual(2, $report['files_without_rows']);
		self::assertGreaterThanOrEqual(150, $report['orphan_bytes']);
		// Report-only: nothing deleted.
		self::assertFileExists($old);
		self::assertFileExists($young);

		$sweep = $this->cleanup->deleteOrphanFiles(7200, 500, $ticketId);
		self::assertSame(1, $sweep['deleted']);
		self::assertSame(1, $sweep['skipped_young']);
		self::assertFileDoesNotExist($old);
		self::assertFileExists($young, 'young files are in-flight guarded');
		self::assertFileExists($this->storedPath($kept), 'referenced files are never swept');

		$this->cleanup->deleteOrphanFiles(0, 500, $ticketId);
		self::assertFileDoesNotExist($young);
	}

	public function testRowsWithoutFilesAreReportedButNeverDeletedByTheSweep(): void
	{
		$ticket = $this->createTicket('Missing file');
		$ticketId = (int)$ticket->getId();
		$attachment = $this->addFile($ticketId, 'missing.pdf');
		unlink($this->storedPath($attachment));

		$report = $this->cleanup->storageReport(500, $ticketId);
		self::assertSame(1, $report['rows']);
		self::assertSame(1, $report['rows_missing_files']);

		$this->cleanup->deleteOrphanFiles(0, 500, $ticketId);
		self::assertTrue($this->rowExists((int)$attachment->getId()), 'a row is never deleted by the orphan sweep');
	}

	// ---------- identity erase (BQ-W5-2) ----------

	public function testIdentityEraseDeletesOnlyItsOwnUploads(): void
	{
		$identity = new GuestIdentity();
		$identity->setEmail('erase-' . bin2hex(random_bytes(4)) . '@example.com');
		$identity->setDisplayName('Erase Me');
		$identity->setStatus('active');
		$identity->setCreatedAt(new \DateTime());
		$identity->setUpdatedAt(new \DateTime());
		$identity->setCreatedBy('contract-test');
		$identity = $this->identities->insert($identity);
		$identityId = (int)$identity->getId();
		$actor = PortalActorResolver::actorForIdentity($identityId);

		$ticket = $this->createTicket('Identity erase');
		$ticketId = (int)$ticket->getId();
		$mine = $this->addFile($ticketId, 'mine.pdf', null, $actor);
		$other = $this->addFile($ticketId, 'other.pdf', null, 'staff-uploader');
		self::assertFileExists($this->storedPath($mine));

		$this->identitiesService->erase($identityId, 'admin');

		$this->assertGone($mine, 'identity upload erased');
		$this->assertKept($other, 'other uploader kept');
	}
}
