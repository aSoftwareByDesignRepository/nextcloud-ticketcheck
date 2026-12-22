<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support;

use OCA\Ticketcheck\Support\Mime\MimePart;
use OCA\Ticketcheck\Support\Mime\MimeTree;
use Psr\Log\LoggerInterface;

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
	private static ?LoggerInterface $logger = null;

	/** @var (callable(string): string)|null test seam for the fallback failure floor */
	private static $legacyFallback = null;

	/**
	 * Decode a MIME leaf part by its declared Content-Transfer-Encoding and
	 * Content-Type charset into guaranteed-valid UTF-8.
	 */
	public static function decodeTransfer(string $raw, string $encoding, string $charset = ''): string
	{
		return self::toUtf8(self::decodeTransferBytes($raw, $encoding), $charset);
	}

	/**
	 * Transfer-decode only (no charset step) so binary parts stay byte-exact
	 * and the charset conversion can be recorded separately by the typed
	 * tree's decode().
	 *
	 * Base64 is strict and chunked on 4-byte-aligned input; an invalid chunk
	 * stops decoding and reports `invalid_part` instead of silently
	 * returning garbage.
	 */
	public static function decodeTransferBytes(string $raw, string $encoding, ?string &$error = null): string
	{
		if ($raw === '') {
			return '';
		}
		$enc = strtolower(trim($encoding));
		if ($enc === 'base64') {
			$clean = preg_replace('/[^A-Za-z0-9+\/=]/', '', $raw) ?? '';
			$out = '';
			$len = strlen($clean);
			for ($i = 0; $i < $len; $i += 65536) {
				$decoded = base64_decode(substr($clean, $i, 65536), true);
				if ($decoded === false) {
					$error = 'invalid_part';
					break;
				}
				$out .= $decoded;
			}

			return $out;
		}
		if ($enc === 'quoted-printable') {
			return quoted_printable_decode($raw);
		}

		return $raw;
	}

	/**
	 * Interpret bytes under the declared charset; fall back to lossless-ish
	 * UTF-8 repair when the declaration is missing or unusable.
	 */
	public static function toUtf8(string $raw, string $charset = ''): string
	{
		return self::convertCharset($raw, $charset)['data'];
	}

	/**
	 * Same conversion as toUtf8(), reporting whether the declared charset was
	 * actually applied (W2: MimePart::decode records it once).
	 *
	 * @return array{data: string, converted: bool}
	 */
	public static function convertCharset(string $raw, string $charset = ''): array
	{
		if ($raw === '') {
			return ['data' => '', 'converted' => false];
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
				return ['data' => $converted, 'converted' => true];
			}
		}

		return ['data' => self::ensureUtf8($raw), 'converted' => false];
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
	 * Best readable body text for a raw MIME blob (the BODY[TEXT] fallback
	 * path). The typed tree decides; malformed input degrades to the pre-W2
	 * walker behind the same API and says so in the log.
	 */
	public static function extractBestMimeText(string $raw): string
	{
		if (trim($raw) === '') {
			return '';
		}
		$tree = MimeTree::fromRawMessage($raw);
		$text = $tree->bestText();
		if ($tree->error() !== null || $text === '') {
			self::logMimeTree($tree, true, $tree->error() ?? 'empty');
			try {
				$fallback = self::$legacyFallback ?? static fn (string $raw): string => MimeTree::legacyBestText($raw);

				return $fallback($raw);
			} catch (\Throwable) {
				// Fallback itself failed: today's floor is empty text; the
				// sync boundary keeps the ticket mutation alive (NN-03).
				return '';
			}
		}
		self::logMimeTree($tree, false, null);

		return $text;
	}

	/** Test seam; production resolves the app logger lazily. */
	public static function setLogger(?LoggerInterface $logger): void
	{
		self::$logger = $logger;
	}

	/** Test seam for the "fallback itself throws" failure mode. */
	public static function setLegacyFallbackForTesting(?callable $fallback): void
	{
		self::$legacyFallback = $fallback;
	}

	/**
	 * One structured line per message: counts and reason codes only, never
	 * content, filenames, boundaries or addresses.
	 */
	private static function logMimeTree(MimePart $tree, bool $fallback, ?string $reason): void
	{
		$logger = self::$logger;
		if ($logger === null) {
			try {
				$logger = \OCP\Server::get(LoggerInterface::class);
			} catch (\Throwable) {
				return;
			}
			self::$logger = $logger;
		}
		$kinds = [];
		$leaves = $tree->leaves();
		foreach ($leaves as $leaf) {
			$kinds[$leaf->kind()] = ($kinds[$leaf->kind()] ?? 0) + 1;
		}
		$context = [
			'app' => 'ticketcheck',
			'fallback' => $fallback,
			'parts' => count($leaves),
			'leaves' => count($leaves),
			'kinds' => $kinds,
			'depth' => $tree->depth(),
		];
		if ($fallback) {
			$context['reason'] = $reason ?? 'empty';
			$logger->warning('ticketcheck.mime_tree', $context);
		} else {
			$logger->debug('ticketcheck.mime_tree', $context);
		}
	}
}
