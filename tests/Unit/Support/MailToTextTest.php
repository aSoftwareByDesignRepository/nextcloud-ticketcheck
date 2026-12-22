<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support;

use OCA\Ticketcheck\Support\MailToText;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for issue #11 — collected mail must be readable
 * plain text: no HTML source, no mojibake.
 */
class MailToTextTest extends TestCase
{
	// ---------- htmlToText ----------

	public function testHtmlToTextDropsStyleAndScriptSource(): void
	{
		$html = '<html><head><style>body{font-family:Arial}.x{color:red}</style></head>'
			. '<body><p>Hallo Team</p><script>alert("x")</script></body></html>';
		$out = MailToText::htmlToText($html);
		self::assertStringContainsString('Hallo Team', $out);
		self::assertStringNotContainsString('font-family', $out);
		self::assertStringNotContainsString('alert', $out);
		self::assertStringNotContainsString('{', $out);
	}

	public function testHtmlToTextPreservesLineStructure(): void
	{
		$out = MailToText::htmlToText('<p>Hallo<br>Team,</p><p>zweite Zeile</p>');
		self::assertStringContainsString("Hallo\nTeam", $out);
		self::assertStringContainsString('zweite Zeile', $out);
	}

	public function testHtmlToTextDecodesEntitiesAndNbsp(): void
	{
		$out = MailToText::htmlToText('<p>Gr&uuml;&szlig;e&nbsp;&amp;&nbsp;alles</p>');
		self::assertSame('Grüße & alles', $out);
	}

	public function testHtmlToTextListItems(): void
	{
		$out = MailToText::htmlToText('<ul><li>eins</li><li>zwei</li></ul>');
		self::assertStringContainsString('- eins', $out);
		self::assertStringContainsString('- zwei', $out);
	}

	public function testHtmlToTextDropsComments(): void
	{
		$out = MailToText::htmlToText('<p>real<!-- hidden comment --></p>');
		self::assertStringContainsString('real', $out);
		self::assertStringNotContainsString('hidden', $out);
	}

	public function testHtmlToTextEmpty(): void
	{
		self::assertSame('', MailToText::htmlToText(''));
		self::assertSame('', MailToText::htmlToText('   '));
	}

	// ---------- decodeTransfer / charset ----------

	public function testDecodeTransferHonorsDeclaredCharset(): void
	{
		// ISO-8859-15 euro sign (0xA4) — NOT € under Windows-1252.
		$latin15 = "Preis: " . chr(0xA4) . " 100";
		self::assertSame('Preis: € 100', MailToText::decodeTransfer($latin15, '8bit', 'ISO-8859-15'));
	}

	public function testDecodeTransferWindows1250ViaIconv(): void
	{
		// windows-1250 (ą=0xB9, ł=0xB3) — mbstring lacks this charset, iconv has it.
		$cp1250 = "Za" . chr(0xB9) . chr(0xB3) . "e";
		$out = MailToText::decodeTransfer($cp1250, '8bit', 'windows-1250');
		if (function_exists('iconv')) {
			self::assertSame('Zaąłe', $out);
		} else {
			// Without iconv the bytes still may not reach the UI as mojibake.
			self::assertTrue(mb_check_encoding($out, 'UTF-8'));
		}
	}

	public function testDecodeTransferQuotedPrintableUtf8(): void
	{
		$qp = quoted_printable_encode('Grüße aus Köln');
		self::assertSame('Grüße aus Köln', MailToText::decodeTransfer($qp, 'quoted-printable', 'utf-8'));
	}

	public function testDecodeTransferBase64(): void
	{
		self::assertSame('Hallo Welt', MailToText::decodeTransfer(base64_encode('Hallo Welt'), 'base64', 'utf-8'));
	}

	public function testDecodeTransferUndeclaredLatin1Repairs(): void
	{
		// No charset declared → repair path, never invalid UTF-8.
		$out = MailToText::decodeTransfer("Gr" . chr(0xFC) . "e", '8bit', '');
		self::assertTrue(mb_check_encoding($out, 'UTF-8'));
		self::assertStringContainsString('Gr', $out);
	}

	public function testDecodeTransferBogusCharsetDoesNotCorrupt(): void
	{
		$out = MailToText::decodeTransfer('hello <b>world</b>', '7bit', 'x-made-up-charset');
		self::assertSame('hello <b>world</b>', $out);
	}

	// ---------- looksLikeHtml ----------

