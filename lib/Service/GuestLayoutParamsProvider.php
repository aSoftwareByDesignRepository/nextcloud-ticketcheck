<?php

declare(strict_types=1);

/**
 * Provides all data required by the guest layout template (layout.guest.php).
 * OCP-only: no \OC or internal APIs. Used so the template never touches \OC::$server.
 *
 * @copyright Copyright (c) 2025 Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\L10N\IFactory;
use OCP\IUserSession;

class GuestLayoutParamsProvider
{
    private const APP_ID = 'ticketcheck';
    /** User-scoped flag: guest acknowledged the portal privacy banner (server-side, §6.11). */
    public const USER_CONFIG_GDPR_PORTAL_ACK = 'gdpr_portal_notice_ack';
    private const DEFAULT_THEME_COLOR = '#0082c9';
    private const DEFAULT_PLURAL_FORM = 'nplurals=2; plural=(n != 1);';

    public function __construct(
        private readonly IUserSession $userSession,
        private readonly IAppManager $appManager,
        private readonly IFactory $l10nFactory,
        private readonly IConfig $config,
        private readonly string $themeColor = self::DEFAULT_THEME_COLOR,
        /** @var list<string> */
        private readonly array $enabledThemes = [],
        private readonly ?\OCA\Ticketcheck\Service\PortalActorResolver $actorResolver = null,
        private readonly ?\OCA\Ticketcheck\Db\GuestPrefMapper $guestPrefs = null,
        private readonly ?LocaleFormatService $localeFormat = null,
    ) {
    }

    /**
     * IL10N for guest rendering: the guest's persisted portal language when
     * one exists (identity/session/user value), else the Nextcloud default.
     * Nextcloud-managed actors (kind 'staff') always keep the core-resolved
     * instance — their locale belongs to their NC profile (#23).
     */
    private function portalL10n(): \OCP\IL10N
    {
        if ($this->localeFormat !== null) {
            try {
                $kind = $this->actorResolver?->kind();
                if ($kind !== 'staff') {
                    $guestLang = $this->localeFormat->guestPreferredLocale();
                    if ($guestLang !== null) {
                        return $this->l10nFactory->get(self::APP_ID, $guestLang);
                    }
                }
            } catch (\Throwable) {
                // Fall through to the core-resolved instance.
            }
        }
        return $this->l10nFactory->get(self::APP_ID);
    }

    /**
     * Parameters to merge into every TemplateResponse that uses renderAs 'guest'.
     * Layout template uses only these + Nextcloud-injected $_ keys (requesttoken, content, etc.).
     */
    public function getParams(): array
    {
        $l = $this->portalL10n();
        $bundle = $this->loadBundle($l->getLanguageCode());
        $user = $this->userSession->getUser();
        $gdprDismissed = false;
        if ($user !== null) {
            $gdprDismissed = $this->config->getUserValue(
                $user->getUID(),
                self::APP_ID,
                self::USER_CONFIG_GDPR_PORTAL_ACK,
                '',
            ) !== '';
        } elseif ($this->actorResolver !== null && $this->guestPrefs !== null) {
            // Identity sessions persist the ack per identity, not per browser.
            $identity = $this->actorResolver->currentIdentity();
            if ($identity !== null) {
                $gdprDismissed = ($this->guestPrefs->mapForIdentity((int)$identity->getId())['gdpr_portal_ack'] ?? 'no') === 'yes';
            }
        }

        return [
            'theme_color' => $this->themeColor,
            'helpdesk_translations' => $bundle['translations'],
            // Per-locale plural rule from the shipped catalog itself — the
            // previous hardcoded (n != 1) form mis-pluralized fr/pt_BR/pl/
            // ru/tr/zh_* in guest JS (Atlas round 6 Lens 5).
            'plural_form' => $bundle['pluralForm'] !== '' ? $bundle['pluralForm'] : self::DEFAULT_PLURAL_FORM,
            'enabledThemes' => $this->enabledThemes,
            'l' => $l,
            'user_display_name' => $user !== null ? $user->getDisplayName()
                : ($this->actorResolver?->currentIdentity()?->getDisplayName() ?? 'Guest'),
            'user_display_email' => $user !== null ? (string)$user->getEMailAddress()
                : (string)($this->actorResolver?->currentIdentity()?->getEmail() ?? ''),
            'gdpr_notice_dismissed' => $gdprDismissed,
        ];
    }

    /**
     * Load translations (+ plural form) from l10n/{locale}.json with path
     * traversal protection.
     *
     * @return array{translations: array<string, string>, pluralForm: string}
     */
    private function loadBundle(string $locale): array
    {
        $appPath = $this->appManager->getAppPath(self::APP_ID);
        if ($appPath === null || $appPath === '') {
            return ['translations' => [], 'pluralForm' => ''];
        }

        // Canonical shipped form (pt_BR, zh_CN): normalize separators/case,
        // preserve the region — the previous primary-subtag-only reduction
        // served en/pt where pt_BR/zh_CN bundles exist.
        $normalizedLocale = str_replace('-', '_', trim($locale));
        $shortLocale = 'en';
        if (preg_match('/^([a-z]{2,3})(?:_([a-z]{2,4}))?$/i', $normalizedLocale, $m) === 1) {
            $shortLocale = strtolower($m[1]) . ((isset($m[2]) && $m[2] !== '') ? '_' . strtoupper($m[2]) : '');
        }
        $l10nDir = $appPath . '/l10n';
        $baseReal = realpath($l10nDir);
        if ($baseReal === false) {
            return ['translations' => [], 'pluralForm' => ''];
        }
        $primaryLocale = explode('_', $shortLocale)[0];
        $candidates = array_values(array_unique([$shortLocale, $primaryLocale, 'en']));
        $fileReal = false;
        foreach ($candidates as $candidate) {
            $candidateReal = realpath($l10nDir . '/' . basename($candidate . '.json'));
            if ($candidateReal !== false && str_starts_with($candidateReal, $baseReal) && is_file($candidateReal)) {
                $fileReal = $candidateReal;
                break;
            }
        }
        if ($fileReal === false) {
            return ['translations' => [], 'pluralForm' => ''];
        }

        $content = file_get_contents($fileReal);
        $json = json_decode($content, true);
        if (!is_array($json) || !isset($json['translations']) || !is_array($json['translations'])) {
            return ['translations' => [], 'pluralForm' => ''];
        }

        return [
            'translations' => $json['translations'],
            'pluralForm' => trim((string)($json['pluralForm'] ?? '')),
        ];
    }
}
