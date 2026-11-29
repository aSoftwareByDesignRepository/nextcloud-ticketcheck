<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support;

use OCA\Ticketcheck\Support\Linkify;
use PHPUnit\Framework\TestCase;

/**
 * Contract for the escape-then-wrap linkifier: raw stored text in,
 * HTML-safe out, http(s) URLs anchored. The regex sees ESCAPED text —
 * `&quot;`/`&lt;`/`&#039;` are entities there and must terminate a URL
 * match exactly like the raw `"`/`<`/`'` they encode.
 */
class LinkifyTest extends TestCase
{
	public function testWrapsBareUrl(): void
	{
		$out = Linkify::linkify('see https://example.org/x for details');
		self::assertSame(
			'see <a href="https://example.org/x" target="_blank" rel="noopener noreferrer">'
			. 'https://example.org/x</a> for details',
			$out
		);
	}

	public function testEscapesBodyAndDoesNotWrapJavascript(): void
	{
		$out = Linkify::linkify('<script>alert(1)</script> javascript:alert(2)');
		self::assertStringNotContainsString('<script>', $out);
		self::assertStringNotContainsString('href', $out);
	}

	public function testQueryEntitiesStayInsideTheUrl(): void
	{
		// Raw "&" becomes &amp; — the one entity that belongs inside a URL.
		$out = Linkify::linkify('https://a.de/?x=1&y=2');
		self::assertStringContainsString('href="https://a.de/?x=1&amp;y=2"', $out);
	}

	public function testTrailingQuoteEntityTerminatesTheUrl(): void
	{
		// Regression (audit F-05): raw `"` directly after a URL escapes to
		// `&quot;` — the entity must END the match, not glue onto the href.
		$out = Linkify::linkify('see "https://a.de/page" now');
		self::assertSame(
			'see &quot;<a href="https://a.de/page" target="_blank" rel="noopener noreferrer">'
			. 'https://a.de/page</a>&quot; now',
			$out
		);
	}

	public function testTrailingSingleQuoteEntityTerminatesTheUrl(): void
	{
		// Raw ' escapes to &#039; under ENT_QUOTES — same boundary rule.
		$out = Linkify::linkify("https://a.de/page'end");
		self::assertSame(
			'<a href="https://a.de/page" target="_blank" rel="noopener noreferrer">'
			. 'https://a.de/page</a>&#039;end',
			$out
		);
	}

	public function testAngleBracketEntityTerminatesTheUrl(): void
	{
		$out = Linkify::linkify('https://a.de<x>');
		self::assertSame(
			'<a href="https://a.de" target="_blank" rel="noopener noreferrer">https://a.de</a>&lt;x&gt;',
			$out
		);
	}

	public function testTrailingProsePunctuationStaysOutside(): void
	{
		$out = Linkify::linkify('(see https://a.de/x).');
		self::assertStringContainsString('</a>).', $out);
	}

	public function testPlainTextWithoutUrlPassesThroughEscaped(): void
	{
		$out = Linkify::linkify('Tom & Jerry <3 "quoted"');
		self::assertSame('Tom &amp; Jerry &lt;3 &quot;quoted&quot;', $out);
	}
}
