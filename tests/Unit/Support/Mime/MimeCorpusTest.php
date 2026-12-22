<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mime;

use OCA\Ticketcheck\Service\InboundAttachmentIngestService;
use OCA\Ticketcheck\Support\Mime\MimePart;
use OCA\Ticketcheck\Support\Mime\MimeTree;
use PHPUnit\Framework\TestCase;

/**
 * FM-05: the eight real-world shapes are assets with manifest-asserted
 * outcomes, exercised only through the public typed API.
 */
class MimeCorpusTest extends TestCase
{
	private const SHAPES = [
		'apple-mixed-alternative-related',
		'outlook-nested-inner-base64',
		'gmail-inline-images',
		'strato-signature',
		'forwarded-rfc822',
		'calendar-invite',
		'html-only',
		'windows-1250-qp',
	];

	/** Manifest keys required by DC-12.3. */
	private const MANIFEST_KEYS = [
		'shape',
		'source',
		'expectedBodyText',
		'expectedBodyHtml',
		'attachments',
		'ignored',
		'embeddedPartIds',
		'calendarPartIds',
		'forwardPartIds',
		'knownQuirk',
	];

	/**
	 * FM-03-AC2 cross-adapter equivalence: one hand-written BODYSTRUCTURE
	 * per corpus shape mirroring the raw MIME shape.
	 *
	 * @var array<string,string>
	 */
	private const STRUCTURE_EQUIVALENTS = [
		'apple-mixed-alternative-related' => '((("text" "plain" NIL NIL NIL "7BIT" 31 1)'
			. '(("text" "html" NIL NIL NIL "7BIT" 95 1)'
			. '("image" "png" ("name" "signatur.png") "<bild@example>" NIL "base64" 13 NIL ("inline" ("filename" "signatur.png")) NIL) "related") "alternative")'
			. '("application" "pdf" ("name" "beleg.pdf") NIL NIL "base64" 13 NIL ("attachment" ("filename" "beleg.pdf")) NIL) "mixed")',
		'outlook-nested-inner-base64' => '((("text" "plain" ("charset" "utf-8") NIL NIL "base64" 57 1)'
			. '("text" "html" ("charset" "utf-8") NIL NIL "base64" 69 1) "alternative")'
			. '("application" "pdf" ("name" "angebot.pdf") NIL NIL "base64" 13 NIL ("attachment" ("filename" "angebot.pdf")) NIL)'
			. '("application" "octet-stream" NIL NIL NIL "base64" 9 NIL ("attachment" NIL) NIL) "mixed")',
		'gmail-inline-images' => '((("text" "plain" NIL NIL NIL "7BIT" 23 1)("text" "html" NIL NIL NIL "7BIT" 78 1) "alternative")'
			. '("image" "jpeg" ("name" "foto.jpg") "<ii_abc@example>" NIL "base64" 9 NIL ("inline" ("filename" "foto.jpg")) NIL)'
			. '("image" "gif" NIL "<pixel@example>" NIL "base64" 21 NIL ("inline" NIL) NIL) "related")',
		'strato-signature' => '((("text" "plain" ("charset" "iso-8859-1") NIL NIL "quoted-printable" 85 1)'
			. '("text" "html" ("charset" "iso-8859-1") NIL NIL "quoted-printable" 146 1) "alternative")'
			. '("text" "plain" ("name" "leer.txt") NIL NIL "7bit" 0 1) "mixed")',
		'forwarded-rfc822' => '(("text" "plain" NIL NIL NIL "7BIT" 30 1)'
			. '("message" "rfc822" NIL NIL NIL "7BIT" 497 NIL NIL NIL) "mixed")',
		'calendar-invite' => '(("text" "plain" NIL NIL NIL "7BIT" 39 1)'
			. '("text" "calendar" NIL NIL NIL "7BIT" 127 1) "mixed")',
		'html-only' => '("text" "html" NIL NIL NIL "8bit" 72 1)',
		'windows-1250-qp' => '("text" "plain" ("charset" "windows-1250") NIL NIL "quoted-printable" 36 1)',
	];

	private static function corpusDir(): string
	{
		return __DIR__ . '/../../../Fixtures/Mime/corpus';
	}

	/** @return array<string, array<string, mixed>> */
	private static function manifests(): array
	{
		$out = [];
		foreach (glob(self::corpusDir() . '/*.json') ?: [] as $file) {
			$data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
			self::assertIsArray($data);
			$out[(string)$data['shape']] = $data;
		}

		return $out;
	}

	/**
	 * @param list<MimePart> $parts
	 * @return list<string>
	 */
	private static function ids(array $parts, callable $predicate): array
	{
		$ids = [];
		foreach ($parts as $part) {
			if ($predicate($part)) {
				$ids[] = $part->partId();
			}
		}

		return $ids;
	}

	public function testEveryEmlHasAManifestAndViceVersa(): void
	{
		$emls = array_map(static fn (string $f): string => basename($f, '.eml'), glob(self::corpusDir() . '/*.eml') ?: []);
		$manifests = array_keys(self::manifests());
		sort($emls);
		sort($manifests);
		self::assertSame($emls, $manifests);
		$expected = self::SHAPES;
		sort($expected);
		self::assertSame($expected, $emls);
	}