	public function testLooksLikeHtml(): void
	{
		self::assertTrue(MailToText::looksLikeHtml('<div>wrapped</div>'));
		self::assertTrue(MailToText::looksLikeHtml("text <br> more"));
		self::assertFalse(MailToText::looksLikeHtml('a < b and c > d'));
		self::assertFalse(MailToText::looksLikeHtml('plain prose, no markup'));
	}

	// ---------- extractBestMimeText (BODY[TEXT] fallback) ----------

	public function testExtractBestMimeTextMultipartPrefersPlain(): void
	{
		$mime = "Content-Type: multipart/alternative; boundary=abc\r\n\r\n"
			. "--abc\r\nContent-Type: text/plain; charset=utf-8\r\n"
			. "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
			. quoted_printable_encode("Hallo Grüße") . "\r\n"
			. "--abc\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
			. "<p>HTML version</p>\r\n--abc--\r\n";
		self::assertSame('Hallo Grüße', MailToText::extractBestMimeText($mime));
	}

	/** US-01-AC2: an empty plain part must not shadow the HTML body. */
	public function testExtractBestMimeTextEmptyPlainFallsBackToHtml(): void
	{
		$mime = "Content-Type: multipart/alternative; boundary=e\r\n\r\n"
			. "--e\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n\r\n"
			. "--e\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
			. "<p>nur html</p>\r\n--e--\r\n";
		self::assertSame('<p>nur html</p>', trim(MailToText::extractBestMimeText($mime)));
	}

	public function testExtractBestMimeTextMultipartHtmlOnly(): void
	{
		$mime = "Content-Type: multipart/alternative; boundary=\"xyz\"\r\n\r\n"
			. "--xyz\r\nContent-Type: text/html; charset=ISO-8859-15\r\n"
			. "Content-Transfer-Encoding: 8bit\r\n\r\n"
			. "<p>Preis " . chr(0xA4) . "</p>\r\n--xyz--\r\n";
		$out = MailToText::extractBestMimeText($mime);
		self::assertStringContainsString('<p>Preis €</p>', $out);
	}

	public function testExtractBestMimeTextMultipartHonorsPartCharset(): void
	{
		$mime = "Content-Type: multipart/mixed; boundary=q\r\n\r\n"
			. "--q\r\nContent-Type: text/plain; charset=ISO-8859-15\r\n\r\n"
			. "Kosten " . chr(0xA4) . "\r\n"
			. "--q\r\nContent-Type: application/pdf\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. base64_encode('binary-pdf-bytes') . "\r\n--q--\r\n";
		$out = MailToText::extractBestMimeText($mime);
		self::assertSame('Kosten €', $out);
		self::assertStringNotContainsString('pdf', $out);
		self::assertStringNotContainsString(base64_encode('binary-pdf-bytes'), $out);
	}

	public function testExtractBestMimeTextPlainSinglePart(): void
	{
		self::assertSame('simple body', MailToText::extractBestMimeText('simple body'));
	}

	public function testExtractBestMimeTextSingleEncodedPart(): void
	{
		$raw = "Content-Type: text/plain; charset=utf-8\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. base64_encode("Grüße!") . "\r\n";
		self::assertSame('Grüße!', MailToText::extractBestMimeText($raw));
	}

	// ---------- nested multiparts (issue #33) ----------

	/**
	 * The reported shape: multipart/mixed whose first part is itself a
	 * multipart/alternative — the readable leaves sit one level down and
	 * carry their own inner Content-Transfer-Encoding.
	 */
	public function testExtractBestMimeTextNestedMixedAlternative(): void
	{
		$mime = "--_011_outer\r\n"
			. "Content-Type: multipart/alternative; boundary=\"_000_inner\"\r\n\r\n"
			. "--_000_inner\r\n"
			. "Content-Type: text/plain; charset=\"utf-8\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. base64_encode("Dies ist mein Problem — bitte um Rückruf.") . "\r\n"
			. "--_000_inner\r\n"
			. "Content-Type: text/html; charset=\"utf-8\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. base64_encode('<p>HTML Fassung</p>') . "\r\n"
			. "--_000_inner--\r\n"
			. "--_011_outer\r\n"
			. "Content-Type: application/pdf; name=\"beleg.pdf\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n"
			. "Content-Disposition: attachment; filename=\"beleg.pdf\"\r\n\r\n"
			. base64_encode('pdf-bytes') . "\r\n"
			. "--_011_outer--\r\n";
		$out = MailToText::extractBestMimeText($mime);
		self::assertSame('Dies ist mein Problem — bitte um Rückruf.', $out);
	}

