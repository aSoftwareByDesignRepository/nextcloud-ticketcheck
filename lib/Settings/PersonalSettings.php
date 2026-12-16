<?php

declare(strict_types=1);

/**
 * Personal settings form for TicketCheck email preferences.
 * Allows each user to control which helpdesk emails they receive.
 * Shows agent prefs for internal users, guest prefs for guests.
 *
 * @copyright Copyright (c) 2025, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Settings;

use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Settings\ISettings;
use OCP\Util;

class PersonalSettings implements ISettings
{
    public function __construct(
        private IUserSession $userSession,
        private EmailPreferencesService $emailPreferences,
        private IGroupManager $groupManager,
        private IURLGenerator $urlGenerator,
        private IFactory $l10nFactory,
        private ?\OCA\Ticketcheck\Agent\AgentSettingsPayload $agentSettings = null
    ) {
    }

    public function getForm(): TemplateResponse
    {
        Util::addScript('ticketcheck', 'personal-settings');
        Util::addStyle('ticketcheck', 'common/tokens');
        Util::addStyle('ticketcheck', 'app');

        $user = $this->userSession->getUser();
        if (!$user) {
            return new TemplateResponse('ticketcheck', 'settings/personal', [
                'preferences' => [],
                'isGuest' => false,
                'prefGlobalEnabled' => [],
                'l' => $this->l10nFactory->get('ticketcheck'),
                'saveUrl' => $this->urlGenerator->linkToRoute('ticketcheck.userPreferences.saveEmailPreferences'),
                'agentAccess' => ['visible' => false],
            ]);
        }

        $userId = $user->getUID();
        $isGuest = $this->groupManager->isInGroup($userId, 'helpdesk_customers');
        $prefs = $this->emailPreferences->getUserPreferences($userId, $isGuest);

        // "AI access (MCP)" — scoped agent tokens (self-mint when enabled).
        // The payload computes visibility; guests never see the section.
        $agentAccess = $this->agentSettings !== null
            ? $this->agentSettings->payload($userId)
            : ['visible' => false];
        if (is_array($agentAccess) && ($agentAccess['visible'] ?? false)) {
            Util::addScript('ticketcheck', 'agent-access');
            // The mint/secret/revoke dialogs emit the pack's dialog /
            // choice-card / form-row recipes — agent-access.css no longer
            // carries its own mirrors, so the synced pack must co-load
            // (FM-29 review fix: this surface was missed; its dialogs
            // rendered unstyled).
            Util::addStyle('ticketcheck', 'common/transfer');
            Util::addStyle('ticketcheck', 'agent-access');
        }

        $parameters = [
            'preferences' => $prefs,
            'isGuest' => $isGuest,
            // #25: admin-disabled mail types render disabled + hinted — the UI
            // must tell the same truth the send layer enforces.
            'prefGlobalEnabled' => $this->emailPreferences->globalEnabledMap(
                EmailPreferencesService::getValidKeys($isGuest)
            ),
            'l' => $this->l10nFactory->get('ticketcheck'),
            'urlGenerator' => $this->urlGenerator,
            'saveUrl' => $this->urlGenerator->linkToRoute('ticketcheck.userPreferences.saveEmailPreferences'),
            'agentAccess' => $agentAccess,
        ];

        return new TemplateResponse('ticketcheck', 'settings/personal', $parameters);
    }

    public function getSection(): string
    {
        return 'additional';
    }

    public function getPriority(): int
    {
        return 50;
    }
}
