<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\ConfigTransfer;

use OCA\Ticketcheck\ConfigTransfer\TransferManifest;
use PHPUnit\Framework\TestCase;

final class TransferManifestDeliveryPolicyTest extends TestCase
{
	public function testExternalLegHourlyCapIsTransferableEmailPolicy(): void
	{
		$spec = (new TransferManifest())->keySpec('external_leg_global_hourly_cap');

		self::assertNotNull($spec);
		self::assertSame('plain', $spec['class']);
		self::assertSame('email', $spec['section']);
	}

	public function testReplyTokenRequirementIsTransferableBooleanRoutingPolicy(): void
	{
		$spec = (new TransferManifest())->keySpec('inbound_imap_require_reply_token');

		self::assertNotNull($spec);
		self::assertSame('plain', $spec['class']);
		self::assertSame('inbound-mail', $spec['section']);
	}
}
