<?php

declare(strict_types=1);

/**
 * Centralized email preferences for helpdesk users.
 * Security-critical: Users can ONLY control their own preferences.
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCA\Ticketcheck\Db\GuestPrefMapper;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Manages per-user email notification preferences.
 * All preference checks respect: 1) global app switch, 2) user's individual opt-in/out.
 */
class EmailPreferencesService
{
    private const APP_ID = 'ticketcheck';

    /** Preference key constants - used for IConfig getUserValue/setUserValue */
    public const PREF_DAILY_DIGEST = 'receive_daily_digest';
    public const PREF_WEEKLY_DIGEST = 'receive_weekly_digest';
    public const PREF_TICKET_ASSIGNMENT = 'receive_ticket_assignment';
    public const PREF_NEW_TICKET_IN_PROJECT = 'receive_new_ticket_in_project';
    public const PREF_CUSTOMER_REPLY = 'receive_customer_reply';
    public const PREF_PROJECT_MEMBER_ADDED = 'receive_project_member_added';

    /** Guest-only preference keys (for customers receiving ticket notifications) */
    public const PREF_GUEST_TICKET_CREATED = 'receive_guest_ticket_created';
    public const PREF_GUEST_TICKET_UPDATED = 'receive_guest_ticket_updated';
    public const PREF_GUEST_TICKET_STATUS_CHANGED = 'receive_guest_ticket_status_changed';
    public const PREF_GUEST_TICKET_COMMENT = 'receive_guest_ticket_comment';

    /** All valid preference keys for validation (internal users) */
    private const VALID_KEYS = [
        self::PREF_DAILY_DIGEST,
        self::PREF_WEEKLY_DIGEST,
        self::PREF_TICKET_ASSIGNMENT,
        self::PREF_NEW_TICKET_IN_PROJECT,
        self::PREF_CUSTOMER_REPLY,
        self::PREF_PROJECT_MEMBER_ADDED,
    ];

    /** Guest preference keys */
    private const GUEST_VALID_KEYS = [
        self::PREF_GUEST_TICKET_CREATED,
        self::PREF_GUEST_TICKET_UPDATED,
        self::PREF_GUEST_TICKET_STATUS_CHANGED,
        self::PREF_GUEST_TICKET_COMMENT,
    ];

    /** All keys (for combined forms) - built at runtime to avoid PHP const limitations */
    private static function getAllValidKeys(): array
    {
        return array_merge(self::VALID_KEYS, self::GUEST_VALID_KEYS);
    }

    /**
     * FM-19 (#19): canonical PREF key -> global app-value map (single source;
     * service check, settings payload, template roster and transfer manifest
     * all derive from it). Missing global key = enabled = today's behaviour.
     * Auth/test/SLA/null-type watcher mail is never in this map (NN-01/NN-03).
     */
    public const PREF_TO_GLOBAL_KEY = [
        self::PREF_DAILY_DIGEST => 'daily_digest_enabled',
        self::PREF_WEEKLY_DIGEST => 'weekly_digest_enabled',
        self::PREF_TICKET_ASSIGNMENT => 'ticket_assignment_email_enabled',
        self::PREF_NEW_TICKET_IN_PROJECT => 'new_ticket_in_project_email_enabled',
        self::PREF_CUSTOMER_REPLY => 'customer_reply_email_enabled',
        self::PREF_PROJECT_MEMBER_ADDED => 'project_member_added_email_enabled',
        self::PREF_GUEST_TICKET_CREATED => 'guest_ticket_created_email_enabled',
        self::PREF_GUEST_TICKET_UPDATED => 'guest_ticket_updated_email_enabled',
        self::PREF_GUEST_TICKET_STATUS_CHANGED => 'guest_ticket_status_changed_email_enabled',
        self::PREF_GUEST_TICKET_COMMENT => 'guest_ticket_comment_email_enabled',
    ];

    /** The 8 FM-19 per-type globals added by #19 (digests pre-existed). */
    public const NEW_GLOBAL_KEYS = [
        'ticket_assignment_email_enabled',
        'new_ticket_in_project_email_enabled',
        'customer_reply_email_enabled',
        'project_member_added_email_enabled',
        'guest_ticket_created_email_enabled',
        'guest_ticket_updated_email_enabled',
        'guest_ticket_status_changed_email_enabled',
        'guest_ticket_comment_email_enabled',
    ];

