<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Integration;

use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Db\Comment;
use OCA\Ticketcheck\Db\CommentMapper;
use OCA\Ticketcheck\Db\Ticket;
use OCA\Ticketcheck\Db\TicketMapper;
use OCA\Ticketcheck\Service\EmailService;
use OCP\IConfig;
use Test\TestCase;

/**
 * FM-05 E2E (email-attachment-fidelity): a real comment's attachment row +
 * real bytes on disk must leave as a MIME part on the captured mail —
 * full pipeline: mapper rows → MailAttachmentService → IMailer → MailHog.
 */
class CommentMailAttachmentIntegrationTest extends TestCase
{
	private IConfig $config;
	private TicketMapper $tickets;
	private CommentMapper $comments;
	private AttachmentMapper $attachments;

	/** @var list<int> */
	private array $ticketIds = [];
	/** @var list<int> */
	private array $commentIds = [];
	/** @var list<int> */
	private array $attachmentIds = [];
	/** @var list<string> */
	private array $createdDirs = [];
	/** @var array<string, string> */
	private array $previousConfig = [];

	private const CONFIG_KEYS = [
		'email_notifications_enabled',
		'email_attachments_enabled',
		'email_attachments_max_total_bytes',
		'external_customer_mail_enabled',
	];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped');
		}
		$this->config = \OC::$server->get(IConfig::class);
		$this->tickets = \OC::$server->get(TicketMapper::class);
		$this->comments = \OC::$server->get(CommentMapper::class);
		$this->attachments = \OC::$server->get(AttachmentMapper::class);
		foreach (self::CONFIG_KEYS as $key) {
			$this->previousConfig[$key] = $this->config->getAppValue('ticketcheck', $key, '__UNSET__');
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->attachmentIds as $id) {
			try { $this->attachments->delete($this->attachments->find($id)); } catch (\Throwable) {
			}
		}
		foreach ($this->commentIds as $id) {
			try { $this->comments->delete($this->comments->find($id)); } catch (\Throwable) {
			}
		}
		foreach ($this->ticketIds as $id) {
			try { $this->tickets->delete($this->tickets->find($id)); } catch (\Throwable) {
			}
		}
		foreach ($this->createdDirs as $dir) {
			foreach ((array)glob($dir . '/*') ?: [] as $f) {
				@unlink($f);
			}
			@rmdir($dir);
		}
		foreach ($this->previousConfig as $key => $value) {
			if ($value === '__UNSET__') {
				$this->config->deleteAppValue('ticketcheck', $key);
			} else {
				$this->config->setAppValue('ticketcheck', $key, $value);
			}
		}
		parent::tearDown();
	}

	public function testCommentNotificationMailsAttachmentEndToEnd(): void
	{
		$marker = 'E2EPDF' . bin2hex(random_bytes(6));
		$customer = 'e2e-mail-' . bin2hex(random_bytes(4)) . '@mailtest.de';

		$this->config->setAppValue('ticketcheck', 'email_notifications_enabled', 'yes');
		$this->config->setAppValue('ticketcheck', 'email_attachments_enabled', 'yes');
		$this->config->setAppValue('ticketcheck', 'email_attachments_max_total_bytes', '8388608');
		$this->config->setAppValue('ticketcheck', 'external_customer_mail_enabled', 'yes');

		$ticket = new Ticket();
		$ticket->setTicketNumber('E2E-' . bin2hex(random_bytes(4)));
		$ticket->setTitle('E2E attachment mail');
		$ticket->setDescription('E2E attachment mail');
		$ticket->setCustomerEmail($customer);
		$ticket->setCustomerName('E2E Customer');
		$ticket->setCategory(Ticket::CATEGORY_GENERAL);
		$ticket->setPriority(Ticket::PRIORITY_NORMAL);
		$ticket->setStatus(Ticket::STATUS_NEW);
		$ticket->setCreatedAt(new \DateTime());
		$ticket->setUpdatedAt(new \DateTime());
		$ticket->setCreatedBy('e2e-staff');
		$ticket->setCreatedByGuest(false);
		$ticket = $this->tickets->insert($ticket);
		$this->ticketIds[] = (int)$ticket->getId();

		$comment = new Comment();
		$comment->setTicketId((int)$ticket->getId());
		$comment->setUserId('e2e-staff');
		$comment->setAuthorName('E2E Agent');
		$comment->setAuthorEmail('agent@mailtest.de');
		$comment->setContent('Here is the report.');
		$comment->setIsInternal(false);
		$comment->setCreatedAt(new \DateTime());
		$comment = $this->comments->insert($comment);
		$this->commentIds[] = (int)$comment->getId();

		$bytes = "%PDF-1.4\n" . $marker . "\n%%EOF";
		$storedName = 'e2e-report.pdf';
		$dir = (string)$this->config->getSystemValue('datadirectory', '')
			. '/helpdesk_attachments/' . (int)$ticket->getId();
		if (!is_dir($dir)) {
			mkdir($dir, 0775, true);
		}
		$this->createdDirs[] = $dir;
		file_put_contents($dir . '/' . $storedName, $bytes);

		$attachment = new Attachment();
		$attachment->setTicketId((int)$ticket->getId());
		$attachment->setCommentId((int)$comment->getId());
		$attachment->setFilePath($storedName);
		$attachment->setFileName('report.pdf');
		$attachment->setFileSize(strlen($bytes));
		$attachment->setMimeType('application/pdf');
		$attachment->setUploadedBy('e2e-staff');
		$attachment->setUploadedAt(new \DateTime());
		$attachment = $this->attachments->insert($attachment);
		$this->attachmentIds[] = (int)$attachment->getId();

		$emailService = \OC::$server->get(EmailService::class);
		$report = null;
		$sent = $emailService->sendNewCommentNotification(
			$ticket,
			'E2E Agent',
			'Here is the report.',
			'e2e-staff',
			false,
			'agent@mailtest.de',
			(int)$comment->getId(),
			$report
		);

		self::assertTrue($sent, 'comment notification should send to the external customer leg');
		self::assertSame(['included' => ['report.pdf'], 'omitted' => []], $report);

		// The captured mail must carry the file as a real MIME part.
		$message = $this->findMailhogMessage($customer);
		self::assertNotNull($message, 'no mail to ' . $customer . ' captured by MailHog');

		$parts = $this->mimeParts($message);
		$pdfPart = null;
		foreach ($parts as $part) {
			$blob = json_encode($part['Headers'] ?? []);
			if (str_contains($blob, 'report.pdf')) {
				$pdfPart = $part;
				break;
			}
		}
		self::assertNotNull($pdfPart, 'no MIME part named report.pdf in captured mail');
		self::assertStringContainsString(
			$marker,
			base64_decode((string)($pdfPart['Body'] ?? ''), true) ?: (string)($pdfPart['Body'] ?? ''),
			'attachment part body does not contain the file bytes'
		);
	}

	/** @return array<string, mixed>|null */
	private function findMailhogMessage(string $to): ?array
	{
		for ($i = 0; $i < 20; $i++) {
			$json = @file_get_contents('http://mailhog:8025/api/v2/messages?limit=50');
			if ($json === false) {
				return null;
			}
			$data = json_decode($json, true);
			foreach (($data['items'] ?? []) as $item) {
				foreach (($item['To'] ?? []) as $rcpt) {
					if (($rcpt['Mailbox'] ?? '') . '@' . ($rcpt['Domain'] ?? '') === $to) {
						return $item;
					}
				}
			}
			usleep(250000);
		}
		return null;
	}

	public function testNamedEmailServiceFactoryWiresMailAttachments(): void
	{
		// ATLAS regression guard: the app resolves EmailService by the STRING
		// name 'EmailService' (explicit Application factory) while class-name
		// resolution autowires — the factory once missed the optional
		// MailAttachmentService param and silently shipped an always-empty
		// bundle in production while every test passed.
		$service = \OC::$server->get(\OCA\Ticketcheck\AppInfo\Application::class)
			->getContainer()
			->get('EmailService');
		$prop = new \ReflectionProperty($service, 'mailAttachments');
		$prop->setAccessible(true);
		self::assertInstanceOf(
			\OCA\Ticketcheck\Service\MailAttachmentService::class,
			$prop->getValue($service),
			"'EmailService' factory must wire MailAttachmentService — unit/class-name tests cannot see a missing factory arg"
		);
	}

	/**
	 * @param array<string, mixed> $message
	 * @return list<array<string, mixed>>
	 */
	private function mimeParts(array $message): array
	{
		$out = [];
		$walk = static function (array $node) use (&$walk, &$out): void {
			foreach (($node['MIME']['Parts'] ?? $node['Parts'] ?? []) as $part) {
				$out[] = $part;
				$walk($part);
			}
		};
		// MailHog puts the parsed MIME tree at the top level; `Content` holds
		// the raw body text.
		$walk($message['MIME'] ?? $message['Content'] ?? $message);
		return $out;
	}
}
