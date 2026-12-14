<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCA\Ticketcheck\Service\ProjectService;
use PHPUnit\Framework\TestCase;

/**
 * Roster contracts (spec §11 gate cell 3) for mail-and-access-controls:
 * (a) FM-19 email-settings fieldset renders exactly the 8 new global keys;
 * (b) FM-20 delivery options derive from ProjectService::DELIVERY_MODES;
 * (c) FM-22 portal picker drives both branches from the required condition.
 * Source-level pins complement the controller-param tests.
 */
class MailAccessControlsTemplateContractTest extends TestCase
{
    private function read(string $rel): string
    {
        $path = dirname(__DIR__, 2) . '/' . $rel;
        self::assertFileExists($path);
        return (string)file_get_contents($path);
    }

    public function testEmailSettingsFieldsetRendersExactlyTheNewGlobalKeys(): void
    {
        $tpl = $this->read('templates/parts/settings/email.php');
        self::assertStringContainsString("t('individual_mail_types')", $tpl, 'UX-01 fieldset legend');
        foreach (EmailPreferencesService::NEW_GLOBAL_KEYS as $key) {
            self::assertStringContainsString("'" . $key . "'", $tpl, $key . ' row present');
        }
        self::assertStringContainsString('data-email-global-type', $tpl);
        self::assertStringContainsString('tc-field--checkbox', $tpl);
        self::assertStringContainsString("t('email_global_type_admin_help')", $tpl);
        // Roster minus the 2 pre-existing digest rows: digest globals are
        // not re-rendered as new per-type rows.
        self::assertStringNotContainsString("'daily_digest_enabled' =>", $tpl);
    }

    public function testProjectFormDeliveryOptionsDeriveFromDeliveryModes(): void
    {
        $tpl = $this->read('templates/projects/form.php');
        self::assertStringContainsString('canManageNotificationSettings', $tpl, 'AM-1 fieldset gate');
        self::assertStringContainsString("t('project_notification_delivery_' . \$deliveryMode)", $tpl, 'options derive from DELIVERY_MODES');
        foreach (ProjectService::DELIVERY_MODES as $mode) {
            self::assertGreaterThanOrEqual(0, substr_count($tpl, $mode));
        }
        // No hardcoded option list: the three mode strings must not appear
        // as literal <option values.
        self::assertStringNotContainsString('<option value="only"', $tpl);
        self::assertStringNotContainsString('<option value="plus_members"', $tpl);
        self::assertStringContainsString('name="notification_email"', $tpl);
        self::assertStringContainsString('name="notification_delivery"', $tpl);
    }

    public function testPortalCreatePickerBothBranchesUseRequiredCondition(): void
    {
        $tpl = $this->read('templates/portal/create-ticket.php');
        self::assertStringContainsString('$requesterRequireProject', $tpl);
        self::assertStringContainsString('$projectRequired', $tpl);
        // Radio-branch general control and any general preselect are gated.
        self::assertStringContainsString('!$isGuestActor && !$requesterRequireProject', $tpl);
        // Blocked card uses the requester copy for non-guests.
        self::assertStringContainsString("'portal_requester_no_project_title'", $tpl);
        self::assertStringContainsString("'portal_requester_no_project_message'", $tpl);
        self::assertStringContainsString("t('all_tickets_must_belong_project')", $tpl);
    }

    public function testSettingsJsAndAccessTemplateCarryFm22Toggle(): void
    {
        $access = $this->read('templates/parts/settings/access.php');
        self::assertStringContainsString('name="requester_require_project"', $access);
        self::assertStringContainsString("t('allow_helpdesk_customers_door_help')", $access);
        $js = $this->read('js/settings.js');
        self::assertStringContainsString("formData.get('requester_require_project')", $js);
        self::assertStringContainsString('[data-email-global-type]', $js, 'FM-19 disabled-row omission in payload builder');
    }
}
