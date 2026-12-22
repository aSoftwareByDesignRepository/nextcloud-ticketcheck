<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\SafeFilenameService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

class AttachmentDeliveryServiceTest extends TestCase
{
	private string $dataDir;

	protected function setUp(): void
	{
		$this->dataDir = sys_get_temp_dir() . '/tc-delivery-' . uniqid();
		mkdir($this->dataDir . '/helpdesk_attachments/7', 0777, true);
		mkdir($this->dataDir . '/outside', 0777, true);
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->dataDir));
	}

	private function service(string $dataDir = ''): AttachmentDeliveryService
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')
			->with('datadirectory', '')
			->willReturn($dataDir === '' ? $this->dataDir : $dataDir);
		return new AttachmentDeliveryService($config, new SafeFilenameService());
	}

	private function attachment(string $storedPath): Attachment
	{
		$a = new Attachment();
		$a->setTicketId(7);
		$a->setFilePath($storedPath);
		return $a;
	}

	public function testRealFileResolves(): void
	{
		file_put_contents($this->dataDir . '/helpdesk_attachments/7/report.pdf', 'x');
		$resolved = $this->service()->resolveFilesystemPath(7, $this->attachment('report.pdf'));
		self::assertSame(realpath($this->dataDir . '/helpdesk_attachments/7/report.pdf'), $resolved);
	}

	// T-02/NN-04: a planted symlink inside the ticket dir pointing outside it
	// survives basename() — containment must reject it.
	public function testSymlinkEscapingDirIsRejected(): void
	{
		file_put_contents($this->dataDir . '/outside/secret.txt', 'secret');
		symlink($this->dataDir . '/outside/secret.txt', $this->dataDir . '/helpdesk_attachments/7/evil.pdf');
		self::assertNull($this->service()->resolveFilesystemPath(7, $this->attachment('evil.pdf')));
	}

	public function testTraversalInStoredPathIsRejected(): void
	{
		file_put_contents($this->dataDir . '/outside/secret.txt', 'secret');
		self::assertNull($this->service()->resolveFilesystemPath(7, $this->attachment('../../outside/secret.txt')));
	}

	public function testMissingFileAndEmptyDatadirReturnNull(): void
	{
		self::assertNull($this->service()->resolveFilesystemPath(7, $this->attachment('ghost.pdf')));
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturn('');
		$svc = new AttachmentDeliveryService($config, new SafeFilenameService());
		self::assertNull($svc->resolveFilesystemPath(7, $this->attachment('report.pdf')));
	}
}
