<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support\Mime;

use OCA\Ticketcheck\Support\MailToText;
use OCA\Ticketcheck\Support\Mime\MimeTree;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * FM-06: malformed mail degrades visibly, never throws, and never leaks
 * content into the log.
 */
class MimeFuzzTest extends TestCase
{
	private CapturingLogger $logger;

	protected function setUp(): void
	{
		parent::setUp();
		$this->logger = new CapturingLogger();
		MailToText::setLogger($this->logger);
	}

	protected function tearDown(): void
	{
		MailToText::setLogger(null);
		parent::tearDown();
	}

	/** @return list<string> */
	private static function corpusFiles(): array
	{
		return glob(__DIR__ . '/../../../Fixtures/Mime/corpus/*.eml') ?: [];
	}

	/** @return list<array<string,mixed>> */
	private function mimeTreeRecords(): array
	{
		return array_values(array_filter(
			$this->logger->records,
			static fn (array $r): bool => $r['message'] === 'ticketcheck.mime_tree',
		));
	}

	/** @return list<string> */
	private static function secrets(string $raw): array
	{
		$secrets = ['anna@example.com', 'kunde@example.com', 'support@example.com', 'Bitte um Rückruf', 'beleg.pdf', 'signatur.png', 'Hallo Team'];
		if (preg_match_all('/^--([^\r\n-][^\r\n]*)$/m', $raw, $m) > 0) {
			foreach ($m[1] as $boundary) {
				$secrets[] = trim($boundary);
			}
		}

		return $secrets;
	}

	public function testTruncationNeverThrowsAndLogsOnlyReasonCodes(): void
	{
		$files = self::corpusFiles();
		self::assertCount(8, $files);
		foreach ([20261222, 987654, 424242] as $seed) {
			mt_srand($seed);
			foreach ($files as $file) {
				$raw = (string)file_get_contents($file);
				$len = strlen($raw);
				$secrets = self::secrets($raw);
				for ($cut = 0; $cut < 100; $cut++) {
					$truncated = substr($raw, 0, mt_rand(0, $len));
					$label = basename($file) . ' seed ' . $seed . ' cut ' . $cut;
					$this->logger->records = [];
					// Neither adapter may throw on truncated input.
					$tree = MimeTree::fromRawMessage($truncated);
					$text = MailToText::extractBestMimeText($truncated);
					self::assertIsString($text, $label);

					// DC-12.4: tree-local error codes only.
					$allowedErrors = ['empty', 'boundary_unterminated', 'depth_exceeded', 'too_many_parts', 'unknown_encoding', 'invalid_part'];
					$errors = [$tree->error()];
					foreach ($tree->leaves() as $leaf) {
						$errors[] = $leaf->error();
					}
					foreach ($errors as $error) {
						if ($error !== null) {
							self::assertContains($error, $allowedErrors);
						}
					}

					if (trim($truncated) !== '' && ($tree->error() !== null || $tree->bestText() === '')) {
						$fallbacks = array_values(array_filter(
							$this->mimeTreeRecords(),
							static fn (array $r): bool => ($r['context']['fallback'] ?? null) === true,
						));
						self::assertNotEmpty($fallbacks, $label . ' missing fallback log');
						self::assertContains(
							$fallbacks[0]['context']['reason'] ?? null,
							['empty', 'boundary_unterminated', 'depth_exceeded', 'too_many_parts', 'unknown_encoding', 'invalid_part'],
						);
					}

					$logBlob = json_encode($this->logger->records, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
					self::assertIsString($logBlob);
					foreach ($secrets as $secret) {
						self::assertStringNotContainsString($secret, $logBlob, $label . ' leaked ' . $secret);
					}
				}
			}
		}
	}

	public function testValidCorpusMessageEmitsNoFallbackLog(): void
	{
		foreach (self::corpusFiles() as $file) {
			$this->logger->records = [];
			MailToText::extractBestMimeText((string)file_get_contents($file));
			$records = $this->mimeTreeRecords();
			self::assertCount(1, $records, basename($file));
			self::assertFalse($records[0]['context']['fallback']);
			self::assertArrayNotHasKey('reason', $records[0]['context']);
		}
	}

	public function testLogContextCarriesCountsAndNoContent(): void
	{
		MailToText::extractBestMimeText((string)file_get_contents(self::corpusFiles()[0]));
		$context = $this->mimeTreeRecords()[0]['context'];
		self::assertSame('ticketcheck', $context['app']);
		self::assertIsInt($context['parts']);
		self::assertIsInt($context['leaves']);
		self::assertIsInt($context['depth']);
		self::assertIsArray($context['kinds']);
		self::assertSame(['app', 'fallback', 'parts', 'leaves', 'kinds', 'depth'], array_keys($context));
	}

	public function testFallbackFailureFloorsAtEmptyText(): void
	{
		MailToText::setLegacyFallbackForTesting(static function (): string {
			throw new \RuntimeException('fallback exploded');
		});
		try {
			// Declared boundary that never appears → no body → fallback path.
			$raw = "Content-Type: multipart/mixed; boundary=never-used\r\n\r\njust text\r\n";
			self::assertSame('', MailToText::extractBestMimeText($raw));
		} finally {
			MailToText::setLegacyFallbackForTesting(null);
		}
	}

	public function testTruncatedMultipartFallsBackAndStillReturnsReadableText(): void
	{
		$raw = "Content-Type: multipart/alternative; boundary=\"broken-bnd\"\r\n\r\n"
			. "--broken-bnd\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
			. "Dieser Text ist noch lesbar, aber die Mail ist abgeschnitten.\r\n"
			. "--broken-bnd\r\nContent-Type: text/html; charset=utf-8\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. 'PGh0bWw+PGJvZHk+PHA+aGFsY'; // cut base64, no closing boundary
		$tree = MimeTree::fromRawMessage($raw);
		self::assertSame('boundary_unterminated', $tree->error());
		self::assertSame(
			'Dieser Text ist noch lesbar, aber die Mail ist abgeschnitten.',
			MailToText::extractBestMimeText($raw),
		);
		$records = $this->mimeTreeRecords();
		self::assertNotEmpty($records);
		self::assertTrue($records[0]['context']['fallback']);
		self::assertSame('boundary_unterminated', $records[0]['context']['reason']);
	}

	public function testRandomGarbageNeverThrows(): void
	{
		mt_srand(424242);
		for ($i = 0; $i < 100; $i++) {
			$len = mt_rand(0, 4000);
			$blob = '';
			for ($j = 0; $j < $len; $j++) {
				$blob .= chr(mt_rand(0, 255));
			}
			$tree = MimeTree::fromRawMessage($blob);
			self::assertInstanceOf(\OCA\Ticketcheck\Support\Mime\MimePart::class, $tree);
			self::assertIsString(MailToText::extractBestMimeText($blob));
		}
	}
}

/** Minimal PSR-3 capture logger for assertions. */
final class CapturingLogger extends AbstractLogger
{
	/** @var list<array{level: mixed, message: string, context: array<string,mixed>}> */
	public array $records = [];

	public function log($level, string|\Stringable $message, array $context = []): void
	{
		$this->records[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
	}
}
