<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mime;

use OCA\Ticketcheck\Support\ImapSyncClient;
use OCA\Ticketcheck\Support\MailToText;

/**
 * The two adapters that build the typed MIME tree (FM-02 BODYSTRUCTURE,
 * FM-03 raw MIME) plus the private legacy text walker kept only as the
 * FM-06 fallback path.
 *
 * The boundary/header helpers that used to live in MailToText live here
 * now (moved, not copied) so there is one implementation of each.
 */
final class MimeTree
{
	/** MIME nesting cap — real mail nests < ~6 levels. */
	public const MAX_DEPTH = 32;

	/** Part-count guard: a hostile structure can never build an unbounded tree. */
	public const MAX_LEAVES = 10_000;

	/**
	 * BODYSTRUCTURE node (ImapSyncClient::sexpInterpret() shape) → typed tree.
	 *
	 * @param array<string, mixed> $node
	 */
	public static function fromStructureNode(array $node): MimePart
	{
		if ($node === []) {
			// No structure at all (NIL reply): an empty tree, so callers fall
			// back to BODY[TEXT] exactly like today.
			return self::placeholder('', 'empty');
		}
		$leafCount = 0;
		$root = self::structureNode($node, '', 0, $leafCount);
		if ($leafCount > self::MAX_LEAVES) {
			$root = $root->withError('too_many_parts');
		}

		return $root;
	}

	/**
	 * Raw BODYSTRUCTURE S-expression → typed tree. Keeps the S-expression
	 * parsing in the IMAP protocol layer while giving callers one typed entry.
	 */
	public static function fromStructureSexp(string $sexp): MimePart
	{
		return self::fromStructureNode(ImapSyncClient::parseBodyStructure($sexp) ?? []);
	}

	/**
	 * Raw MIME blob (BODY[TEXT], forwarded message body, .eml fixture) →
	 * typed tree. Partial trees carry an error marker; this never throws.
	 */
	public static function fromRawMessage(string $raw, ?string $declaredBoundary = null): MimePart
	{
		if (trim($raw) === '') {
			return self::placeholder('', 'empty');
		}
		$leafCount = 0;
		$root = self::rawMessage($raw, '', '', 0, $leafCount, $declaredBoundary);
		if ($leafCount > self::MAX_LEAVES) {
			$root = $root->withError('too_many_parts');
		}

		return $root;
	}

	/**
	 * The pre-W2 text selection, preserved verbatim as the FM-06 fallback.
	 * Lives here (not MailToText) because it needs the boundary helpers, and
	 * those exist exactly once in this class.
	 */
	public static function legacyBestText(string $raw): string
	{
		if (trim($raw) === '') {
			return '';
		}
		$plain = null;
		$html = null;
		self::legacyCollect($raw, null, 0, $plain, $html);
		if (is_string($plain) && trim($plain) !== '') {
			return trim($plain);
		}
		if (is_string($html) && trim($html) !== '') {
			return $html;
		}

		return '';
	}

	// ------------------------------------------------------------------
	// FM-02 BODYSTRUCTURE adapter
	// ------------------------------------------------------------------

	/** @param array<string, mixed> $node */
	private static function structureNode(array $node, string $prefix, int $depth, int &$leafCount): MimePart
	{
		if ($depth > self::MAX_DEPTH) {
			return self::placeholder($prefix === '' ? '1' : $prefix, 'depth_exceeded');
		}
		if (!empty($node['multipart'])) {
			$children = [];
			$parts = is_array($node['parts'] ?? null) ? array_values($node['parts']) : [];
			foreach ($parts as $i => $child) {
				if ($leafCount > self::MAX_LEAVES) {
					break;
				}
				$childId = $prefix === '' ? (string)($i + 1) : $prefix . '.' . ($i + 1);
				$children[] = self::structureNode(is_array($child) ? $child : [], $childId, $depth + 1, $leafCount);
			}
			$error = isset($node['parts']) && is_array($node['parts']) ? null : 'invalid_part';

			return new MimePart(
				$prefix,
				'multipart',
				strtolower((string)($node['subtype'] ?? '')),
				MimeKind::CONTAINER,
				[],
				'',
				'',
				'',
				0,
				'',
				'',
				$children,
				$error,
			);
		}

		$leafCount++;
		$params = [];
		if (is_array($node['params'] ?? null)) {
			foreach ($node['params'] as $key => $value) {
				if (is_string($key) && $key !== '' && !is_array($value)) {
					$params[strtolower($key)] = (string)$value;
				}
			}
		}
		$filename = '';
		foreach (['name', 'filename'] as $key) {
			if (isset($params[$key]) && trim((string)$params[$key]) !== '') {
				$filename = trim((string)$params[$key]);
				break;
			}
		}
		$type = strtolower((string)($node['type'] ?? ''));
		$subtype = strtolower((string)($node['subtype'] ?? ''));
		$cid = trim((string)($node['id'] ?? ''), '<>');
		$disposition = strtolower((string)($node['disposition'] ?? ''));
		$encoding = strtolower((string)($node['encoding'] ?? ''));
		$size = (int)($node['size'] ?? 0);
		$error = array_key_exists('type', $node) && array_key_exists('size', $node) ? null : 'invalid_part';

		return new MimePart(
			$prefix === '' ? '1' : $prefix,
			$type,
			$subtype,
			MimePart::classify($type, $subtype, $cid, $disposition, $filename),
			$params,
			$cid,
			$disposition,
			$encoding,
			$size,
			$filename,
			(string)($params['charset'] ?? ''),
			[],
			$error,
		);
	}

