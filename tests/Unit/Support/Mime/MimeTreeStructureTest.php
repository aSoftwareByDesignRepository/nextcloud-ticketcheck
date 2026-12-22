<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mime;

use OCA\Ticketcheck\Support\Mime\MimeKind;
use OCA\Ticketcheck\Support\Mime\MimePart;
use OCA\Ticketcheck\Support\Mime\MimeTree;
use PHPUnit\Framework\TestCase;

/**
 * FM-02: BODYSTRUCTURE → typed tree.
 *
 * The Wave 0 snapshot (tests/Fixtures/Mime/legacy-parity.json) was captured
 * from the pre-W2 tree. It is asserted here as-is, not regenerated. Each
 * legacy leaf's `attachment` / `inline` / `cid` values are mapped through
 * the reviewed table below.
 */
class MimeTreeStructureTest extends TestCase
{
	/** @return array<string, array<string, mixed>> */
	private static function snapshot(): array
	{
		$raw = file_get_contents(__DIR__ . '/../../../Fixtures/Mime/legacy-parity.json');
		self::assertIsString($raw);
		$data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($data['structure'] ?? null);

		return $data['structure'];
	}

	/**
	 * Reviewed legacy → typed kind mapping (fixture by fixture).
	 *
	 * attachment=true                     → file
	 * cid!=='' && disposition!=='attachment' → embedded
	 * type message/*                      → forward
	 * text/plain                          → body_text
	 * text/html                           → body_html
	 * otherwise (legacy: "not a file")    → embedded (rule 8 placeholder bucket)
	 */
	/** @param array<string,mixed> $legacy */
	private static function reviewedKind(array $legacy): string
	{
		if (!empty($legacy['attachment'])) {
			return MimeKind::FILE;
		}
		if ((string)($legacy['cid'] ?? '') !== '') {
			return MimeKind::EMBEDDED;
		}
		if ((string)($legacy['type'] ?? '') === 'message') {
			return MimeKind::FORWARD;
		}
		if ((string)($legacy['type'] ?? '') === 'text' && (string)($legacy['subtype'] ?? '') === 'plain') {
			return MimeKind::BODY_TEXT;
		}
		if ((string)($legacy['type'] ?? '') === 'text' && (string)($legacy['subtype'] ?? '') === 'html') {
			return MimeKind::BODY_HTML;
		}

		return MimeKind::EMBEDDED;
	}

	public function testEveryStructureFixtureMatchesLegacySnapshot(): void
	{
		foreach (self::snapshot() as $name => $fixture) {
			$tree = MimeTree::fromStructureSexp((string)$fixture['sexp']);
			$leaves = $tree->leaves();
			$legacy = $fixture['legacyLeaves'];
			self::assertCount(count($legacy), $leaves, $name);
			foreach ($legacy as $i => $old) {
				$leaf = $leaves[$i];
				$label = $name . ' leaf ' . $i;
				// FM-02-AC1: identity fields survive the adapter.
				self::assertSame($old['partId'], $leaf->partId(), $label . ' partId');
				self::assertSame($old['type'], $leaf->type(), $label . ' type');
				self::assertSame($old['subtype'], $leaf->subtype(), $label . ' subtype');
				self::assertSame($old['encoding'], $leaf->encoding(), $label . ' encoding');
				self::assertSame($old['size'], $leaf->declaredSize(), $label . ' size');
				self::assertSame($old['filename'], $leaf->filename(), $label . ' filename');
				self::assertSame($old['cid'], $leaf->cid(), $label . ' cid');
				// FM-01-AC1: reviewed kind mapping.
				self::assertSame(self::reviewedKind($old), $leaf->kind(), $label . ' kind');
			}
		}
	}

	public function testLeavesFollowRfc3501PartIdOrder(): void
	{
		$tree = MimeTree::fromStructureSexp(
			'((("text" "plain" NIL NIL NIL "7BIT" 10 1)'
			. '("text" "html" NIL NIL NIL "7BIT" 20 1) "alternative")'
			. '("image" "png" NIL "<cid1@x>" NIL "base64" 3000 NIL ("inline" ("filename" "logo.png")) NIL)'
			. ' "mixed")'
		);
		self::assertSame(['1.1', '1.2', '2'], array_map(static fn (MimePart $p): string => $p->partId(), $tree->leaves()));
	}

	public function testForwardIsOneLeafAndIsNotDescended(): void
	{
		$tree = MimeTree::fromStructureSexp(
			'(("text" "plain" NIL NIL NIL "7BIT" 10 1)'
			. '("message" "rfc822" NIL NIL NIL "7BIT" 4200 NIL NIL NIL) "mixed")'
		);
		$forward = $tree->leaves()[1];
		self::assertSame(MimeKind::FORWARD, $forward->kind());
		self::assertSame([], $forward->children());
		self::assertCount(2, $tree->leaves());
	}

	public function testEmptyStructureIsAnEmptyTree(): void
	{
		$tree = MimeTree::fromStructureSexp('');
		self::assertSame([], $tree->leaves());
		self::assertSame('empty', $tree->error());
	}

	public function testMalformedNodeGetsDefaultsAndErrorMarker(): void
	{
		$tree = MimeTree::fromStructureNode(['type' => 'text']);
		self::assertSame('', $tree->subtype());
		self::assertSame(0, $tree->declaredSize());
		self::assertSame('invalid_part', $tree->error());
		self::assertNotSame(MimeKind::FILE, $tree->kind());
	}

	public function testDepthCapProducesErrorNodeWithoutChildren(): void
	{
		$node = ['multipart' => false, 'type' => 'text', 'subtype' => 'plain', 'size' => 1];
		for ($i = 0; $i < 40; $i++) {
			$node = ['multipart' => true, 'subtype' => 'mixed', 'parts' => [$node]];
		}
		$tree = MimeTree::fromStructureNode($node);
		$deep = $tree;
		while ($deep->isContainer() && $deep->children() !== []) {
			$deep = $deep->children()[0];
		}
		self::assertSame('depth_exceeded', $deep->error());
		self::assertSame([], $deep->children());
	}

	public function testLeafGuardStopsUnboundedTrees(): void
	{
		$parts = [];
		for ($i = 0; $i < MimeTree::MAX_LEAVES + 1; $i++) {
			$parts[] = ['multipart' => false, 'type' => 'text', 'subtype' => 'plain', 'size' => 1];
		}
		$tree = MimeTree::fromStructureNode(['multipart' => true, 'subtype' => 'mixed', 'parts' => $parts]);
		self::assertSame('too_many_parts', $tree->error());
		self::assertLessThanOrEqual(MimeTree::MAX_LEAVES + 1, count($tree->leaves()));
	}
}
