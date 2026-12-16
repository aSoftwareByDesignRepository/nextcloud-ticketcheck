<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support;

/**
 * Mail body → readable UTF-8 plain text for ticket descriptions/comments.
 *
 * Failure modes this class exists to kill:
 *  - raw strip_tags() on HTML mail leaves <style>/<script> SOURCE as visible
 *    "code" and glues every word together (no line breaks for <br>/<p>);
 *  - transfer-decoding a MIME part without its declared charset produces
 *    mojibake for anything that is not UTF-8 or Windows-1252 (issue #11);
 *  - a single-level MIME scan cannot see inside nested multipart/*
 *    containers (mixed → alternative, message/rfc822 forwards) — the
 *    readable leaves sit one or more levels down (issue #33).
 *
 * Pure functions — no I/O, fully unit-testable.
 */
final class MailToText
{
	/**
	 * Decode a MIME leaf part by its declared Content-Transfer-Encoding and
	 * Content-Type charset into guaranteed-valid UTF-8.
	 */
	public static function decodeTransfer(string $raw, string $encoding, string $charset = ''): string
	{
		if ($raw === '') {
			return '';
		}
		$enc = strtolower(trim($encoding));
		if ($enc === 'base64') {
			$decoded = base64_decode(preg_replace('/\s+/', '', $raw) ?? '', true);
			$raw = $decoded !== false ? $decoded : '';
		} elseif ($enc === 'quoted-printable') {
			$raw = quoted_printable_decode($raw);
		}

		return self::toUtf8($raw, $charset);
	}

	/**
	 * Interpret bytes under the declared charset; fall back to lossless-ish
	 * UTF-8 repair when the declaration is missing or unusable.
	 */
	public static function toUtf8(string $raw, string $charset = ''): string
	{
		if ($raw === '') {
			return '';
		}
		// Declared charset wins. The name is wire data — unknown/bogus
		// charsets make iconv return false and mb_convert_encoding throw
		// ValueError on PHP 8, so both attempts are guarded and fall
		// through to repair on failure. iconv first: it covers charsets
		// mbstring lacks (e.g. windows-1250).
		$charset = strtolower(trim($charset, " \t\"'"));
		$charset = preg_replace('/^charset\s*=\s*/i', '', $charset) ?? $charset;
		if ($charset !== '' && !in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
			$converted = false;
			if (function_exists('iconv')) {
				$converted = @iconv($charset, 'UTF-8//IGNORE', $raw);
			}
			if (!is_string($converted) || $converted === '') {
				try {
					$converted = @mb_convert_encoding($raw, 'UTF-8', $charset);
				} catch (\Throwable) {
					$converted = false;
				}
			}
			if (is_string($converted) && $converted !== '' && mb_check_encoding($converted, 'UTF-8')) {
				return $converted;
			}
		}

		return self::ensureUtf8($raw);
	}

	/**
	 * Guarantee valid UTF-8 (stored bodies/comments never reach the UI or a
	 * JSON response with broken byte sequences).
	 *
	 * Prefer dropping invalid sequences (keeps real UTF-8 intact). If that
	 * yields empty content from a non-empty body, reinterpret as Windows-1252
	 * (the dominant undeclared Western-mail encoding).
	 */
	public static function ensureUtf8(string $value): string
	{
		if ($value === '') {
			return '';
		}
		if (mb_check_encoding($value, 'UTF-8')) {
			return $value;
		}
		if (function_exists('iconv')) {
			$ignored = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
			if (is_string($ignored) && mb_check_encoding($ignored, 'UTF-8') && ($ignored !== '' || trim($value) === '')) {
				return $ignored;
			}
		}
		$as1252 = @mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
		if (is_string($as1252) && mb_check_encoding($as1252, 'UTF-8')) {
			return $as1252;
		}
		$prev = null;
		if (function_exists('mb_substitute_character')) {
			$prev = mb_substitute_character();
			mb_substitute_character(0xFFFD);
		}
		$substituted = @mb_convert_encoding($value, 'UTF-8', 'UTF-8');
		if ($prev !== null) {
			mb_substitute_character($prev);
		}
		if (is_string($substituted) && mb_check_encoding($substituted, 'UTF-8')) {
			return $substituted;
		}
		// Last resort: printable ASCII + whitespace only (never invalid UTF-8).
		$ascii = preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', '', $value);

		return is_string($ascii) ? $ascii : '';
	}

