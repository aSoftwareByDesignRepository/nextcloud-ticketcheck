<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use IntlDateFormatter;
use OCA\Ticketcheck\AppInfo\Application;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\ISession;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * Locale-aware date/time formatting for TicketCheck templates and client hints.
 */
class LocaleFormatService
{
	private const DEFAULT_LOCALE = 'de';
	private const DEFAULT_TIMEZONE = 'Europe/Berlin';

	private ?string $cachedLocale = null;

	/** @var list<string>|null */
	private ?array $cachedAvailableLocales = null;

	public function __construct(
		private IFactory $l10nFactory,
		private IDateTimeFormatter $dateTimeFormatter,
		private IUserSession $userSession,
		private IDateTimeZone $dateTimeZone,
		private IConfig $config,
		private ?ISession $session = null,
		private ?PortalActorResolver $actorResolver = null,
	) {
	}

	public function locale(): string
	{
		if ($this->cachedLocale !== null) {
			return $this->cachedLocale;
		}
		// External/contained guests: Nextcloud core resolves language from
		// the NC user's core 'lang' pref or Accept-Language — neither can
		// see the portal guest preference (identity locale / session), so
		// the switcher choice was stored but never rendered (Atlas round 6
		// Lens 5). Guest actor kinds therefore win over the default chain.
		// NC-managed actors (kind 'staff') never reach this branch.
		if ($this->actorResolver !== null) {
			try {
				$kind = $this->actorResolver->kind();
				if ($kind === 'identity' || $kind === 'nc_guest') {
					$guestLocale = $this->guestPreferredLocale();
					if ($guestLocale !== null) {
						$this->cachedLocale = $guestLocale;
						return $guestLocale;
					}
				}
			} catch (\Throwable) {
				// Actor resolution must never break locale formatting.
			}
		}
		$user = $this->userSession->getUser();
		$lang = '';
		if ($user !== null) {
			$lang = (string)$this->l10nFactory->getUserLanguage($user);
		}
		if ($lang === '') {
			$lang = (string)$this->config->getAppValue(Application::APP_ID, 'default_locale', '');
		}
		if ($lang === '') {
			try {
				$lang = (string)$this->l10nFactory->findLanguage(Application::APP_ID);
			} catch (\Throwable) {
				$lang = self::DEFAULT_LOCALE;
			}
		}
		if ($lang === '') {
			$lang = self::DEFAULT_LOCALE;
		}
		$this->cachedLocale = $lang;
		return $lang;
	}

