<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mime;

use OCA\Ticketcheck\Support\Mime\MimeKind;
use OCA\Ticketcheck\Support\Mime\MimePart;
use PHPUnit\Framework\TestCase;

/**
 * FM-01: the classification table is the single authority for "what is
 * this part?".
 */
class MimePartKindTest extends TestCase
{
	/** @param array<string,mixed> $overrides */
	private function part(array $overrides = []): MimePart
	{
		$type = (string)($overrides['type'] ?? 'text');
		$subtype = (string)($overrides['subtype'] ?? 'plain');
		$cid = (string)($overrides['cid'] ?? '');
		$disposition = (string)($overrides['disposition'] ?? '');
		$filename = (string)($overrides['filename'] ?? '');
		/** @var list<MimePart> $children */
		$children = (array)($overrides['children'] ?? []);

		return new MimePart(
			(string)($overrides['partId'] ?? '1'),
			$type,
			$subtype,
			MimePart::classify($type, $subtype, $cid, $disposition, $filename),
			(array)($overrides['params'] ?? []),
			$cid,
			$disposition,
			(string)($overrides['encoding'] ?? '7bit'),
			(int)($overrides['size'] ?? 10),
			$filename,
			(string)($overrides['charset'] ?? ''),
			$children,
			$overrides['error'] ?? null,
			(string)($overrides['rawBody'] ?? ''),
		);
	}

	public function testClassificationTableRowsOneToEight(): void
	{
		// 1 multipart container
		self::assertSame(MimeKind::CONTAINER, $this->part(['type' => 'multipart', 'subtype' => 'mixed'])->kind());
		// 2 message/* forward
		self::assertSame(MimeKind::FORWARD, $this->part(['type' => 'message', 'subtype' => 'rfc822'])->kind());
		self::assertSame(MimeKind::FORWARD, $this->part(['type' => 'message', 'subtype' => 'partial', 'filename' => 'x.eml'])->kind());
		// 3 CID referenced inline resource
		self::assertSame(MimeKind::EMBEDDED, $this->part(['type' => 'image', 'subtype' => 'png', 'cid' => 'logo@x'])->kind());
		// 4 named or attachment-disposition part
		self::assertSame(MimeKind::FILE, $this->part(['type' => 'application', 'subtype' => 'pdf', 'filename' => 'a.pdf'])->kind());
		self::assertSame(MimeKind::FILE, $this->part(['type' => 'application', 'subtype' => 'octet-stream', 'disposition' => 'attachment'])->kind());
		// 5 calendar
		self::assertSame(MimeKind::CALENDAR, $this->part(['type' => 'text', 'subtype' => 'calendar'])->kind());
		self::assertSame(MimeKind::CALENDAR, $this->part(['type' => 'application', 'subtype' => 'ics'])->kind());
		// 6 plain / unknown-empty
		self::assertSame(MimeKind::BODY_TEXT, $this->part(['type' => 'text', 'subtype' => 'plain'])->kind());
		self::assertSame(MimeKind::BODY_TEXT, $this->part(['type' => '', 'subtype' => ''])->kind());
		// 7 html
		self::assertSame(MimeKind::BODY_HTML, $this->part(['type' => 'text', 'subtype' => 'html'])->kind());
		// 8 everything else
		self::assertSame(MimeKind::EMBEDDED, $this->part(['type' => 'application', 'subtype' => 'octet-stream'])->kind());
	}

	public function testSpecificWaveZeroCases(): void
	{
		self::assertSame(MimeKind::EMBEDDED, $this->part(['type' => 'image', 'subtype' => 'png', 'cid' => 'i@x', 'disposition' => 'inline'])->kind());
		self::assertSame(MimeKind::FORWARD, $this->part(['type' => 'message', 'subtype' => 'rfc822', 'disposition' => 'inline'])->kind());
		self::assertSame(MimeKind::FORWARD, $this->part(['type' => 'message', 'subtype' => 'rfc822', 'disposition' => 'attachment'])->kind());
		self::assertSame(MimeKind::FILE, $this->part(['type' => 'image', 'subtype' => 'jpeg', 'filename' => 'IMG_0001.jpg', 'disposition' => 'inline'])->kind());
		self::assertSame(MimeKind::FILE, $this->part(['type' => 'text', 'subtype' => 'plain', 'disposition' => 'attachment', 'filename' => 'notes.txt'])->kind());
		// CID + filename stays embedded (Wave 0 parity; quirk tracked in BQ-2).
		self::assertSame(MimeKind::EMBEDDED, $this->part(['type' => 'image', 'subtype' => 'png', 'cid' => 'i@x', 'filename' => 'logo.png'])->kind());
		// ...but an explicit attachment disposition wins over the CID.
		self::assertSame(MimeKind::FILE, $this->part(['type' => 'application', 'subtype' => 'pdf', 'cid' => 'i@x', 'disposition' => 'attachment', 'filename' => 'doc.pdf'])->kind());
	}

