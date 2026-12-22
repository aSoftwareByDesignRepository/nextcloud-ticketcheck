<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Support;

use OCA\Ticketcheck\Support\ImapLiveProbe;
use PHPUnit\Framework\TestCase;

/**
 * Address extraction must never treat quoted display-name text as a mailbox
 * (W1 PM-01: `"victim@example.com" <attacker@example.com>` is the attacker).
 */
final class ImapLiveProbeAddressTest extends TestCase
{
	public function testQuotedDisplayNameIsNeverAnAddress(): void
	{
		self::assertSame(
			'attacker@example.com',
			ImapLiveProbe::extractEmailAddress('"victim@example.com" <attacker@example.com>')
		);
		self::assertSame(
			'second@example.com',
			ImapLiveProbe::extractEmailAddress('"first@example.com" <second@example.com>')
		);
	}

	public function testPositionalMailboxOrderPreserved(): void
	{
		self::assertSame('j@x.de', ImapLiveProbe::extractEmailAddress('Jürgen <j@x.de>'));
		self::assertSame('a@x.de', ImapLiveProbe::extractEmailAddress('a@x.de, "Office" <b@x.de>'));
	}

	public function testQuotedOnlyValueDoesNotYieldAnAddress(): void
	{
		// Falls back to the raw value, which is not a valid e-mail and is
		// therefore rejected downstream instead of binding the quoted text.
		self::assertSame('"victim@example.com"', ImapLiveProbe::extractEmailAddress('"victim@example.com"'));
	}

	public function testEncodedWordDisplayNameIsNeverAnAddress(): void
	{
		self::assertSame(
			'attacker@example.com',
			ImapLiveProbe::extractEmailAddress('=?utf-8?Q?victim@example.com?= <attacker@example.com>')
		);
		self::assertSame(
			'attacker@example.com',
			ImapLiveProbe::extractEmailAddress('=?UTF-8?B?dmljdGltQGV4YW1wbGUuY29t?= <attacker@example.com>')
		);
	}
}
