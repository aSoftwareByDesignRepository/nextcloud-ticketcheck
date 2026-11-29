<?php

declare(strict_types=1);

/**
 * Escape-then-wrap URL linkifier for stored plain-text bodies
 * (ticket descriptions, comments). Single shared implementation for the
 * staff and portal detail templates — never two diverging regexes.
 *
 * @copyright Copyright (c) 2026, Lara Raffel, Alexander Mäule and Hauke Klünder
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Support;

final class Linkify
{
	/**
	 * Punctuation a prose URL almost never ends with — kept outside the
	 * anchor so "(see https://a.b/x)." doesn't swallow the period.
	 */
	private const TRAILING = '.,;:!?)\'"';

	/**
	 * Escape-then-wrap (never wrap-then-escape → stored XSS). Input is the
	 * RAW stored text; output is HTML-safe with http(s) URLs wrapped in
	 * noopener target=_blank anchors. The regex runs on escaped text, so
	 * every literal `&` starts an entity — `&amp;` is the ONE that belongs
	 * inside a URL (decodes to a query `&`); `&quot;`/`&lt;`/`&gt;`/`&#039;`
	 * must terminate the match just as their raw chars would. Matching
	 * `&` blindly would glue the entity onto href AND let the trailing-
	 * punctuation trim eat its `;` — a broken URL.
	 */
	public static function linkify(string $text): string
	{
		$escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		return (string)preg_replace_callback(
			'/\bhttps?:\/\/(?:[^\s&]|&amp;)+/u',
			static function (array $m): string {
				$url = rtrim($m[0], self::TRAILING);
				$rest = substr($m[0], strlen($url));
				if ($url === '') {
					return $m[0];
				}
				return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">'
					. $url . '</a>' . $rest;
			},
			$escaped
		);
	}
}
