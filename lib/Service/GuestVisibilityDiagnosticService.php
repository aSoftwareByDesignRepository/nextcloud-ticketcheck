<?php

declare(strict_types=1);

/**
 * Guest-visibility diagnostic + effective-provisioning resolution.
 *
 * Spec: guest-visibility-sharing-scope-2026-12-07 (FM-02/FM-03).
 * Read-only: evaluates provisioning mode, counts NC guest accounts, and
 * reads core share-enumeration settings — it never mutates config or users.
 *
 * @copyright Copyright (c) 2026, Nextcloud GmbH
 * @license AGPL-3.0-or-later
 */

namespace OCA\Ticketcheck\Service;

use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;

class GuestVisibilityDiagnosticService
{
    public const GUEST_GROUP = 'helpdesk_customers';

    public function __construct(
        private readonly IConfig $config,
        private readonly IGroupManager $groupManager,
        private readonly ?GuestAuthConfig $guestAuthConfig = null,
        private readonly ?GuestIdentityService $guestIdentities = null,
    ) {
    }

    /**
     * Option A (#14): fresh setups (no explicit provisioning setting and no
     * existing enabled NC guest users) default to portal-identity provisioning
     * so new guests do not create NC accounts (no Contacts/share leakage).
     * Existing instances keep nc_account unless explicitly configured.
     */
    public function resolveEffectiveProvisioning(): string
    {
        if ($this->guestAuthConfig === null) {
            return GuestAuthConfig::PROVISIONING_NC_ACCOUNT;
        }
        if ($this->guestAuthConfig->isProvisioningExplicitlySet()) {
            return $this->guestAuthConfig->provisioning();
        }
        return $this->hasExistingNcGuestUsers()
            ? GuestAuthConfig::PROVISIONING_NC_ACCOUNT
            : GuestAuthConfig::PROVISIONING_IDENTITY;
    }

    public function hasExistingNcGuestUsers(): bool
    {
        return $this->countNcGuestUsers() > 0;
    }

    private function countNcGuestUsers(): int
    {
        $guestGroup = $this->groupManager->get(self::GUEST_GROUP);
        if ($guestGroup === null) {
            return 0;
        }
        $count = 0;
        foreach ($guestGroup->getUsers() as $user) {
            if ($user instanceof IUser && $user->isEnabled()) {
                $count++;
            }
        }
        return $count;
    }

    private function countIdentityGuests(): int
    {
        if ($this->guestIdentities === null) {
            return 0;
        }
        try {
            return count($this->guestIdentities->listAll());
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * FM-02 status: green (identity + no NC guests), yellow (mixed / guarded),
     * red (nc provisioning without share-enumeration guards).
     *
     * @return array{status: string, ncGuests: int, identityGuests: int, provisioning: string, effectiveProvisioning: string, provisioningExplicit: bool, shareWithGroupOnly: bool, restrictEnumToGroup: bool, enumEnabled: bool}
     */
    public function buildDiagnostic(): array
    {
        $ncGuests = $this->countNcGuestUsers();
        $identityGuests = $this->countIdentityGuests();

        $provisioning = $this->guestAuthConfig?->provisioning() ?? GuestAuthConfig::PROVISIONING_NC_ACCOUNT;
        $explicit = $this->guestAuthConfig?->isProvisioningExplicitlySet() ?? false;
        $shareWithGroupOnly = $this->config->getAppValue('core', 'shareapi_only_share_with_group_members', 'no') === 'yes';
        $restrictEnumToGroup = $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_to_group', 'no') === 'yes';
        $enumEnabled = $this->config->getAppValue('core', 'shareapi_allow_share_dialog_user_enumeration', 'yes') === 'yes';

        $effective = $this->resolveEffectiveProvisioning();
        $usesIdentity = $effective === GuestAuthConfig::PROVISIONING_IDENTITY;
        $hasSharingGuard = $shareWithGroupOnly || $restrictEnumToGroup || !$enumEnabled;

        if ($usesIdentity && $ncGuests === 0) {
            // No NC guest accounts exist and new guests will not create them.
            $status = 'green';
        } elseif ($usesIdentity && $ncGuests > 0) {
            // New guests are safe, but legacy NC guest accounts still exist.
            $status = 'yellow';
        } elseif (!$usesIdentity && $ncGuests === 0) {
            // No leak yet, but the next guest will create an NC account.
            $status = $hasSharingGuard ? 'yellow' : 'red';
        } elseif ($hasSharingGuard) {
            $status = 'yellow';
        } else {
            $status = 'red';
        }

        return [
            'status' => $status,
            'ncGuests' => $ncGuests,
            'identityGuests' => $identityGuests,
            'provisioning' => $provisioning,
            'effectiveProvisioning' => $effective,
            'provisioningExplicit' => $explicit,
            'shareWithGroupOnly' => $shareWithGroupOnly,
            'restrictEnumToGroup' => $restrictEnumToGroup,
            'enumEnabled' => $enumEnabled,
        ];
    }
}
