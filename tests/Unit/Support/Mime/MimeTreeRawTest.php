<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mime;

use OCA\Ticketcheck\Support\MailToText;
use OCA\Ticketcheck\Support\Mime\MimeKind;
use OCA\Ticketcheck\Support\Mime\MimePart;
use OCA\Ticketcheck\Support\Mime\MimeTree;
use PHPUnit\Framework\TestCase;

/**
 * FM-03: raw MIME blob → typed tree, with the pre-W2 MailToText outcomes
 * frozen in the reviewed snapshot.
 */
class MimeTreeRawTest extends TestCase
{
	/** @return array<string, array<string, mixed>> */
	private static function snapshot(): array
	{
		$raw = file_get_contents(__DIR__ . '/../../../Fixtures/Mime/legacy-parity.json');
		self::assertIsString($raw);
		$data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($data['mailToText'] ?? null);

		return $data['mailToText'];
	}

	public function testEveryMailToTextFixtureKeepsItsOutcome(): void
	{
		foreach (self::snapshot() as $name => $fixture) {
			$raw = base64_decode((string)$fixture['rawB64'], true);
			self::assertIsString($raw, $name);
			$expected = (string)$fixture['expected'];
			self::assertSame($expected, MimeTree::fromRawMessage($raw)->bestText(), $name . ' tree');
			self::assertSame($expected, MailToText::extractBestMimeText($raw), $name . ' MailToText');
		}
	}

	public function testEmptyInputIsAnErrorRootNotAnException(): void
	{
		$tree = MimeTree::fromRawMessage('');
		self::assertSame('empty', $tree->error());
		self::assertSame([], $tree->leaves());
		self::assertSame('', $tree->bestText());
	}

	public function testMissingClosingBoundarySalvagesChildrenAndMarksError(): void
	{
		$raw = "Content-Type: multipart/mixed; boundary=cut\r\n\r\n"
			. "--cut\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHallo\r\n"
			. "--cut\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nWelt\r\n";
		$tree = MimeTree::fromRawMessage($raw);
		self::assertSame('boundary_unterminated', $tree->error());
		self::assertCount(2, $tree->leaves());
		self::assertSame('Hallo', $tree->bestText());
	}

	public function testDeclaredBoundaryThatNeverAppearsStaysALeaf(): void
	{
		$raw = "Content-Type: multipart/mixed; boundary=never-used\r\n\r\njust text\r\n";
		$tree = MimeTree::fromRawMessage($raw);
		self::assertSame('', $tree->bestText());
		self::assertNull($tree->error());
	}

	public function testBoundaryTokenIsRegexQuoted(): void
	{
		// Boundary with regex metacharacters: `x+y` as a pattern would also
		// match the body line `--xxy`; preg_quote must keep it literal.
		$raw = "Content-Type: multipart/mixed; boundary=\"x+y\"\r\n\r\n"
			. "--x+y\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
			. "Zeile\r\n--xxy\r\nimmer noch Text\r\n"
			. "--x+y--\r\n";
		$tree = MimeTree::fromRawMessage($raw);
		self::assertCount(1, $tree->leaves());
		self::assertStringContainsString('--xxy', $tree->bestText());
		self::assertStringContainsString('immer noch Text', $tree->bestText());
	}

	public function testMissingCharsetIsRepairedNeverEmpty(): void
	{
		$raw = "Content-Type: text/plain\r\n\r\nGr" . chr(0xFC) . "e";
		$text = MimeTree::fromRawMessage($raw)->bestText();
		self::assertNotSame('', $text);
		self::assertTrue(mb_check_encoding($text, 'UTF-8'));
	}

	public function testNestedMultipartAndForwardGetRfc3501Ids(): void
	{
		$raw = "--outer\r\n"
			. "Content-Type: multipart/alternative; boundary=inner\r\n\r\n"
			. "--inner\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nplain\r\n"
			. "--inner\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>html</p>\r\n"
			. "--inner--\r\n"
			. "--outer\r\nContent-Type: message/rfc822\r\n\r\n"
			. "From: a@example.com\r\nContent-Type: multipart/alternative; boundary=deep\r\n\r\n"
			. "--deep\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nforwarded\r\n"
			. "--deep--\r\n"
			. "--outer--\r\n";
		$tree = MimeTree::fromRawMessage($raw);
		$ids = array_map(static fn (MimePart $p): string => $p->partId(), $tree->leaves());
		self::assertSame(['1.1', '1.2', '2'], $ids);
		$forward = $tree->leaves()[2];
		self::assertSame(MimeKind::FORWARD, $forward->kind());
		// The forward's inner message is addressable but not a top-level leaf.
		self::assertCount(1, $forward->children());
		self::assertSame('2.1', $forward->children()[0]->leaves()[0]->partId());
	}

	public function testFirstHtmlLeafWinsInDocumentOrder(): void
	{
		$raw = "Content-Type: multipart/related; boundary=r\r\n\r\n"
			. "--r\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>first</p>\r\n"
			. "--r\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>second</p>\r\n"
			. "--r--\r\n";
		$tree = MimeTree::fromRawMessage($raw);
		self::assertStringContainsString('first', (string)$tree->firstBodyHtml());
		self::assertStringNotContainsString('second', (string)$tree->firstBodyHtml());
	}

	public function testDeepNestingIsBounded(): void
	{
		$raw = '';
		for ($i = 0; $i < 1000; $i++) {
			$raw .= "Content-Type: multipart/mixed; boundary=b{$i}\r\n\r\n--b{$i}\r\n";
		}
		$raw .= "Content-Type: text/plain\r\n\r\nend\r\n";
		for ($i = 999; $i >= 0; $i--) {
			$raw .= "--b{$i}--\r\n";
		}
		$start = microtime(true);
		$tree = MimeTree::fromRawMessage($raw);
		self::assertLessThan(5.0, microtime(true) - $start);
		self::assertLessThanOrEqual(MimeTree::MAX_DEPTH + 2, $tree->depth());
	}

	public function testLeafGuardStopsUnboundedRawTrees(): void
	{
		$raw = "Content-Type: multipart/mixed; boundary=b\r\n\r\n";
		for ($i = 0; $i < MimeTree::MAX_LEAVES + 1; $i++) {
			$raw .= "--b\r\n\r\n";
		}
		$raw .= "--b--\r\n";
		$tree = MimeTree::fromRawMessage($raw);
		self::assertSame('too_many_parts', $tree->error());
		self::assertLessThanOrEqual(MimeTree::MAX_LEAVES + 1, count($tree->leaves()));
	}
}
