<?php

declare(strict_types=1);

/**
 * NN-01 redirect-target validator vectors (spec §9.2, issue #37).
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Tests\Unit\Support;

use OCA\Ticketcheck\Support\LocalRedirect;
use PHPUnit\Framework\TestCase;

class LocalRedirectTest extends TestCase
{
    public function testAcceptsDeepPortalPathWithQueryUnchanged(): void
    {
        $uri = '/index.php/apps/ticketcheck/portal/tickets/create?x=1';
        self::assertSame($uri, LocalRedirect::safeTarget($uri));
    }

    public function testAcceptsShortPortalPath(): void
    {
        $uri = '/apps/ticketcheck/portal';
        self::assertSame($uri, LocalRedirect::safeTarget($uri));
    }

    /**
     * @dataProvider rejectedTargets
     */
    public function testRejectsUnsafeTargets(?string $uri): void
    {
        self::assertNull(LocalRedirect::safeTarget($uri));
    }

    /**
     * @return array<string, array{0:?string}>
     */
    public static function rejectedTargets(): array
    {
        return [
            'protocol-relative host' => ['//evil.example/x'],
            'absolute https URL' => ['https://evil.example/x'],
            'absolute http URL' => ['http://evil.example/x'],
            'backslash host escape' => ['/\\evil'],
            'crlf header injection' => ["/x\r\nY: z"],
            'lf header injection' => ["/x\nY: z"],
            'javascript scheme' => ['javascript:alert(1)'],
            'data scheme' => ['data:text/html,<script>alert(1)</script>'],
            'empty string' => [''],
            'null' => [null],
            'relative path without leading slash' => ['apps/ticketcheck/portal'],
            'leading whitespace hides scheme' => [' https://evil.example/x'],
            'triple-slash host' => ['///evil.example/x'],
        ];
    }

    public function testRejectsOversizedTarget(): void
    {
        $uri = '/portal/' . str_repeat('a', LocalRedirect::MAX_LENGTH);
        self::assertGreaterThan(LocalRedirect::MAX_LENGTH, strlen($uri));
        self::assertNull(LocalRedirect::safeTarget($uri));
    }

    public function testAcceptsTargetAtLengthCap(): void
    {
        // Leading slash + exactly (MAX_LENGTH - 1) more bytes == MAX_LENGTH.
        $uri = '/' . str_repeat('a', LocalRedirect::MAX_LENGTH - 1);
        self::assertSame(LocalRedirect::MAX_LENGTH, strlen($uri));
        self::assertSame($uri, LocalRedirect::safeTarget($uri));
    }

    public function testKeepsLocalQueryValuesContainingUrls(): void
    {
        // A URL inside the query string is data, not a leading scheme — the
        // target itself remains a root-relative local path.
        $uri = '/index.php/login?redirect_url=%2Fapps%2Fticketcheck%2Fportal';
        self::assertSame($uri, LocalRedirect::safeTarget($uri));
    }
}