	// ------------------------------------------------------------------
	// FM-03 raw-MIME adapter
	// ------------------------------------------------------------------

	/**
	 * Parse a whole message blob. $selfId is the section id of the message
	 * itself ('' at the top, the forward's part id when nested) and
	 * $childPrefix is the prefix for its body parts ('' or '2.').
	 */
	private static function rawMessage(
		string $raw,
		string $selfId,
		string $childPrefix,
		int $depth,
		int &$leafCount,
		?string $declaredBoundary = null,
	): MimePart {
		if ($depth > self::MAX_DEPTH) {
			return self::placeholder($childPrefix === '' ? '1' : rtrim($childPrefix, '.'), 'depth_exceeded');
		}
		[$headers, $body] = self::splitHeadersBody($raw);
		$ct = self::headerValue($headers, 'content-type');
		$media = self::parseHeaderValue($ct);
		[$type, $subtype] = array_pad(explode('/', $media['value'], 2), 2, '');
		$params = $media['params'];
		$disposition = self::parseHeaderValue(self::headerValue($headers, 'content-disposition'))['value'];
		$boundary = self::boundaryFor($raw, $headers, $declaredBoundary);

		if ($boundary !== '') {
			$chunks = self::boundaryChunks($raw, $boundary);
			if ($chunks !== []) {
				$children = [];
				foreach ($chunks as $i => $chunk) {
					if ($leafCount > self::MAX_LEAVES) {
						break;
					}
					$children[] = self::rawPart($chunk, $childPrefix . ($i + 1), $depth + 1, $leafCount);
				}

				return new MimePart(
					$selfId,
					'multipart',
					$type === 'multipart' ? $subtype : 'mixed',
					MimeKind::CONTAINER,
					$params,
					'',
					$disposition,
					'',
					0,
					'',
					(string)($params['charset'] ?? ''),
					$children,
					self::hasClosingDelimiter($raw, $boundary) ? null : 'boundary_unterminated',
				);
			}
			// A declared boundary that never appears is a leaf (parity).
		}

		if ($type === 'message') {
			$forwardId = $childPrefix === '' ? '1' : rtrim($childPrefix, '.');
			$inner = self::rawMessage($body, $forwardId, $forwardId === '' ? '' : $forwardId . '.', $depth + 1, $leafCount);

			return new MimePart(
				$forwardId,
				$type,
				$subtype,
				MimeKind::FORWARD,
				$params,
				trim(self::headerValue($headers, 'content-id'), '<>'),
				$disposition,
				strtolower(self::headerValue($headers, 'content-transfer-encoding')),
				strlen($body),
				self::filenameFrom($params),
				(string)($params['charset'] ?? ''),
				[$inner],
			);
		}

		$leafCount++;

		return self::rawLeaf($headers, $body, $childPrefix . '1', $params);
	}

