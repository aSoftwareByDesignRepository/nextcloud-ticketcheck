<?php

/**
 * Shared email preference checkboxes (staff + guest).
 * Included from NC personal settings and portal email preferences.
 *
 * Expects: $l (IL10N), $pref (callable), $isGuest (bool)
 * Optional: $_['prefGlobalEnabled'] (array<string,bool>) — keys whose mail
 * type an administrator switched off globally render disabled with the
 * admin hint (#25); absent map = all enabled = legacy render.
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

use OCA\Ticketcheck\Service\EmailPreferencesService;

/** @var \OCP\IL10N $l */
$isGuest = !empty($isGuest);
$pref = $pref ?? static fn (string $key, string $default = 'yes'): string => $default;
$prefGlobalEnabled = is_array($_['prefGlobalEnabled'] ?? null) ? $_['prefGlobalEnabled'] : [];
$prefGloballyOff = static fn (string $key): bool => ($prefGlobalEnabled[$key] ?? true) === false;

$staffDigestPrefs = [
    ['key' => EmailPreferencesService::PREF_DAILY_DIGEST, 'label' => 'email_pref_daily_digest', 'help' => 'email_pref_daily_digest_help'],
    ['key' => EmailPreferencesService::PREF_WEEKLY_DIGEST, 'label' => 'email_pref_weekly_digest', 'help' => 'email_pref_weekly_digest_help'],
];
$staffTicketPrefs = [
    ['key' => EmailPreferencesService::PREF_TICKET_ASSIGNMENT, 'label' => 'email_pref_ticket_assignment', 'help' => 'email_pref_ticket_assignment_help'],
    ['key' => EmailPreferencesService::PREF_NEW_TICKET_IN_PROJECT, 'label' => 'email_pref_new_ticket_in_project', 'help' => 'email_pref_new_ticket_in_project_help'],
    ['key' => EmailPreferencesService::PREF_CUSTOMER_REPLY, 'label' => 'email_pref_customer_reply', 'help' => 'email_pref_customer_reply_help'],
    ['key' => EmailPreferencesService::PREF_PROJECT_MEMBER_ADDED, 'label' => 'email_pref_project_member_added', 'help' => 'email_pref_project_member_added_help'],
];
$guestOnlyPrefs = [
    ['key' => EmailPreferencesService::PREF_GUEST_TICKET_CREATED, 'label' => 'email_pref_guest_ticket_created', 'help' => 'email_pref_guest_ticket_created_help'],
    ['key' => EmailPreferencesService::PREF_GUEST_TICKET_UPDATED, 'label' => 'email_pref_guest_ticket_updated', 'help' => 'email_pref_guest_ticket_updated_help'],
    ['key' => EmailPreferencesService::PREF_GUEST_TICKET_STATUS_CHANGED, 'label' => 'email_pref_guest_ticket_status_changed', 'help' => 'email_pref_guest_ticket_status_changed_help'],
    ['key' => EmailPreferencesService::PREF_GUEST_TICKET_COMMENT, 'label' => 'email_pref_guest_ticket_comment', 'help' => 'email_pref_guest_ticket_comment_help'],
];

$renderPrefRows = static function (array $items) use ($l, $pref, $prefGloballyOff): void {
    foreach ($items as $item):
        $key = $item['key'];
        $inputId = 'pref-' . $key;
        $helpId = $inputId . '-help';
        $globalOff = $prefGloballyOff($key);
        ?>
        <div class="tc-field tc-field--checkbox<?php p($globalOff ? ' tc-email-prefs__row--disabled' : ''); ?>">
            <input type="checkbox" id="<?php p($inputId); ?>" name="<?php p($key); ?>"
                aria-describedby="<?php p($helpId); ?>"
                <?php if ($pref($key) === 'yes') {
                    print_unescaped(' checked');
                } ?>
                <?php if ($globalOff) {
                    p(' disabled');
                } ?>>
            <label for="<?php p($inputId); ?>"><?php p($l->t($item['label'])); ?></label>
        </div>
        <p id="<?php p($helpId); ?>" class="settings-hint tc-field__hint">
            <?php p($l->t($item['help'])); ?><?php if ($globalOff) {
                p(' ' . $l->t('email_pref_disabled_by_admin'));
            } ?>
        </p>
        <?php
    endforeach;
};
?>
<?php if (!$isGuest): ?>
    <div class="tc-email-prefs__block tc-field--full-width">
        <h3 class="tc-email-prefs__heading"><?php p($l->t('email_prefs_digest_section')); ?></h3>
        <?php $renderPrefRows($staffDigestPrefs); ?>
    </div>

    <div class="tc-email-prefs__block tc-field--full-width">
        <h3 class="tc-email-prefs__heading"><?php p($l->t('email_prefs_ticket_section')); ?></h3>
        <?php $renderPrefRows($staffTicketPrefs); ?>
    </div>
<?php endif; ?>

<?php if ($isGuest): ?>
    <div class="tc-email-prefs__block tc-field--full-width">
        <h3 class="tc-email-prefs__heading"><?php p($l->t('email_prefs_guest_section')); ?></h3>
        <?php $renderPrefRows($guestOnlyPrefs); ?>
    </div>
<?php endif; ?>
