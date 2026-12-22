<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Db\Attachment;
use OCA\Ticketcheck\Db\AttachmentMapper;
use OCA\Ticketcheck\Service\AttachmentDeliveryService;
use OCA\Ticketcheck\Service\MailAttachmentService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MailAttachmentServiceTest extends TestCase
{
	private function attachment(int $ticketId, int $commentId, string $name, int $size, string $mime = 'application/pdf'): Attachment
	{
		$a = new Attachment();
		$a->setTicketId($ticketId);
		$a->setCommentId($commentId);
		$a->setFileName($name);
		$a->setFileSize($size);
		$a->setMimeType($mime);
		$a->setFilePath('stored-' . $name);
		return $a;
	}

	private function service(
		array $rows,
		array $paths,
		string $enabled = 'yes',
		string $budget = '8388608',
		?callable $filesizeFn = null,
		?callable $readFn = null,
	): MailAttachmentService {
		$mapper = $this->createMock(AttachmentMapper::class);
		$mapper->method('findByCommentId')->willReturn($rows);
		$delivery = $this->createMock(AttachmentDeliveryService::class);
		$delivery->method('resolveFilesystemPath')->willReturnCallback(
			static fn (int $ticketId, Attachment $a) => $paths[spl_object_id($a)] ?? null
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use ($enabled, $budget): string {
				return match ($key) {
					MailAttachmentService::CONFIG_ENABLED => $enabled,
					MailAttachmentService::CONFIG_MAX_TOTAL_BYTES => $budget,
					default => $default,
				};
			}
		);
		return new MailAttachmentService(
			$mapper,
			$delivery,
			$config,
			$this->createMock(LoggerInterface::class),
			'ticketcheck',
			$filesizeFn,
			$readFn,
		);
	}

	/** @param list<Attachment> $rows */
	private function pathsFor(array $rows, string $dir): array
	{
		$paths = [];
		foreach ($rows as $row) {
			$paths[spl_object_id($row)] = $dir . '/' . $row->getFileName();
		}
		return $paths;
	}

	private function tmpDir(): string
	{
		$dir = sys_get_temp_dir() . '/tc-mailatt-' . bin2hex(random_bytes(4));
		mkdir($dir, 0700, true);
		return $dir;
	}

	public function testBudgetSplitsBundleAtCap(): void
	{
		// AC-1: two 5 MiB files, 8 MiB budget → first in, second omitted.
		$dir = $this->tmpDir();
		$rows = [
			$this->attachment(1, 9, 'a.pdf', 5 * 1024 * 1024),
			$this->attachment(1, 9, 'b.pdf', 5 * 1024 * 1024),
		];
		file_put_contents($dir . '/a.pdf', str_repeat('x', 5 * 1024 * 1024));
		file_put_contents($dir . '/b.pdf', str_repeat('y', 5 * 1024 * 1024));

		$out = $this->service($rows, $this->pathsFor($rows, $dir))->forComment(1, 9);

		self::assertCount(1, $out['items']);
		self::assertSame('a.pdf', $out['items'][0]['filename']);
		self::assertSame([['filename' => 'b.pdf', 'reason' => 'too_large']], $out['omitted']);
		self::assertLessThanOrEqual(8388608, $out['totalBytes']);
	}

	public function testForeignTicketRowIsDropped(): void
	{
		// AC-2 / NN-04: a row bound to another ticket is never read/returned.
		$row = $this->attachment(999, 9, 'other.pdf', 10);
		$reads = 0;
		$out = $this->service(
			[$row],
			[spl_object_id($row) => '/nonexistent'],
			'yes',
			'8388608',
			null,
			function () use (&$reads) { $reads++; return 'x'; }
		)->forComment(1, 9);
		self::assertSame([], $out['items']);
		self::assertSame([], $out['omitted']);
		self::assertSame(0, $reads);
	}

	public function testMissingFileIsOmittedUnavailable(): void
	{
		// AC-3: row exists, file doesn't → unavailable, rest still included.
		$dir = $this->tmpDir();
		$rows = [
			$this->attachment(1, 9, 'gone.pdf', 10),
			$this->attachment(1, 9, 'ok.pdf', 4),
		];
		file_put_contents($dir . '/ok.pdf', 'data');
		$out = $this->service($rows, $this->pathsFor($rows, $dir))->forComment(1, 9);
		self::assertCount(1, $out['items']);
		self::assertSame('ok.pdf', $out['items'][0]['filename']);
		self::assertSame([['filename' => 'gone.pdf', 'reason' => 'unavailable']], $out['omitted']);
	}

	public function testDisabledPolicyOmitsEverythingWithoutDiskReads(): void
	{
		// AC-4: toggle off → items=[], every row omitted 'disabled', no reads.
		$rows = [
			$this->attachment(1, 9, 'a.pdf', 10),
			$this->attachment(1, 9, 'b.pdf', 10),
		];
		$reads = 0;
		$out = $this->service($rows, [], 'no', '8388608', null, function () use (&$reads) { $reads++; return 'x'; })
			->forComment(1, 9);
		self::assertSame([], $out['items']);
		self::assertSame(0, $out['totalBytes']);
		self::assertSame([
			['filename' => 'a.pdf', 'reason' => 'disabled'],
			['filename' => 'b.pdf', 'reason' => 'disabled'],
		], $out['omitted']);
		self::assertSame(0, $reads);
	}

	public function testZeroBudgetBehavesAsDisabled(): void
	{
		$rows = [$this->attachment(1, 9, 'a.pdf', 10)];
		$out = $this->service($rows, [], 'yes', '0')->forComment(1, 9);
		self::assertSame([], $out['items']);
		self::assertSame([['filename' => 'a.pdf', 'reason' => 'disabled']], $out['omitted']);
	}

	public function testFilenameSanitizeStripsInjectionChars(): void
	{
		// AC-5: a hostile stored filename loses CR/LF/quotes on the way out.
		$dir = $this->tmpDir();
		$evil = "a\"\r\nBcc: victim@example.org.pdf";
		$rows = [$this->attachment(1, 9, $evil, 4)];
		file_put_contents($dir . '/f', 'data');
		$paths = [spl_object_id($rows[0]) => $dir . '/f'];
		$out = $this->service($rows, $paths)->forComment(1, 9);
		self::assertCount(1, $out['items']);
		$name = $out['items'][0]['filename'];
		self::assertStringNotContainsString("\r", $name);
		self::assertStringNotContainsString("\n", $name);
		self::assertStringNotContainsString('"', $name);
	}

	public function testOversizedFileIsSkippedBeforeRead(): void
	{
		// AC-6 / NN-06: size gate runs before file_get_contents — a file
		// larger than the budget is never read.
		$row = $this->attachment(1, 9, 'big.bin', 10 * 1024 * 1024);
		$paths = [spl_object_id($row) => '/virtual/big.bin'];
		$readCalls = 0;
		$out = $this->service(
			[$row],
			$paths,
			'yes',
			'8388608',
			static fn (string $p) => 10 * 1024 * 1024,
			function () use (&$readCalls) { $readCalls++; return 'x'; }
		)->forComment(1, 9);
		self::assertSame([], $out['items']);
		self::assertSame([['filename' => 'big.bin', 'reason' => 'too_large']], $out['omitted']);
		self::assertSame(0, $readCalls);
	}

	public function testDeletedBetweenSizeCheckAndReadIsUnavailable(): void
	{
		$row = $this->attachment(1, 9, 'race.pdf', 5);
		$paths = [spl_object_id($row) => '/virtual/race.pdf'];
		$out = $this->service(
			[$row],
			$paths,
			'yes',
			'8388608',
			static fn (string $p) => 5,
			static fn (string $p) => false,
		)->forComment(1, 9);
		self::assertSame([], $out['items']);
		self::assertSame([['filename' => 'race.pdf', 'reason' => 'unavailable']], $out['omitted']);
	}

	public function testGrownBetweenSizeCheckAndReadIsRechecked(): void
	{
		// TOCTOU: filesize() reports under budget but the read returns more
		// bytes than remain — the §13 contract is on strlen(data), so the
		// grown file must be omitted too_large, not shipped over budget.
		$row = $this->attachment(1, 9, 'grow.bin', 5);
		$paths = [spl_object_id($row) => '/virtual/grow.bin'];
		$out = $this->service(
			[$row],
			$paths,
			'yes',
			'8388608',
			static fn (string $p) => 5,
			static fn (string $p) => str_repeat('x', 9 * 1024 * 1024),
		)->forComment(1, 9);
		self::assertSame([], $out['items']);
		self::assertSame([['filename' => 'grow.bin', 'reason' => 'too_large']], $out['omitted']);
		self::assertSame(0, $out['totalBytes']);
	}

	public function testMimeIsResniffedFromBytes(): void
	{
		// Stored label says PDF, bytes say text — the sniffed value wins.
		$dir = $this->tmpDir();
		$rows = [$this->attachment(1, 9, 'a.pdf', 5, 'application/pdf')];
		file_put_contents($dir . '/a.pdf', 'plain text content here');
		$out = $this->service($rows, $this->pathsFor($rows, $dir))->forComment(1, 9);
		if (!function_exists('finfo_open')) {
			self::markTestSkipped('finfo unavailable');
		}
		self::assertSame('text/plain', $out['items'][0]['mime']);
	}
}
