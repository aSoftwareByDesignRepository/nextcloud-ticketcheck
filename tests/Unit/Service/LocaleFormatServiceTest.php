<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Db\GuestIdentity;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\PortalActorResolver;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\ISession;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

class LocaleFormatServiceTest extends TestCase
{
	public function testCanonicalHtmlLangFromLocaleString(): void
	{
		self::assertSame('de-DE', LocaleFormatService::canonicalHtmlLangFromLocaleString('de'));
		self::assertSame('en-GB', LocaleFormatService::canonicalHtmlLangFromLocaleString('en'));
		self::assertSame('de-DE', LocaleFormatService::canonicalHtmlLangFromLocaleString('de_DE'));
	}

	/**
	 * Build a service with the guest-preference sources wired to mocks.
	 *
	 * @param array<string,mixed> $sessionValues
	 */
	private function guestService(array $sessionValues, ?string $identityLocale, string $kind): LocaleFormatService
	{
		$session = $this->createMock(ISession::class);
		$session->method('get')->willReturnCallback(static fn (string $key) => $sessionValues[$key] ?? null);
		$resolver = $this->createMock(PortalActorResolver::class);
		$resolver->method('kind')->willReturn($kind);
		if ($identityLocale !== null) {
			$identity = new GuestIdentity();
			$identity->setLocale($identityLocale);
			$resolver->method('currentIdentity')->willReturn($identity);
		} else {
			$resolver->method('currentIdentity')->willReturn(null);
		}
		return new LocaleFormatService(
			$this->createMock(IFactory::class),
			$this->createMock(IDateTimeFormatter::class),
			$this->createMock(IUserSession::class),
			$this->createMock(IDateTimeZone::class),
			$this->createMock(IConfig::class),
			$session,
			$resolver,
		);
	}

	public function testGuestPreferredLocalePrefersPersistedIdentityLocale(): void
	{
		// Atlas round 6 Lens 5: the switcher persists to identity.locale —
		// rendering must read it back ahead of any stale session value.
		$service = $this->guestService(['guest_language' => 'de'], 'fr', 'identity');
		self::assertSame('fr', $service->guestPreferredLocale());
	}

	public function testGuestPreferredLocaleFallsBackToSessionThenRejectsUnshipped(): void
	{
		$service = $this->guestService(['guest_language' => 'pt-BR'], null, 'identity');
		self::assertSame('pt_BR', $service->guestPreferredLocale());

		$stale = $this->guestService(['guest_language' => '../../etc/passwd'], 'xx', 'identity');
		self::assertNull($stale->guestPreferredLocale());
	}

	public function testLocaleHonoursGuestPreferenceForGuestActorKinds(): void
	{
		$service = $this->guestService([], 'fr', 'identity');
		self::assertSame('fr', $service->locale());
	}

	public function testStorageBoundsForCalendarDaysUsesAccountTimezone(): void
	{
		$service = $this->createPartialMock(LocaleFormatService::class, ['timezone']);
		$service->method('timezone')->willReturn(new \DateTimeZone('Europe/Berlin'));

		$bounds = $service->storageBoundsForCalendarDays('2026-06-15', '2026-06-15');

		self::assertSame('2026-06-15 00:00:00', $bounds['from']);
		self::assertSame('2026-06-15 23:59:59', $bounds['to']);
	}

	public function testStorageBoundsForCalendarDaysRejectsInvalidDays(): void
	{
		$service = $this->createPartialMock(LocaleFormatService::class, ['timezone']);
		$service->method('timezone')->willReturn(new \DateTimeZone('UTC'));

		$bounds = $service->storageBoundsForCalendarDays('2026-13-40', 'not-a-date');

		self::assertNull($bounds['from']);
		self::assertNull($bounds['to']);
	}
}
