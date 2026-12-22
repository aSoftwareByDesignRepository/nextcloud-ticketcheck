<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mime;

use OCA\Ticketcheck\Support\MailToText;

/**
 * One node of the typed MIME tree (FM-01).
 *
 * Immutable value object: the classification table below is the ONLY place
 * in the app that decides what a MIME part is. Consumers ask
 * isBodyText()/isFile()/isEmbedded()/… and never re-inspect raw part
 * metadata.
 */
final class MimePart
{
	/**
	 * @param array<string,string> $params lowercased parameter names
	 * @param list<MimePart> $children
	 */
	public function __construct(
		public readonly string $partId,      // RFC 3501 section id, '' for the root
		public readonly string $type,        // lowercase media type, '' = unknown
		public readonly string $subtype,
		public readonly string $kind,        // MimeKind::*
		public readonly array $params,       // lowercased param names
		public readonly string $cid,         // without <>
		public readonly string $disposition, // lowercase, '' = none
		public readonly string $encoding,    // lowercase CTE
		public readonly int $declaredSize,   // BODYSTRUCTURE octets (raw body length for raw parse)
		public readonly string $filename,    // raw; sanitize at use
		public readonly string $charset,     // from params, '' = unknown
		public readonly array $children = [],
		public readonly ?string $error = null,
		// Internal: the already-bounded raw body bytes for on-demand decode
		// of raw-parsed trees. Not part of the public data contract.
		public readonly string $rawBody = '',
	) {
	}

	/**
	 * Normative classification table (§8 FM-01), evaluated top-down,
	 * first match wins.
	 */
	public static function classify(
		string $type,
		string $subtype,
		string $cid,
		string $disposition,
		string $filename,
	): string {
		$type = strtolower($type);
		$subtype = strtolower($subtype);
		$disposition = strtolower($disposition);

		if ($type === 'multipart') {
			return MimeKind::CONTAINER;
		}
		if ($type === 'message') {
			return MimeKind::FORWARD;
		}
		if ($cid !== '' && $disposition !== 'attachment') {
			return MimeKind::EMBEDDED;
		}
		if ($filename !== '' || $disposition === 'attachment') {
			return MimeKind::FILE;
		}
		if (($type === 'text' && $subtype === 'calendar')
			|| ($type === 'application' && $subtype === 'ics')
		) {
			return MimeKind::CALENDAR;
		}
		if (($type === 'text' && $subtype === 'plain') || ($type === '' && $subtype === '')) {
			return MimeKind::BODY_TEXT;
		}
		if ($type === 'text' && $subtype === 'html') {
			return MimeKind::BODY_HTML;
		}

		return MimeKind::EMBEDDED;
	}

	public function kind(): string
	{
		return $this->kind;
	}

	public function isContainer(): bool
	{
		return $this->kind === MimeKind::CONTAINER;
	}

	public function isBodyText(): bool
	{
		return $this->kind === MimeKind::BODY_TEXT;
	}

	public function isBodyHtml(): bool
	{
		return $this->kind === MimeKind::BODY_HTML;
	}

	public function isFile(): bool
	{
		return $this->kind === MimeKind::FILE;
	}

	public function isEmbedded(): bool
	{
		return $this->kind === MimeKind::EMBEDDED;
	}

	public function isCalendar(): bool
	{
		return $this->kind === MimeKind::CALENDAR;
	}

	public function isForward(): bool
	{
		return $this->kind === MimeKind::FORWARD;
	}

	/**
	 * Leaf parts in document order (depth-first). A forward is a leaf kind:
	 * its inner message is reachable through children() but is not part of
	 * this message's own leaf list.
	 *
	 * @return list<MimePart>
	 */
	public function leaves(): array
	{
		if ($this->isContainer()) {
			$out = [];
			foreach ($this->children as $child) {
				array_push($out, ...$child->leaves());
			}

			return $out;
		}

		return [$this];
	}