    private const DEFAULT_VALUE = 'yes';

    public function __construct(
        private IConfig $config,
        private ?GuestPrefMapper $guestPrefs = null,
        private ?LoggerInterface $logger = null
    ) {
    }

    /** Global app-value for a PREF key (FM-19 map), or null for unknown keys. */
    public static function globalKeyFor(string $preferenceKey): ?string
    {
        return self::PREF_TO_GLOBAL_KEY[$preferenceKey] ?? null;
    }

    /**
     * FM-25 (#25): key => globally-enabled map over a surface's pref roster.
     * One read model both preference UIs render "Disabled by administrator"
     * from. Pure read per key — suppression logging stays in the send path
     * (globalTypeAllows), never here.
     *
     * @param list<string> $keys
     * @return array<string, bool>
     */
    public function globalEnabledMap(array $keys): array
    {
        $map = [];
        foreach ($keys as $key) {
            $map[$key] = $this->globalTypeEnabled($key);
        }
        return $map;
    }

    /**
     * FM-19 step 3: is this mail type globally enabled (no user involved)?
     * Used by FM-20's mailbox leg. Unknown key -> false (fail closed).
     * Pure read — no logging (suppression logging lives in userWantsEmail()).
     */
    public function globalTypeEnabled(string $preferenceKey): bool
    {
        $globalKey = self::globalKeyFor($preferenceKey);
        if ($globalKey === null) {
            return false;
        }
        return $this->config->getAppValue(self::APP_ID, $globalKey, 'yes') === 'yes';
    }

    /**
     * Map check with the layer-distinguishing log line (AC-19.1): one line per
     * suppressed evaluation, preference/global keys only — no uid, no address.
     */
    private function globalTypeAllows(string $preferenceKey): bool
    {
        $globalKey = self::globalKeyFor($preferenceKey);
        if ($globalKey === null) {
            return false;
        }
        if ($this->config->getAppValue(self::APP_ID, $globalKey, 'yes') === 'yes') {
            return true;
        }
        try {
            $logger = $this->logger ?? \OCP\Server::get(LoggerInterface::class);
            $logger->info('ticketcheck.email_global_type_off', [
                'preference_key' => $preferenceKey,
                'global_key' => $globalKey,
            ]);
        } catch (\Throwable) {
            // Logging must never break preference evaluation.
        }
        return false;
    }

    /**
     * Check if a user wants to receive a specific type of email.
     * Always checks: 1) global email_notifications_enabled, 2) user preference.
     *
     * @param string|null $userId User ID (null = skip user pref)
     * @param string $preferenceKey One of self::PREF_* constants
     */
    public function userWantsEmail(?string $userId, string $preferenceKey): bool
    {
        $allKeys = self::getAllValidKeys();
        if (!in_array($preferenceKey, $allKeys, true)) {
            return false;
        }

        // Global switch: if email is disabled app-wide, nobody gets emails
        $globalEnabled = $this->config->getAppValue(self::APP_ID, 'email_notifications_enabled', 'yes') === 'yes';
        if (!$globalEnabled) {
            return false;
        }

        // FM-19: per-type global switch via the canonical map (subsumes the
        // former digest-only branches; same keys/defaults, plus the log line).
        if (!$this->globalTypeAllows($preferenceKey)) {
            return false;
        }

        // No user ID
        if ($userId === null || $userId === '') {
            return false;
        }

        $identityId = PortalActorResolver::identityIdForActor($userId);
        if ($identityId !== null) {
            if ($this->guestPrefs === null) {
                return true; // mapper unwired (tests) — keep legacy default
            }
            $map = $this->guestPrefs->mapForIdentity($identityId);
            return ($map[$preferenceKey] ?? self::DEFAULT_VALUE) === 'yes';
        }

        $value = $this->config->getUserValue($userId, self::APP_ID, $preferenceKey, self::DEFAULT_VALUE);
        return $value === 'yes';
    }

