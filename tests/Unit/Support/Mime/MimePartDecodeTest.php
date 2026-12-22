<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mime;

use OCA\Ticketcheck\Support\Mime\MimePart;
use PHPUnit\Framework\TestCase;

/** DC-12.2: decode applies transfer encoding once, charset once, bounded. */
class MimePartDecodeTest extends TestCase
{
	private function part(string $type, string $subtype, string $encoding, string $charset = ''): MimePart
	{
		return new MimePart(
			'1', $type, $subtype, MimePart::classify($type, $subtype, '', '', ''),
			$charset === '' ? [] : ['charset' => $charset],
			'', '', $encoding, 0, '', $charset,
		);
	}

	public function testBase64IsDecodedOnce(): void
	{
		$out = $this->part('text', 'plain', 'base64')->decode(base64_encode('Hallo Welt'));
		self::assertSame('Hallo Welt', $out['data']);
		self::assertNull($out['error']);
	}

	public function testQuotedPrintableIsDecodedOnce(): void
	{
		$out = $this->part('text', 'plain', 'quoted-printable', 'utf-8')->decode(quoted_printable_encode('Grüße'));
		self::assertSame('Grüße', $out['data']);
	}

	public function testIdentityEncodingsPassThrough(): void
	{
		foreach (['7bit', '8bit', 'binary', ''] as $encoding) {
			$out = $this->part('text', 'plain', $encoding)->decode('raw text');
			self::assertSame('raw text', $out['data'], $encoding);
		}
	}

	public function testUnknownEncodingKeepsBytesAndReports(): void
	{
		$out = $this->part('text', 'plain', 'x-compress')->decode('raw-bytes');
		self::assertSame('raw-bytes', $out['data']);
		self::assertSame('unknown_encoding', $out['error']);
	}

	public function testDeclaredCharsetIsConvertedAndRecorded(): void
	{
		// windows-1250: ą = 0xB9, ł = 0xB3.
		$out = $this->part('text', 'plain', '8bit', 'windows-1250')->decode("Za\xB9\xB3e");
		if (function_exists('iconv')) {
			self::assertSame('Zaąłe', $out['data']);
			self::assertTrue($out['converted']);
		} else {
			self::assertFalse($out['converted']);
		}
	}

	public function testUnknownCharsetRepairsWithoutClaimingConversion(): void
	{
		$out = $this->part('text', 'plain', '8bit', 'x-made-up')->decode("Gr\xFC\xDFe");
		self::assertTrue(mb_check_encoding($out['data'], 'UTF-8'));
		self::assertFalse($out['converted']);
	}

	public function testFileBytesAreUntouchedByCharset(): void
	{
		$bytes = "\x00\xFF\xFE\x80";
		$out = $this->part('application', 'pdf', '8bit', 'windows-1250')->decode($bytes);
		self::assertSame($bytes, $out['data']);
		self::assertSame('', $out['charset']);
		self::assertFalse($out['converted']);
	}

	public function testCalendarIsCharsetConverted(): void
	{
		$out = $this->part('text', 'calendar', '8bit', 'windows-1250')->decode("Za\xB9\xB3e");
		if (function_exists('iconv')) {
			self::assertSame('Zaąłe', $out['data']);
			self::assertTrue($out['converted']);
		} else {
			self::assertFalse($out['converted']);
		}
	}

	public function testInvalidBase64ReportsInsteadOfThrowing(): void
	{
		$out = $this->part('text', 'plain', 'base64')->decode('!!!not-base64!!!');
		self::assertSame('', $out['data']);
		self::assertSame('invalid_part', $out['error']);
	}

	public function testHtmlIsCharsetConverted(): void
	{
		$out = $this->part('text', 'html', '8bit', 'ISO-8859-15')->decode('<p>Preis ' . chr(0xA4) . '</p>');
		self::assertSame('<p>Preis €</p>', $out['data']);
		self::assertTrue($out['converted']);
	}

	/** T-03: a hostile charset name with long data stays bounded and valid. */
	public function testCharsetBombStaysBounded(): void
	{
		$raw = str_repeat('A', 100_000) . '+ADw-';
		$out = $this->part('text', 'plain', '8bit', 'UTF-7')->decode($raw);
		self::assertTrue(mb_check_encoding($out['data'], 'UTF-8'));
		self::assertLessThanOrEqual(strlen($raw) * 4 + 16, strlen($out['data']));
	}
}
