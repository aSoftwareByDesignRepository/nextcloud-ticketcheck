<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Support\Mime;

/**
 * The six MIME leaf kinds of the typed tree, plus the container marker.
 *
 * Constants only on purpose: classification rules live in {@see MimePart},
 * so there is exactly one place that decides "what is this part?".
 */
final class MimeKind
{
	public const CONTAINER = 'container';
	public const BODY_TEXT = 'body_text';
	public const BODY_HTML = 'body_html';
	public const FILE = 'file';
	public const EMBEDDED = 'embedded';
	public const CALENDAR = 'calendar';
	public const FORWARD = 'forward';

	/** @var list<string> */
	public const LEAVES = [
		self::BODY_TEXT,
		self::BODY_HTML,
		self::FILE,
		self::EMBEDDED,
		self::CALENDAR,
		self::FORWARD,
	];
}