	/**
	 * Decode one part exactly once: transfer encoding, then charset for
	 * text-bearing kinds only. Never reads more than $raw.
	 *
	 * @return array{data: string, charset: string, converted: bool, error: ?string}
	 */
	public function decode(string $raw): array
	{
		$error = null;
		$enc = strtolower(trim($this->encoding));
		if (!in_array($enc, ['base64', 'quoted-printable', '7bit', '8bit', 'binary', ''], true)) {
			$error = 'unknown_encoding';
		}
		$data = MailToText::decodeTransferBytes($raw, $this->encoding, $error);
		$converted = false;
		$charset = '';
		if ($this->isBodyText() || $this->isBodyHtml() || $this->isCalendar()) {
			$charset = $this->charset;
			$result = MailToText::convertCharset($data, $charset);
			$data = $result['data'];
			$converted = $result['converted'];
		}

		return ['data' => $data, 'charset' => $charset, 'converted' => $converted, 'error' => $error];
	}

	/**
	 * Body selection shared by every consumer: first body_text in document
	 * order, else first body_html; forward children are searched, file /
	 * embedded / calendar are never body.
	 */
	public function bestText(): string
	{
		$plain = $this->firstBodyText();
		if (is_string($plain) && trim($plain) !== '') {
			return trim($plain);
		}
		$html = $this->firstBodyHtml();
		if (is_string($html) && trim($html) !== '') {
			return $html;
		}

		return '';
	}

	/** First non-empty body_text in document order, forward children included. */
	public function firstBodyText(): ?string
	{
		$plain = null;
		$html = null;
		$this->collectBestText($plain, $html);

		return $plain;
	}

	/** First non-empty body_html in document order, forward children included. */
	public function firstBodyHtml(): ?string
	{
		$plain = null;
		$html = null;
		$this->collectBestText($plain, $html);

		return $html;
	}

	/** @param ?string $plain @param ?string $html */
	private function collectBestText(?string &$plain, ?string &$html): void
	{
		if ($this->isContainer() || $this->isForward()) {
			foreach ($this->children as $child) {
				$child->collectBestText($plain, $html);
			}

			return;
		}
		if ($this->isBodyText() && $plain === null) {
			$decoded = $this->decode($this->rawBody)['data'];
			if (trim($decoded) !== '') {
				$plain = $decoded;
			}

			return;
		}
		if ($this->isBodyHtml() && $html === null) {
			$decoded = $this->decode($this->rawBody)['data'];
			if (trim($decoded) !== '') {
				$html = $decoded;
			}
		}
	}

	/** Tree depth (root = 0). */
	public function depth(): int
	{
		$max = 0;
		foreach ($this->children as $child) {
			$max = max($max, 1 + $child->depth());
		}

		return $max;
	}

	public function withError(?string $error): self
	{
		return new self(
			$this->partId, $this->type, $this->subtype, $this->kind, $this->params,
			$this->cid, $this->disposition, $this->encoding, $this->declaredSize,
			$this->filename, $this->charset, $this->children, $error, $this->rawBody,
		);
	}

	public function partId(): string
	{
		return $this->partId;
	}

	public function type(): string
	{
		return $this->type;
	}

	public function subtype(): string
	{
		return $this->subtype;
	}

	public function filename(): string
	{
		return $this->filename;
	}

	public function cid(): string
	{
		return $this->cid;
	}

	public function disposition(): string
	{
		return $this->disposition;
	}

	public function encoding(): string
	{
		return $this->encoding;
	}

	public function declaredSize(): int
	{
		return $this->declaredSize;
	}

	public function charset(): string
	{
		return $this->charset;
	}

	/** @return array<string,string> */
	public function params(): array
	{
		return $this->params;
	}

	/** @return list<MimePart> */
	public function children(): array
	{
		return $this->children;
	}

	public function error(): ?string
	{
		return $this->error;
	}
}