	public function testEveryManifestFieldMatchesTheTree(): void
	{
		foreach (self::manifests() as $shape => $manifest) {
			foreach (self::MANIFEST_KEYS as $key) {
				self::assertArrayHasKey($key, $manifest, $shape . ' key ' . $key);
			}
			self::assertSame($shape, $manifest['shape']);
			self::assertStringStartsWith('synthetic', (string)$manifest['source']);

			$raw = (string)file_get_contents(self::corpusDir() . '/' . $shape . '.eml');
			$tree = MimeTree::fromRawMessage($raw);
			self::assertNull($tree->error(), $shape . ' tree error');
			$leaves = $tree->leaves();

			$plain = $tree->firstBodyText();
			if ($manifest['expectedBodyText'] === null) {
				self::assertNull($plain, $shape . ' unexpected body_text');
			} else {
				self::assertSame($manifest['expectedBodyText'], trim((string)$plain), $shape . ' body_text');
			}
			$html = $tree->firstBodyHtml();
			if ($manifest['expectedBodyHtml'] === null) {
				self::assertNull($html, $shape . ' unexpected body_html');
			} else {
				self::assertSame($manifest['expectedBodyHtml'], trim((string)$html), $shape . ' body_html');
			}
			// US-01-AC1: the selected body never leaks MIME structure.
			$body = $tree->bestText();
			foreach (['Content-Type:', '_000_', 'Content-Transfer-Encoding'] as $needle) {
				self::assertStringNotContainsString($needle, $body, $shape . ' body leak');
			}
			if (preg_match_all('/^--([^\r\n-][^\r\n]*?)(?:--)?[ \t]*\r?$/m', $raw, $boundaryMatches) > 0) {
				foreach ($boundaryMatches[1] as $boundaryToken) {
					$boundaryToken = trim($boundaryToken);
					if ($boundaryToken !== '') {
						self::assertStringNotContainsString($boundaryToken, $body, $shape . ' boundary token leaked into body');
					}
				}
			}

			$plan = InboundAttachmentIngestService::planFetch($leaves);
			$byId = [];
			foreach ($leaves as $leaf) {
				$byId[$leaf->partId()] = $leaf;
			}
			$attachments = [];
			foreach ($plan['fetch'] as $fetch) {
				$leaf = $byId[$fetch['partId']];
				$attachments[] = ['filename' => $fetch['name'], 'type' => $leaf->type() . '/' . $leaf->subtype()];
			}
			self::assertSame($manifest['attachments'], $attachments, $shape . ' attachments');
			self::assertSame($manifest['ignored'], $plan['ignored'], $shape . ' ignored');
			self::assertSame([], $plan['rejected'], $shape . ' rejected');
			self::assertSame($manifest['embeddedPartIds'], self::ids($leaves, static fn (MimePart $p): bool => $p->isEmbedded()), $shape . ' embedded');
			self::assertSame($manifest['calendarPartIds'], self::ids($leaves, static fn (MimePart $p): bool => $p->isCalendar()), $shape . ' calendar');
			self::assertSame($manifest['forwardPartIds'], self::ids($leaves, static fn (MimePart $p): bool => $p->isForward()), $shape . ' forward');

			$this->assertKnownQuirk($manifest, $tree, $attachments);
		}
	}

	/**
	 * @param array<string,mixed> $manifest
	 * @param list<array{filename:string,type:string}> $attachments
	 */
	private function assertKnownQuirk(array $manifest, MimePart $tree, array $attachments): void
	{
		$quirk = $manifest['knownQuirk'];
		if ($quirk === null) {
			return;
		}
		self::assertIsArray($quirk);
		foreach (['id', 'why', 'backlog'] as $key) {
			self::assertArrayHasKey($key, $quirk);
		}
		$leaves = $tree->leaves();
		switch ($quirk['id']) {
			case 'cid-filename-never-file':
				self::assertNotEmpty(self::ids($leaves, static fn (MimePart $p): bool => $p->isEmbedded() && $p->filename() !== ''));
				break;
			case 'forward-inner-attachments-not-ingested':
				self::assertNotEmpty(self::ids($leaves, static fn (MimePart $p): bool => $p->isForward()));
				self::assertSame([], $attachments);
				break;
			case 'calendar-not-body-or-file':
				self::assertNotEmpty(self::ids($leaves, static fn (MimePart $p): bool => $p->isCalendar()));
				self::assertSame([], self::ids($leaves, static fn (MimePart $p): bool => $p->isFile()));
				break;
			default:
				self::fail('unknown knownQuirk id ' . (string)$quirk['id']);
		}
	}

	public function testBothAdaptersAgreeOnEveryCorpusShape(): void
	{
		foreach (self::STRUCTURE_EQUIVALENTS as $shape => $sexp) {
			$raw = (string)file_get_contents(self::corpusDir() . '/' . $shape . '.eml');
			$rawKinds = array_map(static fn (MimePart $p): string => $p->kind(), MimeTree::fromRawMessage($raw)->leaves());
			$structureKinds = array_map(static fn (MimePart $p): string => $p->kind(), MimeTree::fromStructureSexp($sexp)->leaves());
			self::assertSame($structureKinds, $rawKinds, $shape);
		}
	}

	public function testFixturesAreAnonymized(): void
	{
		foreach (glob(self::corpusDir() . '/*.eml') ?: [] as $file) {
			$raw = (string)file_get_contents($file);
			if (preg_match_all('/[A-Za-z0-9._%+-]+@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', $raw, $m) > 0) {
				foreach ($m[1] as $domain) {
					self::assertSame('example.com', strtolower($domain), basename($file) . ' address domain');
				}
			}
		}
	}
}
