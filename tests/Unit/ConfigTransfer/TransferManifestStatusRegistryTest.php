<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\ConfigTransfer;

use OCA\Ticketcheck\ConfigTransfer\TransferManifest;
use PHPUnit\Framework\TestCase;

final class TransferManifestStatusRegistryTest extends TestCase
{
    public function testStatusRegistryTableIsExportedAsCatalog(): void
    {
        $manifest = new TransferManifest();
        $tables = $manifest->tables();
        $this->assertArrayHasKey('helpdesk_ticket_statuses', $tables);
        $this->assertSame('catalog', $tables['helpdesk_ticket_statuses']['class'] ?? null);
        $this->assertSame('upsert-natural-key', $tables['helpdesk_ticket_statuses']['strategy'] ?? null);
        $this->assertSame(['status_key'], $tables['helpdesk_ticket_statuses']['natural_key'] ?? null);
    }
}
