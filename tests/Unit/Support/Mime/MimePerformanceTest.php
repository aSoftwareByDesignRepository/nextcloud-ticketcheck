<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mime;

use OCA\Ticketcheck\Support\Mime\MimeTree;
use PHPUnit\Framework\TestCase;

/**
 * NFR Performance: p95 budgets, 100 iterations, measured on the dev host
 * (recorded in IMPLEMENTATION-MATRIX.md).
 */
class MimePerformanceTest extends TestCase
{
	private const ITERATIONS = 100;

	/** @param list<float> $samples */
	private static function p95(array $samples): float
	{
		sort($samples);
		$index = max(0, (int)ceil(0.95 * count($samples)) - 1);

		return $samples[$index];
	}

	public function testStructureAdapterP95WithinBudget(): void
	{
		$parts = [];
		for ($i = 0; $i < 500; $i++) {
			$parts[] = [
				'multipart' => false,
				'type' => $i % 2 === 0 ? 'text' : 'application',
				'subtype' => $i % 2 === 0 ? 'plain' : 'pdf',
				'params' => $i % 2 === 0 ? ['charset' => 'utf-8'] : ['name' => "f{$i}.pdf"],
				'id' => $i % 2 === 0 ? '' : "<cid{$i}@x>",
				'disposition' => $i % 2 === 0 ? '' : 'attachment',
				'encoding' => 'base64',
				'size' => 1000 + $i,
			];
		}
		$node = ['multipart' => true, 'subtype' => 'mixed', 'parts' => $parts];

		MimeTree::fromStructureNode($node); // warm-up
		$samples = [];
		for ($i = 0; $i < self::ITERATIONS; $i++) {
			$start = hrtime(true);
			MimeTree::fromStructureNode($node);
			$samples[] = (hrtime(true) - $start) / 1e6;
		}
		$p95 = self::p95($samples);
		fwrite(STDERR, sprintf("\nstructure p95: %.3f ms\n", $p95));
		self::assertLessThanOrEqual(50.0, $p95);
	}

	public function testRawAdapterP95WithinBudget(): void
	{
		$body = "Content-Type: multipart/mixed; boundary=b\r\n\r\n";
		for ($i = 0; $i < 100; $i++) {
			$text = str_repeat('Zeile ' . $i . " mit etwas Text und Umlauten äöü.\n", 30);
			$part = "Content-Type: text/plain; charset=utf-8\r\n\r\n" . $text;
			$body .= "--b\r\n" . $part . "\r\n";
		}
		$body .= "--b--\r\n";
		// Pad to the 200 KB upstream bound with a long epilogue-like text part.
		$body .= "\r\n" . str_repeat('x', max(0, 200 * 1024 - strlen($body))) . "\r\n";
		self::assertGreaterThanOrEqual(200 * 1024, strlen($body));

		MimeTree::fromRawMessage($body); // warm-up
		$samples = [];
		for ($i = 0; $i < self::ITERATIONS; $i++) {
			$start = hrtime(true);
			MimeTree::fromRawMessage($body);
			$samples[] = (hrtime(true) - $start) / 1e6;
		}
		$p95 = self::p95($samples);
		fwrite(STDERR, sprintf("\nraw p95: %.3f ms\n", $p95));
		self::assertLessThanOrEqual(20.0, $p95);
	}
}