    /**
     * Get all email preferences for a user.
     * Uses legacy 'receive_digest' if 'receive_daily_digest' not yet set.
     *
     * @param string $userId User ID
     * @param bool $includeGuestPrefs Include guest-only preferences (for guest users)
     * @return array<string, string> Map of preference key => 'yes'|'no'
     */
    public function getUserPreferences(string $userId, bool $includeGuestPrefs = false): array
    {
        $keys = $includeGuestPrefs ? self::getAllValidKeys() : self::VALID_KEYS;
        $identityId = PortalActorResolver::identityIdForActor($userId);
        if ($identityId !== null) {
            $map = $this->guestPrefs?->mapForIdentity($identityId) ?? [];
            $prefs = [];
            foreach (self::GUEST_VALID_KEYS as $key) {
                $prefs[$key] = $map[$key] ?? self::DEFAULT_VALUE;
            }
            return $prefs;
        }
        $prefs = [];
        foreach ($keys as $key) {
            $prefs[$key] = $this->config->getUserValue($userId, self::APP_ID, $key, self::DEFAULT_VALUE);
        }
        // Backward compat: legacy receive_digest overrides receive_daily_digest when new key not set
        $newValue = $this->config->getUserValue($userId, self::APP_ID, self::PREF_DAILY_DIGEST, '');
        if ($newValue === '') {
            $legacy = $this->config->getUserValue($userId, self::APP_ID, 'receive_digest', '');
            if ($legacy !== '') {
                $prefs[self::PREF_DAILY_DIGEST] = $legacy;
            }
        }
        return $prefs;
    }

    /**
     * Set a single preference for a user.
     * SECURITY: Caller MUST ensure $userId is the current user (never from request).
     *
     * @param string $userId Must be the authenticated user's ID
     * @param string $key One of self::PREF_* constants
     * @param string $value 'yes' or 'no'
     */
    public function setUserPreference(string $userId, string $key, string $value): void
    {
        if (!in_array($key, self::getAllValidKeys(), true)) {
            throw new \InvalidArgumentException('Invalid preference key: ' . $key);
        }
        $normalized = ($value === 'yes' || $value === '1' || $value === true) ? 'yes' : 'no';
        $identityId = PortalActorResolver::identityIdForActor($userId);
        if ($identityId !== null) {
            $this->guestPrefs?->upsert($identityId, $key, $normalized);
            return;
        }
        $this->config->setUserValue($userId, self::APP_ID, $key, $normalized);
    }

    /**
     * Set multiple preferences at once.
     * SECURITY: Caller MUST ensure $userId is the current user.
     *
     * @param string $userId Must be the authenticated user's ID
     * @param array<string, string> $preferences Map of key => 'yes'|'no'
     */
    public function setUserPreferences(string $userId, array $preferences): void
    {
        foreach ($preferences as $key => $value) {
            if (in_array($key, self::getAllValidKeys(), true)) {
                $this->setUserPreference($userId, $key, (string) $value);
            }
        }
    }

    /**
     * Returns all valid preference keys for UI/API.
     *
     * @param bool $includeGuest Include guest preference keys
     * @return list<string>
     */
    public static function getValidKeys(bool $includeGuest = false): array
    {
        return array_values($includeGuest ? self::getAllValidKeys() : self::VALID_KEYS);
    }

    /**
     * Returns guest-only preference keys.
     *
     * @return list<string>
     */
    public static function getGuestValidKeys(): array
    {
        return self::GUEST_VALID_KEYS;
    }

    /**
     * Legacy key mapping: NotificationJob uses 'receive_digest', we use 'receive_daily_digest'.
     * This ensures backward compatibility with existing user values.
     */
    public function userWantsDailyDigest(string $userId): bool
    {
        // FM-19/AC-19.3: the legacy path must not bypass the daily global.
        if (!$this->globalTypeAllows(self::PREF_DAILY_DIGEST)) {
            return false;
        }
        // Support legacy key for existing installations
        $legacy = $this->config->getUserValue($userId, self::APP_ID, 'receive_digest', '');
        if ($legacy !== '') {
            return $legacy === 'yes';
        }
        return $this->userWantsEmail($userId, self::PREF_DAILY_DIGEST);
    }
}
