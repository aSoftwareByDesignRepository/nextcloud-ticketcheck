<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Service\LocaleFormatService;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/**
 * Roster contract for the guest language switcher (#23, persona/config gate):
 * rendered options and accepted codes must be exactly the shipped l10n/*.json
 * locales — never a hardcoded subset. Adding/removing a shipped locale must
 * update this roster AND L10nPlaceholderParityTest::rosteredLocales() together;
 * a mismatch here is the tripwire, not a silent skip.
 */
final class LocaleRosterContractTest extends TestCase
{
    /** @var list<string> */
    private const EXPECTED_ROSTER = ['da', 'de', 'en', 'es', 'fr', 'it', 'nb', 'nl', 'pl', 'pt', 'pt_BR', 'ru', 'sv', 'tr', 'zh_CN', 'zh_TW'];

    private function service(): LocaleFormatService
    {
        return new LocaleFormatService(
            $this->createMock(IFactory::class),
            $this->createMock(IDateTimeFormatter::class),
            $this->createMock(IUserSession::class),
            $this->createMock(IDateTimeZone::class),
            $this->createMock(IConfig::class),
        );
    }

    public function testAvailableLocalesMatchShippedCatalogRoster(): void
    {
        $shipped = array_map(
            static fn (string $p): string => basename($p, '.json'),
            glob(dirname(__DIR__, 2) . '/l10n/*.json') ?: [],
        );
        sort($shipped, SORT_STRING);

        self::assertSame(self::EXPECTED_ROSTER, $shipped, 'Shipped l10n roster changed — update EXPECTED_ROSTER here and L10nPlaceholderParityTest::rosteredLocales() in the same change.');
        self::assertSame(self::EXPECTED_ROSTER, $this->service()->availableLocales());
    }

    public function testGuestLanguageOptionsCoverEveryShippedLocaleExactlyOnce(): void
    {
        $codes = array_column($this->service()->guestLanguageOptions(), 'code');

        self::assertSame(self::EXPECTED_ROSTER, $codes);
        self::assertSame($codes, array_unique($codes), 'Duplicate locale in switcher options.');
    }

    public function testNormalizeGuestLocaleAcceptsEveryShippedSpelling(): void
    {
        $service = $this->service();
        foreach (self::EXPECTED_ROSTER as $code) {
            self::assertSame($code, $service->normalizeGuestLocale($code));
            // Browser/Accept-Language spellings: dashes and case variants.
            self::assertSame($code, $service->normalizeGuestLocale(str_replace('_', '-', $code)));
            self::assertSame($code, $service->normalizeGuestLocale(strtoupper($code)));
        }
    }

    public function testNormalizeGuestLocaleRejectsNonShippedCodes(): void
    {
        $service = $this->service();
        // 'en_GB'/'en_US' are real locales but NOT shipped — strict roster only.
        foreach (['xx', '', '   ', 'en_GB', 'en_US', 'english', 'en-US-x', '../de', 'de.json'] as $raw) {
            self::assertNull($service->normalizeGuestLocale($raw), sprintf('"%s" must not normalize to a shipped locale.', $raw));
        }
    }
}
