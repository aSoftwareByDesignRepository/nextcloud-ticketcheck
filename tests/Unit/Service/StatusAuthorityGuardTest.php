<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

final class StatusAuthorityGuardTest extends TestCase
{
    public function testStatusServiceDelegatesToRegistry(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/lib/Service/StatusService.php');
        $this->assertIsString($src);
        $this->assertStringContainsString('TicketStatusService', $src);
        $this->assertStringNotContainsString('Ticket::', $src);
    }

    public function testMainWritePathsInjectTicketStatusService(): void
    {
        $root = dirname(__DIR__, 3);
        $ticketService = file_get_contents($root . '/lib/Service/TicketService.php');
        $companion = file_get_contents($root . '/lib/Service/CompanionTicketService.php');
        $this->assertIsString($ticketService);
        $this->assertIsString($companion);

        $this->assertStringContainsString('TicketStatusService', $ticketService);
        $this->assertStringContainsString('resolveWriteKey', $ticketService);
        $this->assertStringContainsString('canTransition', $ticketService);

        $this->assertStringContainsString('TicketStatusService', $companion);
        $this->assertStringContainsString('resolveWriteKey', $companion);
        $this->assertStringContainsString('statusLabel', $companion);
        $this->assertStringContainsString('stateClass', $companion);
    }

    public function testStatusKeySelectorsUseShippedRegistryApi(): void
    {
        $this->assertTrue(method_exists(\OCA\Ticketcheck\Service\TicketStatusService::class, 'openKeys'));
        $this->assertTrue(method_exists(\OCA\Ticketcheck\Service\TicketStatusService::class, 'waitingKeys'));
        $this->assertTrue(method_exists(\OCA\Ticketcheck\Service\TicketStatusService::class, 'closedKeys'));
        $this->assertFalse(method_exists(\OCA\Ticketcheck\Service\TicketStatusService::class, 'keysForStateClass'));

        $root = dirname(__DIR__, 3);
        foreach (['lib/Service/CompanionTicketService.php', 'lib/Facade/CrmHelpdeskReadFacade.php'] as $file) {
            $src = file_get_contents($root . '/' . $file);
            $this->assertIsString($src);
            $this->assertStringNotContainsString('keysForStateClass', $src, $file . ' must call the shipped waitingKeys() registry API');
        }
    }
}
