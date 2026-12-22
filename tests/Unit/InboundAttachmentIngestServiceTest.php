<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Service\AttachmentUploadService;
use OCA\Ticketcheck\Service\InboundAttachmentIngestService;
use OCA\Ticketcheck\Service\TicketService;
use OCA\Ticketcheck\Support\Mime\MimePart;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class InboundAttachmentIngestServiceTest extends TestCase
{
	private function service(?AttachmentUploadService $upload = null): InboundAttachmentIngestService
	{
		return new InboundAttachmentIngestService(
			$upload ?? $this->createMock(AttachmentUploadService::class),
			$this->createMock(TicketService::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function part(array $overrides = []): MimePart
	{
		$data = array_merge([
			'partId' => '2',
			'filename' => 'a.pdf',
			'size' => 1000,
			'encoding' => 'base64',
			'disposition' => '',
			'type' => 'application',
			'subtype' => 'pdf',
			'cid' => '',
		], $overrides);

		return new MimePart(
			(string)$data['partId'],
			(string)$data['type'],
			(string)$data['subtype'],
			MimePart::classify(
				(string)$data['type'],
				(string)$data['subtype'],
				(string)$data['cid'],
				(string)$data['disposition'],
				(string)$data['filename'],
			),
			[],
			(string)$data['cid'],
			(string)$data['disposition'],
			(string)$data['encoding'],
			(int)$data['size'],
			(string)$data['filename'],
			'',
		);
	}

	// ---------- planFetch ----------

	public function testPlanFetchAccountsBase64Inflation(): void
	{
		// Decoded 12MiB → ~16MiB wire. 12MiB+ε base64 must exceed the part cap
		// even though the declared size is under it.
		$max = InboundAttachmentIngestService::MAX_PART_WIRE_BYTES;
		$plan = InboundAttachmentIngestService::planFetch([
			$this->part(['size' => (int)($max * 0.76)]), // decoded < cap, wire > cap
		]);
		self::assertSame('part_too_large', $plan['rejected'][0]['reason']);
		self::assertSame([], $plan['fetch']);
	}

	public function testPlanFetchRespectsPartCountCap(): void
	{
		$parts = [];
		for ($i = 0; $i < 12; $i++) {
			$parts[] = $this->part(['partId' => (string)($i + 2), 'size' => 10]);
		}
		$plan = InboundAttachmentIngestService::planFetch($parts);
		self::assertCount(InboundAttachmentIngestService::MAX_PARTS, $plan['fetch']);
		self::assertCount(12 - InboundAttachmentIngestService::MAX_PARTS, $plan['rejected']);
		self::assertSame('too_many', $plan['rejected'][0]['reason']);
	}

	public function testPlanFetchRespectsMessageCap(): void
	{
		// Decoded 9MiB → ~12MiB wire each (under the 16MiB part cap).
		// 3 × 12MiB = 36MiB fits the 40MiB message cap; a 4th exceeds it.
		$each = 9 * 1024 * 1024;
		$plan = InboundAttachmentIngestService::planFetch([
			$this->part(['partId' => '2', 'size' => $each]),
			$this->part(['partId' => '3', 'size' => $each]),
			$this->part(['partId' => '4', 'size' => $each]),
			$this->part(['partId' => '5', 'size' => $each]),
		]);
		self::assertCount(3, $plan['fetch']);
		self::assertSame('message_too_large', $plan['rejected'][0]['reason']);
	}

	public function testPlanFetchIgnoresMissingFilename(): void
	{
		// FM-02 AC-2: unnamed parts are ignored — never fetched under a
		// synthetic `attachment-N.bin` name and never counted as rejections.
		$plan = InboundAttachmentIngestService::planFetch([$this->part(['filename' => '', 'disposition' => 'attachment'])]);
		self::assertSame([], $plan['fetch']);
		self::assertSame([], $plan['rejected']);
		self::assertSame([['partId' => '2', 'reason' => 'unnamed']], $plan['ignored']);
	}

	public function testPlanFetchIgnoresEmptyParts(): void
	{
		$plan = InboundAttachmentIngestService::planFetch([$this->part(['size' => 0])]);
		self::assertSame([], $plan['fetch']);
		self::assertSame([], $plan['rejected']);
		self::assertSame([['partId' => '2', 'reason' => 'empty']], $plan['ignored']);
	}

	public function testPlanFetchIgnoredPartsDoNotConsumeCaps(): void
	{
		// Ignored leaves must not eat the part/message budgets for real files.
		$parts = [$this->part(['partId' => '2', 'filename' => '', 'disposition' => 'attachment'])];
		for ($i = 0; $i < InboundAttachmentIngestService::MAX_PARTS; $i++) {
			$parts[] = $this->part(['partId' => (string)($i + 3), 'filename' => "f{$i}.pdf"]);
		}
		$plan = InboundAttachmentIngestService::planFetch($parts);
		self::assertCount(InboundAttachmentIngestService::MAX_PARTS, $plan['fetch']);
		self::assertSame([], $plan['rejected']);
	}

	public function testPlanFetchSanitizesFilename(): void
	{
		$plan = InboundAttachmentIngestService::planFetch([$this->part(['filename' => '../../etc/passwd'])]);
		self::assertSame('passwd', $plan['fetch'][0]['name']);
	}

	/** T-05: CRLF in a filename never reaches a fetch entry or a log. */
	public function testPlanFetchStripsCrlfFromFilename(): void
	{
		$plan = InboundAttachmentIngestService::planFetch([
			$this->part(['filename' => "evil\r\nX-Injected: 1.pdf"]),
		]);
		self::assertCount(1, $plan['fetch']);
		self::assertStringNotContainsString("\r", $plan['fetch'][0]['name']);
		self::assertStringNotContainsString("\n", $plan['fetch'][0]['name']);
	}

	/** US-02-AC1: 10 embedded images + 1 named PDF → fetch = [PDF]. */
	public function testPlanFetchNeverFetchesEmbeddedImages(): void
	{
		$parts = [];
		for ($i = 0; $i < 10; $i++) {
			$parts[] = $this->part([
				'partId' => (string)($i + 2),
				'type' => 'image',
				'subtype' => 'png',
				'filename' => '',
				'cid' => 'img' . $i . '@x',
				'disposition' => 'inline',
				'size' => 100,
			]);
		}
		$parts[] = $this->part(['partId' => '12', 'filename' => 'beleg.pdf', 'size' => 1000]);

		$plan = InboundAttachmentIngestService::planFetch($parts);
		self::assertSame(['beleg.pdf'], array_map(static fn (array $f): string => $f['name'], $plan['fetch']));
		self::assertSame('12', $plan['fetch'][0]['partId']);
		self::assertSame([], $plan['ignored']);
		self::assertSame([], $plan['rejected']);
	}

	/** US-02-AC4: a fetch failure is named and logged without content. */
	public function testPrepareLogsFetchFailureContext(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')
			->with('Inbound attachment fetch failed', self::callback(static function (array $ctx): bool {
				return $ctx['uid'] === 7
					&& $ctx['partId'] === '2'
					&& $ctx['name'] === 'a.txt'
					&& $ctx['declared_size'] === 10
					&& !array_key_exists('body', $ctx);
			}));
		$svc = new InboundAttachmentIngestService(
			$this->createMock(AttachmentUploadService::class),
			$this->createMock(TicketService::class),
			$logger,
		);
		$out = $svc->prepare(7, [
			['partId' => '2', 'encoding' => 'base64', 'size' => 10, 'name' => 'a.txt', 'inline' => false],
		], static fn () => null);
		self::assertSame([], $out['valid']);
		self::assertSame('fetch_failed', $out['rejected'][0]['reason']);
	}

	// ---------- decodeToTempFile ----------

	public function testDecodeBase64(): void
	{
		$tmp = InboundAttachmentIngestService::decodeToTempFile(base64_encode('payload-data'), 'base64');
		self::assertIsString($tmp);
		self::assertSame('payload-data', file_get_contents($tmp));
		unlink($tmp);
	}

	public function testDecodeBase64HandlesWireNoise(): void
	{
		// IMAP literals may fold base64 with whitespace — decoder must strip it.
		$b64 = base64_encode(str_repeat('x', 5000));
		$folded = implode("\r\n", str_split($b64, 76));
		$tmp = InboundAttachmentIngestService::decodeToTempFile($folded, 'base64');
		self::assertIsString($tmp);
		self::assertSame(str_repeat('x', 5000), file_get_contents($tmp));
		unlink($tmp);
	}

	public function testDecodeQuotedPrintable(): void
	{
		$tmp = InboundAttachmentIngestService::decodeToTempFile('Hello=20World=3D', 'quoted-printable');
		self::assertIsString($tmp);
		self::assertSame('Hello World=', file_get_contents($tmp));
		unlink($tmp);
	}

	public function testDecodeRawPassthrough(): void
	{
		$tmp = InboundAttachmentIngestService::decodeToTempFile('raw-bytes', '7bit');
		self::assertIsString($tmp);
		self::assertSame('raw-bytes', file_get_contents($tmp));
		unlink($tmp);
	}

	// ---------- prepare ----------

	public function testPrepareRejectsFetchFailures(): void
	{
		$upload = $this->createMock(AttachmentUploadService::class);
		$out = $this->service($upload)->prepare(1, [
			['partId' => '2', 'encoding' => 'base64', 'size' => 10, 'name' => 'a.txt', 'inline' => false],
		], static fn () => null);
		self::assertSame([], $out['valid']);
		self::assertSame('fetch_failed', $out['rejected'][0]['reason']);
	}

	public function testPrepareValidatesThroughUploadService(): void
	{
		$upload = $this->createMock(AttachmentUploadService::class);
		$upload->expects(self::once())->method('validateUploadedFile')
			->willReturn(['success' => false, 'message' => 'mime_rejected']);
		$out = $this->service($upload)->prepare(1, [
			['partId' => '2', 'encoding' => '7bit', 'size' => 3, 'name' => 'evil.php', 'inline' => false],
		], static fn () => 'php');
		self::assertSame([], $out['valid']);
		self::assertSame('mime_rejected', $out['rejected'][0]['reason']);
	}

	public function testPrepareKeepsValidFile(): void
	{
		$upload = $this->createMock(AttachmentUploadService::class);
		$upload->method('validateUploadedFile')->willReturn([
			'success' => true, 'originalName' => 'a.txt', 'mimeType' => 'text/plain',
		]);
		$svc = $this->service($upload);
		$out = $svc->prepare(1, [
			['partId' => '2', 'encoding' => 'base64', 'size' => 5, 'name' => 'a.txt', 'inline' => false],
		], static fn () => base64_encode('hello'));
		self::assertCount(1, $out['valid']);
		self::assertSame('hello', file_get_contents($out['valid'][0]['tmp']));
		self::assertSame('a.txt', $out['valid'][0]['name']);
		$svc->cleanup($out['valid']);
		self::assertFileDoesNotExist($out['valid'][0]['tmp']);
	}
}