	/**
	 * Attachment leaf before the nested alternative: the top-level scan must
	 * still reach the inner part instead of giving up or leaking the inner
	 * boundary declaration into the body.
	 */
	public function testExtractBestMimeTextNestedAfterAttachment(): void
	{
		$mime = "--outer\r\n"
			. "Content-Type: application/pdf; name=\"scan.pdf\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n"
			. "Content-Disposition: attachment; filename=\"scan.pdf\"\r\n\r\n"
			. base64_encode('binary-pdf') . "\r\n"
			. "--outer\r\n"
			. "Content-Type: multipart/alternative; boundary=inner\r\n\r\n"
			. "--inner\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n\r\n"
			. "Rückruf bitte\r\n"
			. "--inner\r\n"
			. "Content-Type: text/html; charset=utf-8\r\n\r\n"
			. "<p>Rückruf bitte</p>\r\n"
			. "--inner--\r\n"
			. "--outer--\r\n";
		$out = MailToText::extractBestMimeText($mime);
		self::assertSame('Rückruf bitte', $out);
		self::assertStringNotContainsString('boundary', $out);
		self::assertStringNotContainsString('Content-Type', $out);
	}

	/** related → alternative → plain: two nesting levels deep. */
	public function testExtractBestMimeTextRelatedWrappingAlternative(): void
	{
		$mime = "--mix\r\n"
			. "Content-Type: multipart/related; boundary=rel\r\n\r\n"
			. "--rel\r\n"
			. "Content-Type: multipart/alternative; boundary=alt\r\n\r\n"
			. "--alt\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n"
			. "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
			. quoted_printable_encode("Tiefe Grüße") . "\r\n"
			. "--alt--\r\n"
			. "--rel\r\n"
			. "Content-Type: image/png; name=\"logo.png\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n"
			. "Content-Disposition: inline; filename=\"logo.png\"\r\n\r\n"
			. base64_encode('png') . "\r\n"
			. "--rel--\r\n"
			. "--mix--\r\n";
		self::assertSame('Tiefe Grüße', MailToText::extractBestMimeText($mime));
	}

	/** A forwarded message/rfc822 part is a whole message — recurse into it. */
	public function testExtractBestMimeTextEmbeddedRfc822(): void
	{
		$mime = "--fwd\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n\r\n"
			. "Siehe unten.\r\n"
			. "--fwd\r\n"
			. "Content-Type: message/rfc822\r\n\r\n"
			. "From: kunde@example.com\r\nSubject: Original\r\n"
			. "Content-Type: multipart/alternative; boundary=em\r\n\r\n"
			. "--em\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. base64_encode("ursprünglicher Text") . "\r\n"
			. "--em--\r\n"
			. "--fwd--\r\n";
		// First text/plain leaf wins — the cover note, not the forward.
		self::assertSame('Siehe unten.', MailToText::extractBestMimeText($mime));
	}

	/** An attached .txt is a file leaf, never the mail body. */
	public function testExtractBestMimeTextAttachedTextFileIsNotBody(): void
	{
		$mime = "--m\r\n"
			. "Content-Type: text/plain; name=\"notizen.txt\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n"
			. "Content-Disposition: attachment; filename=\"notizen.txt\"\r\n\r\n"
			. base64_encode('DATEI-INHALT NICHT BODY') . "\r\n"
			. "--m\r\n"
			. "Content-Type: multipart/alternative; boundary=a\r\n\r\n"
			. "--a\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n\r\n"
			. "echter Body\r\n"
			. "--a--\r\n"
			. "--m--\r\n";
		$out = MailToText::extractBestMimeText($mime);
		self::assertSame('echter Body', $out);
	}

	/** '--' lines inside a declared text/plain body are text, not structure. */
	public function testExtractBestMimeTextDashesInDeclaredTextStayText(): void
	{
		$raw = "Content-Type: text/plain; charset=utf-8\r\n\r\n"
			. "Zeile eins\n-- Signatur --\nZeile zwei\n--ende--\n";
		$out = MailToText::extractBestMimeText($raw);
		self::assertStringContainsString('Zeile eins', $out);
		self::assertStringContainsString('Zeile zwei', $out);
	}

	/** Declared multipart boundary that never occurs → empty, never garbage. */
	public function testExtractBestMimeTextDeclaredBoundaryMissing(): void
	{
		$raw = "Content-Type: multipart/mixed; boundary=never-used\r\n\r\njust text\r\n";
		self::assertSame('', MailToText::extractBestMimeText($raw));
	}
}