	/**
	 * HTML mail → plain text. Drops non-rendered subtrees outright, converts
	 * block-level boundaries to real line breaks, then strips remaining
	 * markup and decodes entities.
	 */
	public static function htmlToText(string $html): string
	{
		if (trim($html) === '') {
			return '';
		}
		$html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;
		// script/style/head/template contents are SOURCE, not mail text —
		// strip_tags alone would leave them as readable "code" in the ticket.
		$html = preg_replace('#<(script|style|head|title|template|noscript|svg)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
		// Block boundaries → line breaks BEFORE tag removal, otherwise every
		// word in the mail is glued to the next one.
		$html = preg_replace('/<br\b[^>]*>/i', "\n", $html) ?? $html;
		$html = preg_replace('/<hr\b[^>]*>/i', "\n", $html) ?? $html;
		$html = preg_replace('/<(p|blockquote|tr)\b[^>]*>/i', "\n", $html) ?? $html;
		$html = preg_replace('/<li\b[^>]*>/i', "\n- ", $html) ?? $html;
		$html = preg_replace('#</(p|div|table|tr|ul|ol|h[1-6]|blockquote|pre|section|article|header|footer|form|fieldset|dl|dt|dd|address|main|aside|nav|figure|figcaption)>#i', "\n", $html) ?? $html;
		$html = preg_replace('#</(td|th)>#i', "\t", $html) ?? $html;
		$text = strip_tags($html);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace("\xC2\xA0", ' ', $text); // &nbsp; → normal space
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$text = preg_replace('/[^\S\n]+\n/', "\n", $text) ?? $text; // trailing ws
		$text = preg_replace('/\n[^\S\n]+/', "\n", $text) ?? $text; // leading ws
		$text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

		return self::ensureUtf8(trim($text));
	}

	/**
	 * Does this text/plain payload actually contain HTML markup? Some
	 * senders/gateways stuff a full HTML document into the plain part —
	 * showing it raw is exactly the "showing code" complaint.
	 */
	public static function looksLikeHtml(string $text): bool
	{
		return preg_match('/<(html|body|div|p|br|table|span|head)\b/i', $text) === 1;
	}

	/**
	 * Fallback for when no BODYSTRUCTURE is available: IMAP BODY[TEXT] on a
	 * multipart message returns the WHOLE MIME payload — boundaries, part
	 * headers and base64 included. Walk the MIME tree recursively — nested
	 * multipart/* containers (mixed → alternative is the Outlook default,
	 * issue #33) and message/rfc822 forwards alike — and extract the best
	 * readable text leaf (text/plain preferred, text/html returned for the
	 * caller's looksLikeHtml → htmlToText pass). Non-multipart input is
	 * returned transfer-decoded as-is.
	 */
	public static function extractBestMimeText(string $raw): string
	{
		if (trim($raw) === '') {
			return '';
		}
		$plain = null;
		$html = null;
		self::collectMimeText($raw, null, 0, $plain, $html);
		if (is_string($plain) && trim($plain) !== '') {
			return trim($plain);
		}
		if (is_string($html) && trim($html) !== '') {
			return $html; // caller's looksLikeHtml → htmlToText
		}

		return '';
	}

	/** MIME nesting cap — real mail nests < ~6 levels. */
	private const MIME_MAX_DEPTH = 32;

	/**
	 * Walk a MIME blob — top-level BODY[TEXT] (no message headers), an
	 * embedded message/rfc822 (headers lead the blob), or a multipart body —
	 * and collect the first usable text/plain and text/html leaf bodies.
	 *
	 * @param ?string $boundary governing boundary when the caller already
	 *                          parsed it off the part's Content-Type header;
	 *                          null to detect it from the blob itself.
	 */
	private static function collectMimeText(string $raw, ?string $boundary, int $depth, ?string &$plain, ?string &$html): void
	{
		if ($depth > self::MIME_MAX_DEPTH || trim($raw) === '') {
			return;
		}
		$boundary ??= self::multipartBoundary($raw);
		if ($boundary === null) {
			[$headers, $body] = self::splitHeadersBody($raw);
			self::acceptLeaf($headers, $body, $plain, $html);

			return;
		}
		foreach (self::boundaryChunks($raw, $boundary) as $chunk) {
			[$headers, $body] = self::splitHeadersBody($chunk);
			if (trim($headers) === '' && trim($body) === '') {
				continue;
			}
			$ct = mb_strtolower(self::headerValue($headers, 'content-type'));
			if (str_starts_with($ct, 'multipart/')) {
				// The nested boundary is declared on the part's Content-Type,
				// not inside its body — hand it down explicitly.
				$inner = self::paramValue($ct, 'boundary');
				self::collectMimeText($body, $inner !== '' ? $inner : null, $depth + 1, $plain, $html);
				continue;
			}
			if (str_starts_with($ct, 'message/rfc822')) {
				// Forwarded/attached message: the part body is a complete
				// message whose own headers declare its structure.
				self::collectMimeText($body, null, $depth + 1, $plain, $html);
				continue;
			}
			self::acceptLeaf($headers, $body, $plain, $html);
		}
	}

	/**
	 * Decode one leaf part and stash it when it is body text. Skips
	 * attachment-class leaves (an attached .txt/.html is a file, not the
	 * mail body) and non-text types.
	 */
	private static function acceptLeaf(string $headers, string $body, ?string &$plain, ?string &$html): void
	{
		$ct = mb_strtolower(self::headerValue($headers, 'content-type'));
		$disp = mb_strtolower(self::headerValue($headers, 'content-disposition'));
		if (str_starts_with($disp, 'attachment')
			|| self::paramValue($ct, 'name') !== ''
			|| self::paramValue($disp, 'filename') !== ''
		) {
			return;
		}
		// No Content-Type at all defaults to text/plain (RFC 2046 §5.1).
		if ($ct !== '' && !str_starts_with($ct, 'text/plain') && !str_starts_with($ct, 'text/html')) {
			return;
		}
		$decoded = self::decodeTransfer(
			$body,
			self::headerValue($headers, 'content-transfer-encoding'),
			self::paramValue($ct, 'charset'),
		);
		if (trim($decoded) === '') {
			return;
		}
		if (str_starts_with($ct, 'text/html')) {
			if ($html === null) {
				$html = $decoded;
			}
		} elseif ($plain === null) {
			$plain = $decoded;
		}
	}

	/**
	 * The boundary governing a blob: the declared multipart boundary on its
	 * leading header block when that block parses as RFC 822 headers, else
	 * the first delimiter line that has a matching closing delimiter. Null
	 * means the blob is a leaf, not a multipart body.
	 */
	private static function multipartBoundary(string $raw): ?string
	{
		[$head] = self::splitHeadersBody($raw);
		if (self::looksLikeHeaderBlock($head)) {
			$ct = self::headerValue($head, 'content-type');
			if (stripos(ltrim($ct), 'multipart/') !== 0) {
				// Headers naming a non-multipart type → single leaf. A '--'
				// line inside a declared text body must stay text.
				return null;
			}
			$declared = self::paramValue($ct, 'boundary');
			if ($declared !== '') {
				return $declared;
			}
			// Declared multipart without a boundary param is malformed —
			// salvage via the delimiter scan below.
		}

		return self::firstDelimiterBoundary($raw);
	}

	/**
	 * First `--token` line that also has a `--token--` closing delimiter
	 * later in the blob. The outermost delimiter comes first in document
	 * order, so this picks the top-level boundary — never a nested one.
	 */
	private static function firstDelimiterBoundary(string $raw): ?string
	{
		if (preg_match_all('/^--([^\r\n]+?)(--)?[ \t]*\r?$/m', $raw, $m, PREG_SET_ORDER) === 0) {
			return null;
		}
		foreach ($m as $match) {
			if (($match[2] ?? '') === '--') {
				continue; // a closing delimiter, not a part start
			}
			$token = trim($match[1]);
			if ($token === '') {
				continue;
			}
			if (preg_match('/^--' . preg_quote($token, '/') . '--[ \t]*\r?$/m', $raw) === 1) {
				return $token;
			}
		}

		return null;
	}

	/**
	 * Part segments between a boundary's delimiters. The preamble (before
	 * the first delimiter) and the epilogue (after the closing delimiter)
	 * are not parts and are dropped. A missing closing delimiter yields
	 * every segment anyway — truncated mail still gets salvaged.
	 *
	 * Delimiters are located by offset rather than preg_split capture
	 * interleaving: a non-participating optional group is simply omitted
	 * from preg_split output on modern PHP, which would misalign segments.
	 *
	 * @return list<string>
	 */
	private static function boundaryChunks(string $raw, string $boundary): array
	{
		if (preg_match_all(
			'/^--' . preg_quote($boundary, '/') . '(--)?[ \t]*\r?$/m',
			$raw,
			$m,
			PREG_OFFSET_CAPTURE | PREG_SET_ORDER,
		) === 0) {
			return [];
		}
		$chunks = [];
		$count = count($m);
		for ($i = 0; $i < $count; $i++) {
			// A closing delimiter (--token--) ends the multipart body —
			// everything after it is the epilogue.
			if (($m[$i][1][1] ?? -1) !== -1 && $m[$i][1][0] === '--') {
				break;
			}
			$start = $m[$i][0][1] + strlen($m[$i][0][0]);
			$end = $i + 1 < $count ? $m[$i + 1][0][1] : strlen($raw);
			$chunks[] = substr($raw, $start, $end - $start);
		}

		return $chunks;
	}

	/**
	 * Does a head block parse as RFC 822 headers? Every non-empty line must
	 * be `Token:` or a whitespace-folded continuation — anything else is a
	 * preamble or plain text, never a header block.
	 */
	private static function looksLikeHeaderBlock(string $head): bool
	{
		$head = trim($head);
		if ($head === '') {
			return false;
		}
		foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $head)) as $line) {
			if ($line === '') {
				continue;
			}
			if ($line[0] === ' ' || $line[0] === "\t") {
				continue;
			}
			if (preg_match('/^[!-9;-~]+\s*:/', $line) !== 1) {
				return false;
			}
		}

		return true;
	}

	/**
	 * `name=value` / `name="value"` parameter out of a header line
	 * (charset, boundary, name, filename). Folded values are already
	 * unfolded by headerValue().
	 */
	private static function paramValue(string $headerValue, string $name): string
	{
		if (preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*"([^"]*)"/i', $headerValue, $m) === 1) {
			return trim($m[1]);
		}
		if (preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*([^;\s]+)/i', $headerValue, $m) === 1) {
			return trim($m[1], " \t\"'");
		}

		return '';
	}

	/** @return array{0:string,1:string} */
	private static function splitHeadersBody(string $part): array
	{
		$norm = str_replace(["\r\n", "\r"], "\n", $part);
		$pos = strpos($norm, "\n\n");
		if ($pos === false) {
			return ['', $part];
		}

		return [substr($norm, 0, $pos), substr($norm, $pos + 2)];
	}

	private static function headerValue(string $headers, string $name): string
	{
		$headers = str_replace(["\r\n", "\r"], "\n", $headers);
		$headers = preg_replace("/\n[ \t]+/", ' ', $headers) ?? $headers;
		if (preg_match('/^' . preg_quote($name, '/') . '\s*:\s*(.+)$/im', $headers, $m) !== 1) {
			return '';
		}

		return trim($m[1]);
	}

}