	/**
	 * Locales the app ships translations for, derived from l10n/*.json so a
	 * newly shipped locale appears automatically (no hardcoded EN/DE list).
	 *
	 * @return list<string>
	 */
	public function availableLocales(): array
	{
		if ($this->cachedAvailableLocales === null) {
			$locales = [];
			$dir = dirname(__DIR__, 2) . '/l10n';
			foreach (glob($dir . '/*.json') ?: [] as $file) {
				$code = basename($file, '.json');
				if (preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $code) === 1) {
					$locales[] = $code;
				}
			}
			sort($locales, SORT_STRING);
			$this->cachedAvailableLocales = $locales !== [] ? $locales : ['en'];
		}
		return $this->cachedAvailableLocales;
	}

	/**
	 * Normalize a user-supplied language value to a shipped locale code, or
	 * null when the app ships no such locale. Accepts `pt-BR`/`pt_br`/`PT_BR`
	 * spellings and maps them to the canonical shipped code (`pt_BR`).
	 */
	public function normalizeGuestLocale(string $raw): ?string
	{
		$raw = trim($raw);
		if ($raw === '') {
			return null;
		}
		$normalized = str_replace('-', '_', $raw);
		foreach ($this->availableLocales() as $code) {
			if (strcasecmp($code, $normalized) === 0) {
				return $code;
			}
		}
		// Bare primary subtag (e.g. "pt" when only pt_BR ships is NOT enough —
		// stay strict): only an exact shipped code matches.
		return null;
	}

	/**
	 * The external guest's persisted portal language, normalized to a
	 * shipped locale code, or null when the guest never chose one.
	 *
	 * Priority: identity locale (per-identity persisted truth, written by
	 * the language switcher) → session `guest_language` (anonymous/pre-login
	 * choice and just-switched NC-contained guests) → legacy
	 * `ticketcheck/guest_language` user value (contained NC guests created
	 * via GuestUserController). Stale/unshipped values are ignored, never
	 * trusted.
	 *
	 * Callers MUST gate Nextcloud-managed portal users out (their locale
	 * belongs to their NC profile — `PermissionService::isNcManagedPortalUser()`
	 * or actor kind 'staff'); this resolver deliberately does not check
	 * roles itself.
	 */
	public function guestPreferredLocale(): ?string
	{
		if ($this->actorResolver !== null) {
			try {
				$identity = $this->actorResolver->currentIdentity();
				$identityLocale = $identity !== null ? trim((string)($identity->getLocale() ?? '')) : '';
				if ($identityLocale !== '') {
					$normalized = $this->normalizeGuestLocale($identityLocale);
					if ($normalized !== null) {
						return $normalized;
					}
				}
			} catch (\Throwable) {
				// Fall through to the session/user-value sources below.
			}
		}
		if ($this->session !== null) {
			try {
				$sessionLang = trim((string)($this->session->get('guest_language') ?? ''));
				if ($sessionLang !== '') {
					$normalized = $this->normalizeGuestLocale($sessionLang);
					if ($normalized !== null) {
						return $normalized;
					}
				}
			} catch (\Throwable) {
				// Session may be unwired in CLI/background contexts.
			}
		}
		try {
			$user = $this->userSession->getUser();
			if ($user !== null) {
				$value = trim((string)$this->config->getUserValue($user->getUID(), Application::APP_ID, 'guest_language', ''));
				if ($value !== '') {
					return $this->normalizeGuestLocale($value);
				}
			}
		} catch (\Throwable) {
			return null;
		}
		return null;
	}

	/**
	 * Select options for the external-guest language switcher: every shipped
	 * locale with its native-language label. Native names come from intl when
	 * available, falling back to a small static map, then the uppercased code.
	 *
	 * @return list<array{code:string,label:string,short:string}>
	 */
	public function guestLanguageOptions(): array
	{
		$staticLabels = [
			'en' => 'English',
			'de' => 'Deutsch',
			'fr' => 'Français',
			'es' => 'Español',
			'it' => 'Italiano',
			'nl' => 'Nederlands',
			'pl' => 'Polski',
			'pt' => 'Português',
			'pt_BR' => 'Português (Brasil)',
			'ru' => 'Русский',
			'sv' => 'Svenska',
			'nb' => 'Norsk bokmål',
			'da' => 'Dansk',
			'tr' => 'Türkçe',
			'zh_CN' => '简体中文',
			'zh_TW' => '繁體中文',
		];
		$options = [];
		foreach ($this->availableLocales() as $code) {
			$label = $staticLabels[$code] ?? null;
			if ($label === null && class_exists(\Locale::class)) {
				try {
					$display = (string)\Locale::getDisplayLanguage($code, $code);
					if ($display !== '' && $display !== $code) {
						$label = $display;
					}
				} catch (\Throwable) {
					$label = null;
				}
			}
			$options[] = [
				'code' => $code,
				'label' => $label ?? strtoupper(str_replace('_', '-', $code)),
				'short' => strtoupper(str_replace('_', '-', $code)),
			];
		}
		return $options;
	}

	public function timezone(): \DateTimeZone
	{
		try {
			$tz = $this->dateTimeZone->getTimeZone();
			return $tz instanceof \DateTimeZone ? $tz : new \DateTimeZone(self::DEFAULT_TIMEZONE);
		} catch (\Throwable) {
			return new \DateTimeZone(self::DEFAULT_TIMEZONE);
		}
	}

	/** @return array{locale:string, htmlLang:string, timezone:string} */
	public function clientHints(): array
	{
		$locale = $this->locale();
		return [
			'locale' => $locale,
			'htmlLang' => self::canonicalHtmlLangFromLocaleString($locale),
			'timezone' => $this->timezone()->getName(),
		];
	}

	public static function canonicalHtmlLangFromLocaleString(string $raw): string
	{
		$tag = str_replace('_', '-', trim($raw));
		if ($tag === '') {
			return 'de-DE';
		}
		$parts = explode('-', $tag);
		$n = count($parts);
		if ($n >= 2 && strlen($parts[1]) === 2 && ctype_alpha($parts[1])) {
			return strtolower($parts[0]) . '-' . strtoupper($parts[1]);
		}
		if ($n >= 3 && strlen($parts[2]) === 2 && ctype_alpha($parts[2])) {
			return $tag;
		}
		$base = strtolower($parts[0]);
		return match ($base) {
			'de' => 'de-DE',
			'en' => 'en-GB',
			default => $tag,
		};
	}

	public function calendarDayPatternHint(): string
	{
		$lang = strtolower(str_replace('-', '_', $this->locale()));
		if (str_starts_with($lang, 'de')) {
			return 'dd.mm.yyyy';
		}
		if ($lang === 'en_us' || str_starts_with($lang, 'en_us')) {
			return 'mm/dd/yyyy';
		}
		if (str_starts_with($lang, 'en')) {
			return 'dd/mm/yyyy';
		}
		return 'yyyy-mm-dd';
	}

	/**
	 * Inclusive calendar-day range in the account timezone → created_at query bounds (Y-m-d H:i:s).
	 *
	 * @return array{from: ?string, to: ?string}
	 */
	public function storageBoundsForCalendarDays(?string $dateFrom, ?string $dateTo): array
	{
		$tz = $this->timezone();
		$from = $this->calendarDayStartForStorage($dateFrom, $tz);
		$to = $this->calendarDayEndForStorage($dateTo, $tz);

		return ['from' => $from, 'to' => $to];
	}

	private function calendarDayStartForStorage(?string $isoDay, \DateTimeZone $tz): ?string
	{
		if ($isoDay === null || $isoDay === '') {
			return null;
		}
		$day = \DateTimeImmutable::createFromFormat('Y-m-d', $isoDay, $tz);
		if ($day === false || $day->format('Y-m-d') !== $isoDay) {
			return null;
		}

		return $day->setTime(0, 0, 0)->format('Y-m-d H:i:s');
	}

	private function calendarDayEndForStorage(?string $isoDay, \DateTimeZone $tz): ?string
	{
		if ($isoDay === null || $isoDay === '') {
			return null;
		}
		$day = \DateTimeImmutable::createFromFormat('Y-m-d', $isoDay, $tz);
		if ($day === false || $day->format('Y-m-d') !== $isoDay) {
			return null;
		}

		return $day->setTime(23, 59, 59)->format('Y-m-d H:i:s');
	}

	public function formatDate(string $isoDate, string $width = 'long', ?IL10N $l = null): string
	{
		try {
			$date = new \DateTimeImmutable($isoDate, $this->timezone());
		} catch (\Throwable) {
			return $isoDate;
		}
		return $this->intlDate($date, $width, $l);
	}

	/**
	 * @param \DateTimeInterface|int|string $value
	 */
	public function formatDateTime($value, string $dateWidth = 'medium', string $timeWidth = 'short', ?IL10N $l = null): string
	{
		try {
			if ($value instanceof \DateTimeInterface) {
				$ts = $value->getTimestamp();
			} elseif (is_numeric($value)) {
				$ts = (int)$value;
			} else {
				$ts = (new \DateTimeImmutable((string)$value, $this->timezone()))->getTimestamp();
			}
			return $this->dateTimeFormatter->formatDateTime($ts, $dateWidth, $timeWidth, null, $l);
		} catch (\Throwable) {
			return is_string($value) ? $value : '';
		}
	}

	private function intlDate(\DateTimeImmutable $date, string $width, ?IL10N $l): string
	{
		if (class_exists(IntlDateFormatter::class)) {
			$dateStyle = match ($width) {
				'short' => IntlDateFormatter::SHORT,
				'medium' => IntlDateFormatter::MEDIUM,
				'full' => IntlDateFormatter::FULL,
				default => IntlDateFormatter::LONG,
			};
			$fmt = new IntlDateFormatter(
				$this->locale(),
				$dateStyle,
				IntlDateFormatter::NONE,
				$this->timezone(),
				IntlDateFormatter::GREGORIAN
			);
			$out = $fmt->format($date);
			if ($out !== false && $out !== '') {
				return (string)$out;
			}
		}
		try {
			return $this->dateTimeFormatter->formatDate($date->getTimestamp(), $width, null, $l);
		} catch (\Throwable) {
			return $date->format('Y-m-d');
		}
	}
}