	/** One part inside a multipart container, at an already-assigned id. */
	private static function rawPart(string $raw, string $partId, int $depth, int &$leafCount): MimePart
	{
		if ($depth > self::MAX_DEPTH) {
			return self::placeholder($partId, 'depth_exceeded');
		}
		$leafCount++;
		if (trim($raw) === '') {
			return self::placeholder($partId, 'empty');
		}
		[$headers, $body] = self::splitHeadersBody($raw);
		$ct = self::headerValue($headers, 'content-type');
		$media = self::parseHeaderValue($ct);
		[$type, $subtype] = array_pad(explode('/', $media['value'], 2), 2, '');
		$params = $media['params'];
		$disp = self::parseHeaderValue(self::headerValue($headers, 'content-disposition'));
		$disposition = $disp['value'];
		foreach ($disp['params'] as $key => $value) {
			if (!isset($params[$key])) {
				$params[$key] = $value;
			}
		}

		$boundary = self::boundaryFor($raw, $headers);
		if ($boundary !== '') {
			$chunks = self::boundaryChunks($raw, $boundary);
			if ($chunks !== []) {
				$children = [];
				foreach ($chunks as $i => $chunk) {
					if ($leafCount > self::MAX_LEAVES) {
						break;
					}
					$children[] = self::rawPart($chunk, $partId . '.' . ($i + 1), $depth + 1, $leafCount);
				}

				return new MimePart(
					$partId,
					'multipart',
					$type === 'multipart' ? $subtype : 'mixed',
					MimeKind::CONTAINER,
					$params,
					'',
					$disposition,
					'',
					0,
					'',
					(string)($params['charset'] ?? ''),
					$children,
					self::hasClosingDelimiter($raw, $boundary) ? null : 'boundary_unterminated',
				);
			}
		}

		if ($type === 'message') {
			$inner = self::rawMessage($body, $partId, $partId . '.', $depth + 1, $leafCount);

			return new MimePart(
				$partId,
				$type,
				$subtype,
				MimeKind::FORWARD,
				$params,
				trim(self::headerValue($headers, 'content-id'), '<>'),
				$disposition,
				strtolower(self::headerValue($headers, 'content-transfer-encoding')),
				strlen($body),
				self::filenameFrom($params),
				(string)($params['charset'] ?? ''),
				[$inner],
			);
		}

		return self::rawLeaf($headers, $body, $partId, $params);
	}

	/** @param array<string,string> $params */
	private static function rawLeaf(string $headers, string $body, string $partId, array $params): MimePart
	{
		$ct = self::headerValue($headers, 'content-type');
		$media = self::parseHeaderValue($ct);
		[$type, $subtype] = array_pad(explode('/', $media['value'], 2), 2, '');
		$disp = self::parseHeaderValue(self::headerValue($headers, 'content-disposition'));
		$disposition = $disp['value'];
		foreach ($disp['params'] as $key => $value) {
			if (!isset($params[$key])) {
				$params[$key] = $value;
			}
		}
		$filename = self::filenameFrom($params);
		$cid = trim(self::headerValue($headers, 'content-id'), '<>');

		return new MimePart(
			$partId,
			$type,
			$subtype,
			MimePart::classify($type, $subtype, $cid, $disposition, $filename),
			$params,
			$cid,
			$disposition,
			strtolower(self::headerValue($headers, 'content-transfer-encoding')),
			strlen($body),
			$filename,
			(string)($params['charset'] ?? ''),
			[],
			null,
			$body,
		);
	}

	// ------------------------------------------------------------------
	// Legacy text walker (FM-06 fallback only)
	// ------------------------------------------------------------------

	private static function legacyCollect(string $raw, ?string $boundary, int $depth, ?string &$plain, ?string &$html): void
	{
		if ($depth > self::MAX_DEPTH || trim($raw) === '') {
			return;
		}
		$boundary ??= self::multipartBoundary($raw);
		if ($boundary === null) {
			[$headers, $body] = self::splitHeadersBody($raw);
			self::legacyAcceptLeaf($headers, $body, $plain, $html);

			return;
		}
		foreach (self::boundaryChunks($raw, $boundary) as $chunk) {
			[$headers, $body] = self::splitHeadersBody($chunk);
			if (trim($headers) === '' && trim($body) === '') {
				continue;
			}
			$ct = mb_strtolower(self::headerValue($headers, 'content-type'));
			if (str_starts_with($ct, 'multipart/')) {
				$inner = self::paramValue($ct, 'boundary');
				self::legacyCollect($body, $inner !== '' ? $inner : null, $depth + 1, $plain, $html);
				continue;
			}
			if (str_starts_with($ct, 'message/rfc822')) {
				self::legacyCollect($body, null, $depth + 1, $plain, $html);
				continue;
			}
			self::legacyAcceptLeaf($headers, $body, $plain, $html);
		}
	}