	public function testKindPredicates(): void
	{
		self::assertTrue($this->part(['type' => 'multipart', 'subtype' => 'mixed'])->isContainer());
		self::assertTrue($this->part(['type' => 'text', 'subtype' => 'plain'])->isBodyText());
		self::assertTrue($this->part(['type' => 'text', 'subtype' => 'html'])->isBodyHtml());
		self::assertTrue($this->part(['type' => 'application', 'subtype' => 'pdf', 'filename' => 'a.pdf'])->isFile());
		self::assertTrue($this->part(['type' => 'image', 'subtype' => 'png', 'cid' => 'i@x'])->isEmbedded());
		self::assertTrue($this->part(['type' => 'text', 'subtype' => 'calendar'])->isCalendar());
		self::assertTrue($this->part(['type' => 'message', 'subtype' => 'rfc822'])->isForward());
	}

	public function testUnknownTypeStillYieldsAKindAndNeverThrows(): void
	{
		foreach ([['weird', 'thing'], ['', 'thing'], ['text', ''], ['application', '']] as [$type, $subtype]) {
			$kind = MimePart::classify($type, $subtype, '', '', '');
			self::assertContains($kind, MimeKind::LEAVES, "{$type}/{$subtype}");
		}
	}

	public function testLeavesAreDocumentOrderDepthFirst(): void
	{
		$inner = $this->part([
			'type' => 'multipart', 'subtype' => 'alternative', 'partId' => '1',
			'children' => [
				$this->part(['partId' => '1.1', 'rawBody' => 'plain']),
				$this->part(['partId' => '1.2', 'type' => 'text', 'subtype' => 'html', 'rawBody' => '<p>html</p>']),
			],
		]);
		$forward = $this->part([
			'partId' => '2', 'type' => 'message', 'subtype' => 'rfc822',
			'children' => [$this->part(['partId' => '2.1'])],
		]);
		$root = $this->part(['partId' => '', 'type' => 'multipart', 'subtype' => 'mixed', 'children' => [$inner, $forward]]);

		self::assertSame(['1.1', '1.2', '2'], array_map(static fn (MimePart $p): string => $p->partId(), $root->leaves()));
	}

	public function testAccessorsExposeTheContract(): void
	{
		$part = $this->part([
			'partId' => '2.1', 'type' => 'text', 'subtype' => 'plain',
			'params' => ['charset' => 'utf-8'], 'encoding' => 'base64',
			'size' => 1234, 'filename' => 'f.txt', 'disposition' => 'attachment',
			'cid' => 'c@x', 'charset' => 'utf-8',
		]);
		self::assertSame('2.1', $part->partId());
		self::assertSame('text', $part->type());
		self::assertSame('plain', $part->subtype());
		self::assertSame('f.txt', $part->filename());
		self::assertSame('c@x', $part->cid());
		self::assertSame('attachment', $part->disposition());
		self::assertSame('base64', $part->encoding());
		self::assertSame(1234, $part->declaredSize());
		self::assertSame('utf-8', $part->charset());
		self::assertSame(['charset' => 'utf-8'], $part->params());
		self::assertSame([], $part->children());
		self::assertNull($part->error());
	}

	public function testDepth(): void
	{
		$leaf = $this->part(['partId' => '1.2.1']);
		$mid = $this->part(['partId' => '1.2', 'type' => 'multipart', 'subtype' => 'alternative', 'children' => [$leaf]]);
		$root = $this->part(['partId' => '', 'type' => 'multipart', 'subtype' => 'mixed', 'children' => [$mid]]);
		self::assertSame(2, $root->depth());
		self::assertSame(0, $leaf->depth());
	}
}
