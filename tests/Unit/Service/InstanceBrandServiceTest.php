<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Service\InstanceBrandService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

class InstanceBrandServiceTest extends TestCase
{
    private function serviceReturning(mixed $value): InstanceBrandService
    {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')
            ->with('theming', 'name', InstanceBrandService::FALLBACK_NAME)
            ->willReturn($value);
        return new InstanceBrandService($config);
    }

    public function testCustomThemedNameIsReturnedTrimmed(): void
    {
        $service = $this->serviceReturning('  Acme Workspace  ');
        self::assertSame('Acme Workspace', $service->name());
    }

    public function testDefaultThemingNamePassesThrough(): void
    {
        $service = $this->serviceReturning('Nextcloud');
        self::assertSame('Nextcloud', $service->name());
    }

    /**
     * @dataProvider blankNames
     */
    public function testBlankOrWhitespaceNameFallsBackToNextcloud(string $stored): void
    {
        $service = $this->serviceReturning($stored);
        self::assertSame(InstanceBrandService::FALLBACK_NAME, $service->name());
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function blankNames(): array
    {
        return [
            'empty string' => [''],
            'spaces only' => ['   '],
            'tabs and newlines' => ["\t\n  \r"],
        ];
    }
}