	private static function legacyAcceptLeaf(string $headers, string $body, ?string &$plain, ?string &$html): void
	{
		$ct = mb_strtolower(self::headerValue($headers, 'content-type'));
		$disp = mb_strtolower(self::headerValue($headers, 'content-disposition'));
		if (str_starts_with($disp, 'attachment')
			|| self::paramValue($ct, 'name') !== ''
			|| self::paramValue($disp, 'filename') !== ''
		) {
			return;
		}
		if ($ct !== '' && !str_starts_with($ct, 'text/plain') && !str_starts_with($ct, 'text/html')) {
			return;
		}
		$decoded = MailToText::decodeTransfer(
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

	// ------------------------------------------------------------------
	// Header / boundary helpers (moved from MailToText)
	// ------------------------------------------------------------------

	/**
	 * The boundary governing a blob: the declared multipart boundary on its
	 * leading header block when that block parses as RFC 822 headers, else
	 * the first delimiter line that has a matching closing delimiter.
	 */
	private static function multipartBoundary(string $raw): ?string
	{
		[$head] = self::splitHeadersBody($raw);
		if (self::looksLikeHeaderBlock($head)) {
			$ct = self::headerValue($head, 'content-type');
			if (stripos(ltrim($ct), 'multipart/') !== 0) {
				return null;
			}
			$declared = self::paramValue($ct, 'boundary');
			if ($declared !== '') {
				return $declared;
			}
		}

		return self::firstDelimiterBoundary($raw);
	}

	/**
	 * Boundary for a blob with the pre-W2 precedence: an explicitly declared
	 * boundary wins; a header block declaring a non-multipart type means
	 * "leaf"; otherwise scan for delimiter lines (the shape where the blob
	 * starts directly with `--token` and has no real header block).
	 */
	private static function boundaryFor(string $raw, string $headers, ?string $declared = null): string
	{
		if ($declared !== null && $declared !== '') {
			return $declared;
		}
		if (self::looksLikeHeaderBlock($headers)) {
			$ct = self::headerValue($headers, 'content-type');
			if (stripos(ltrim($ct), 'multipart/') !== 0) {
				return '';
			}
			$boundary = self::paramValue($ct, 'boundary');
			if ($boundary !== '') {
				return $boundary;
			}
		}

		return self::firstDelimiterBoundary($raw) ?? '';
	}

	/**
	 * First `--token` line that also has a `--token--` closing delimiter
	 * later in the blob.
	 */
	private static function firstDelimiterBoundary(string $raw): ?string
	{
		if (preg_match_all('/^--([^\r\n]+?)(--)?[ \t]*\r?$/m', $raw, $m, PREG_SET_ORDER) === 0) {
			return null;
		}
		foreach ($m as $match) {
			if (($match[2] ?? '') === '--') {
				continue;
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
	 * Part segments between a boundary's delimiters, sliced by offset (never
	 * preg_split with DELIM_CAPTURE on user input).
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
			if (($m[$i][1][1] ?? -1) !== -1 && $m[$i][1][0] === '--') {
				break;
			}
			$start = $m[$i][0][1] + strlen($m[$i][0][0]);
			$end = $i + 1 < $count ? $m[$i + 1][0][1] : strlen($raw);
			$chunks[] = substr($raw, $start, $end - $start);
		}

		return $chunks;
	}

	private static function hasClosingDelimiter(string $raw, string $boundary): bool
	{
		return preg_match('/^--' . preg_quote($boundary, '/') . '--[ \t]*\r?$/m', $raw) === 1;
	}

	/** Does a head block parse as RFC 822 headers? */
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

	/** `name=value` / `name="value"` parameter out of a header line. */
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

	/** @return array{value:string, params:array<string,string>} */
	private static function parseHeaderValue(string $header): array
	{
		$header = trim($header);
		if ($header === '') {
			return ['value' => '', 'params' => []];
		}
		$segments = explode(';', $header);
		$value = strtolower(trim((string)array_shift($segments)));
		$params = [];
		foreach ($segments as $segment) {
			$eq = strpos($segment, '=');
			if ($eq === false) {
				continue;
			}
			$key = strtolower(trim(substr($segment, 0, $eq)));
			$val = trim(substr($segment, $eq + 1), " \t\"'");
			if ($key !== '') {
				$params[$key] = $val;
			}
		}

		return ['value' => $value, 'params' => $params];
	}

	/** @param array<string,string> $params */
	private static function filenameFrom(array $params): string
	{
		foreach (['name', 'filename'] as $key) {
			if (isset($params[$key]) && trim((string)$params[$key]) !== '') {
				return trim((string)$params[$key]);
			}
		}

		return '';
	}

	/**
	 * A node that is not a usable part: carries an error marker and a kind
	 * that can never become a body or a user file.
	 */
	private static function placeholder(string $partId, string $error): MimePart
	{
		return new MimePart(
			$partId,
			'',
			'',
			$error === 'empty' ? MimeKind::CONTAINER : MimeKind::EMBEDDED,
			[],
			'',
			'',
			'',
			0,
			'',
			'',
			[],
			$error,
		);
	}
}
