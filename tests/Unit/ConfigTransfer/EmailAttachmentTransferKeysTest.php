<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\ConfigTransfer;

use OCA\Ticketcheck\ConfigTransfer\TransferHooks;
use OCA\Ticketcheck\ConfigTransfer\TransferManifest;
use OCA\Ticketcheck\Service\EmailHeaderSanitizer;
use OCA\Ticketcheck\Service\PermissionService;
use OCA\Ticketcheck\Service\UpgradeBackupService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-07 (email-attachment-fidelity): both egress keys ride the config
 * transfer as plain email-section values — the toggle normalizes via the
 * yes/no list, the byte cap clamps to the validated 0..25 MiB range.
 */
final class EmailAttachmentTransferKeysTest extends TestCase
{
	public function testAttachmentKeysAreDeclaredPlainInEmailSection(): void
	{
		$keys = (new TransferManifest())->keys();

		foreach (['email_attachments_enabled', 'email_attachments_max_total_bytes'] as $key) {
			self::assertArrayHasKey($key, $keys);
			self::assertSame('plain', $keys[$key]['class'] ?? null);
			self::assertSame('email', $keys[$key]['section'] ?? null);
		}
	}

	public function testHooksNormalizeAttachmentValues(): void
	{
		$hooks = new TransferHooks(
			$this->createMock(PermissionService::class),
			new TransferManifest(),
			$this->createMock(UpgradeBackupService::class),
			$this->createMock(EmailHeaderSanitizer::class),
			$this->createMock(LoggerInterface::class),
		);

		self::assertSame('yes', $hooks->normalizeValue('email_attachments_enabled', '1'));
		self::assertSame('no', $hooks->normalizeValue('email_attachments_enabled', 'off'));
		self::assertSame('0', $hooks->normalizeValue('email_attachments_max_total_bytes', '-5'));
		self::assertSame('26214400', $hooks->normalizeValue('email_attachments_max_total_bytes', '99999999'));
		self::assertSame('8388608', $hooks->normalizeValue('email_attachments_max_total_bytes', '8388608'));
	}
}
