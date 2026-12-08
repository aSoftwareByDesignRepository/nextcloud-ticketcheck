<?php

declare(strict_types=1);

/**
 * GuestVisibilityDiagnosticService — FM-02 red/yellow/green matrices (AC-06/07),
 * FM-03 Option-A defaulting (AC-10/11), and AC-08 read-only guarantee.
 */

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Service\GuestAuthConfig;
use OCA\Ticketcheck\Service\GuestVisibilityDiagnosticService;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\TestCase;

final class GuestVisibilityDiagnosticServiceTest extends TestCase
{
    /** @var array<string,string> app → key → value (core keys live under 'core') */
    private array $coreStore = [];
    private bool $ncGuestsExist = false;
    private bool $ncGuestsEnabled = true;
    private ?GuestAuthConfig $authConfig;

    private function service(): GuestVisibilityDiagnosticService
    {
        $ic = $this->createMock(IConfig::class);
        $ic->expects($this->never())->method('setAppValue'); // AC-08: read-only
        $ic->expects($this->never())->method('setUserValue'); // AC-08: read-only
        $ic->method('getAppValue')->willReturnCallback(
            fn (string $app, string $key, string $default) => $this->coreStore[$key] ?? $default);

        $gm = $this->createMock(IGroupManager::class);
        $group = $this->createMock(IGroup::class);
        $user = $this->createMock(IUser::class);
        $user->method('isEnabled')->willReturn($this->ncGuestsEnabled);
        $group->method('getUsers')->willReturn($this->ncGuestsExist ? [$user] : []);
        $gm->method('get')->willReturnCallback(
            fn (string $gid) => $gid === GuestVisibilityDiagnosticService::GUEST_GROUP ? $group : null);

        $authStore = $this->authStore ?? [];
        $authIc = $this->createMock(IConfig::class);
        $authIc->method('getAppValue')->willReturnCallback(
            fn (string $app, string $key, string $default) => $authStore[$key] ?? $default);
        $this->authConfig = new GuestAuthConfig($authIc);

        return new GuestVisibilityDiagnosticService($ic, $gm, $this->authConfig, null);
    }

    private array $authStore = [];

    public function testFreshSetupDefaultsToIdentity(): void
    {
        // AC-11: no explicit setting + no NC guests → identity.
        $this->ncGuestsExist = false;
        self::assertSame(GuestAuthConfig::PROVISIONING_IDENTITY, $this->service()->resolveEffectiveProvisioning());
    }

    public function testExistingNcGuestsKeepNcMode(): void
    {
        // AC-10: unset config + existing enabled NC guests → stays nc_account.
        $this->ncGuestsExist = true;
        self::assertSame(GuestAuthConfig::PROVISIONING_NC_ACCOUNT, $this->service()->resolveEffectiveProvisioning());
    }

    public function testExplicitIdentitySettingWins(): void
    {
        $this->authStore = ['guest_provisioning' => 'identity'];
        $this->ncGuestsExist = true; // even with existing NC guests, explicit setting wins
        self::assertSame(GuestAuthConfig::PROVISIONING_IDENTITY, $this->service()->resolveEffectiveProvisioning());
    }

    public function testExplicitNcSettingWinsOnFreshSetup(): void
    {
        $this->authStore = ['guest_provisioning' => 'nc_account'];
        $this->ncGuestsExist = false;
        self::assertSame(GuestAuthConfig::PROVISIONING_NC_ACCOUNT, $this->service()->resolveEffectiveProvisioning());
    }

    public function testDiagnosticGreenOnIdentityNoNcGuests(): void
    {
        // AC-07: identity + zero enabled NC guests → green.
        $d = $this->service()->buildDiagnostic();
        self::assertSame('green', $d['status']);
        self::assertSame(0, $d['ncGuests']);
        self::assertSame('identity', $d['effectiveProvisioning']);
    }

    public function testDiagnosticYellowOnIdentityWithResidualNcGuests(): void
    {
        // identity for new guests but legacy NC guests remain → yellow.
        $this->authStore = ['guest_provisioning' => 'identity'];
        $this->ncGuestsExist = true;
        $d = $this->service()->buildDiagnostic();
        self::assertSame('yellow', $d['status']);
        self::assertSame(1, $d['ncGuests']);
    }

    public function testDiagnosticRedOnNcModeWithoutGuards(): void
    {
        // AC-06: nc provisioning + no share-enumeration guards → red.
        $this->authStore = ['guest_provisioning' => 'nc_account'];
        $this->ncGuestsExist = true;
        $d = $this->service()->buildDiagnostic();
        self::assertSame('red', $d['status']);
        self::assertFalse($d['shareWithGroupOnly']);
        self::assertFalse($d['restrictEnumToGroup']);
    }

    public function testDiagnosticYellowOnNcModeWithGuard(): void
    {
        // nc mode + a share-restriction guard → yellow, not red.
        $this->authStore = ['guest_provisioning' => 'nc_account'];
        $this->ncGuestsExist = true;
        $this->coreStore['shareapi_restrict_user_enumeration_to_group'] = 'yes';
        $d = $this->service()->buildDiagnostic();
        self::assertSame('yellow', $d['status']);
        self::assertTrue($d['restrictEnumToGroup']);
    }

    public function testDisabledNcGuestsDoNotCount(): void
    {
        // Detection counts enabled users only — disabled migrated guests must not flip status.
        $this->ncGuestsExist = true;
        $this->ncGuestsEnabled = false;
        $d = $this->service()->buildDiagnostic();
        self::assertSame(0, $d['ncGuests']);
        self::assertSame('green', $d['status']);
    }
}
