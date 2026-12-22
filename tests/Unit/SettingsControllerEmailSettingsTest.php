<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Controller\SettingsController;
use OCA\Ticketcheck\Db\EscalationRuleMapper;
use OCA\Ticketcheck\Service\CategoryService;
use OCA\Ticketcheck\Service\FrontEndAssetService;
use OCA\Ticketcheck\Service\SettingsSectionCatalog;
use OCA\Ticketcheck\Service\NavigationContextService;
use OCA\Ticketcheck\Service\LocaleFormatService;
use OCA\Ticketcheck\Service\EmailHeaderSanitizer;
use OCA\Ticketcheck\Service\ExternalMailOptoutService;
use OCA\Ticketcheck\Service\EmailService;
use OCA\Ticketcheck\Service\PermissionService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SettingsControllerEmailSettingsTest extends TestCase
{
    private IRequest $request;
    private PermissionService $permissionService;
    private EmailService $emailService;
    private IConfig $config;
    private IURLGenerator $urlGenerator;
    private CategoryService $categoryService;
    private EmailHeaderSanitizer $emailHeaderSanitizer;
    private IFactory $l10nFactory;
    private LoggerInterface $logger;
    private EscalationRuleMapper $escalationRuleMapper;
    private IUserManager $userManager;
    private IGroupManager $groupManager;

    private SettingsController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->request = $this->createMock(IRequest::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->emailService = $this->createMock(EmailService::class);
        $this->config = $this->createMock(IConfig::class);
        $this->urlGenerator = $this->createMock(IURLGenerator::class);
        $this->categoryService = $this->createMock(CategoryService::class);
        $this->emailHeaderSanitizer = $this->createMock(EmailHeaderSanitizer::class);
        $this->l10nFactory = $this->createMock(IFactory::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->escalationRuleMapper = $this->createMock(EscalationRuleMapper::class);
        $this->userManager = $this->createMock(IUserManager::class);
        $this->groupManager = $this->createMock(IGroupManager::class);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $key): string => $key);
        $this->l10nFactory->method('get')->with('ticketcheck')->willReturn($l10n);

        $this->permissionService->method('canManageSettings')->willReturn(true);
        $this->emailHeaderSanitizer->method('sanitizeWithDefault')->willReturn('Helpdesk');
        $this->config->method('getAppValue')->willReturn('yes');

        $this->controller = new SettingsController(
            'ticketcheck',
            $this->request,
            $this->permissionService,
            $this->emailService,
            $this->config,
            $this->urlGenerator,
            $this->categoryService,
            $this->emailHeaderSanitizer,
            $this->l10nFactory,
            $this->logger,
            $this->escalationRuleMapper,
            $this->userManager,
            $this->groupManager,
            $this->createMock(LocaleFormatService::class),
            $this->createMock(NavigationContextService::class),
            $this->createMock(FrontEndAssetService::class),
            $this->createMock(\OCA\Ticketcheck\Service\LicenseService::class),
			new SettingsSectionCatalog(),
			$this->createMock(IUserSession::class),
		);
    }

    public function testUpdateEmailRejectsInvalidInboundAddress(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['from_name', null, 'Helpdesk'],
            ['enabled', 'yes', 'yes'],
            ['daily_digest_enabled', 'yes', 'yes'],
            ['weekly_digest_enabled', 'yes', 'yes'],
            ['inbound_email_enabled', 'no', 'yes'],
            ['inbound_email_address', null, 'not-an-email'],
        ]);
        $this->config->expects(self::never())->method('setAppValue');

        $response = $this->controller->updateEmail();

        self::assertInstanceOf(JSONResponse::class, $response);
        self::assertSame(422, $response->getStatus());
        self::assertSame(['error' => 'invalid_email_address'], $response->getData());
    }

    public function testUpdateEmailRequiresInboundAddressWhenInboundEnabled(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['from_name', null, 'Helpdesk'],
            ['enabled', 'yes', 'yes'],
            ['daily_digest_enabled', 'yes', 'yes'],
            ['weekly_digest_enabled', 'yes', 'yes'],
            ['inbound_email_enabled', 'no', 'yes'],
            ['inbound_email_address', null, ''],
        ]);
        $this->config->expects(self::never())->method('setAppValue');

        $response = $this->controller->updateEmail();

        self::assertInstanceOf(JSONResponse::class, $response);
        self::assertSame(422, $response->getStatus());
        self::assertSame(['error' => 'inbound_email_address_required_when_enabled'], $response->getData());
    }

    public function testUpdateEmailForcesDependentFlagsOffWhenGlobalDisabled(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['from_name', null, 'Helpdesk'],
            ['enabled', 'yes', 'no'],
            ['daily_digest_enabled', 'yes', 'yes'],
            ['weekly_digest_enabled', 'yes', 'yes'],
            ['inbound_email_enabled', 'no', 'yes'],
            ['inbound_email_address', null, 'support@example.com'],
        ]);

        $captured = [];
        $this->config->method('setAppValue')->willReturnCallback(
            static function (string $app, string $key, string $value) use (&$captured): void {
                $captured[$key] = $value;
            }
        );
        $this->config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = '') use (&$captured): string {
                return $captured[$key] ?? $default;
            }
        );

        $response = $this->controller->updateEmail();

        self::assertInstanceOf(JSONResponse::class, $response);
        self::assertSame(200, $response->getStatus());
        self::assertSame('no', $captured['email_notifications_enabled'] ?? null);
        self::assertSame('no', $captured['daily_digest_enabled'] ?? null);
        self::assertSame('no', $captured['weekly_digest_enabled'] ?? null);
        self::assertSame('no', $captured['inbound_email_enabled'] ?? null);
        self::assertSame('support@example.com', $captured['inbound_email_address'] ?? null);
    }

    public function testMailStatusSectionRendersEmptyStateWithoutService(): void
    {
        $response = $this->controller->section('mail-status');
        self::assertSame(200, $response->getStatus());
        $params = $response->getParams();
        self::assertSame([], $params['mailStatus']['events']);
        self::assertSame([], $params['mailStatusBundle']);
        self::assertSame(0, $params['mailStatus']['review_count']);
        self::assertSame(0, $params['mailStatus']['outbox_pending']);
    }

    public function testUpdateAppAccessRejectsUnknownGroups(): void
    {
        $this->userManager->method('search')->willReturn([]);
        $this->request->method('getParam')->willReturnMap([
            ['allow_helpdesk_admins', 'yes', 'yes'],
            ['allow_helpdesk_agents', 'yes', 'yes'],
            ['allow_helpdesk_customers', 'yes', 'yes'],
            ['extra_groups', '', 'missing_group'],
        ]);
        $this->groupManager->method('get')->with('missing_group')->willReturn(null);
        $this->config->expects(self::never())->method('setAppValue');

        $response = $this->controller->updateAppAccess();
        self::assertSame(422, $response->getStatus());
        self::assertSame(['error' => 'app_access_unknown_groups'], $response->getData());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('requesterDoorPolicies')]
    public function testRestrictedDoorAcceptsEnabledRequesterScope(string $allUsers): void
    {
        $params = [
            'allow_helpdesk_admins' => 'yes',
            'allow_helpdesk_agents' => 'yes',
            'allow_helpdesk_customers' => 'no',
            'allow_helpdesk_requesters' => 'yes',
            'access_restriction_enabled' => 'yes',
            'requester_all_users' => $allUsers,
        ];
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default
        );
        $this->userManager->method('search')->willReturn([]);
        $saved = [];
        $this->config->method('setAppValue')->willReturnCallback(
            static function (string $app, string $key, string $value) use (&$saved): void {
                $saved[$key] = $value;
            }
        );

        $response = $this->controller->updateAppAccess();

        self::assertSame(200, $response->getStatus());
        self::assertSame('1', $saved['access_restriction_enabled'] ?? null);
        self::assertSame('yes', $saved['app_access_helpdesk_requesters'] ?? null);
        self::assertSame($allUsers, $saved['app_access_requester_all_users'] ?? null);
    }

    public static function requesterDoorPolicies(): array
    {
        return [['no'], ['yes']];
    }

    public function testRestrictedDoorRejectsDisabledRequesterScopeWithoutAllowlist(): void
    {
        $params = [
            'allow_helpdesk_customers' => 'no',
            'allow_helpdesk_requesters' => 'no',
            'access_restriction_enabled' => 'yes',
            'requester_all_users' => 'yes',
        ];
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default
        );
        $this->config->expects(self::never())->method('setAppValue');

        $response = $this->controller->updateAppAccess();

        self::assertSame(422, $response->getStatus());
        self::assertSame(['error' => 'app_access_restricted_needs_allowlist'], $response->getData());
    }

    public function testUpdateAppAccessPersistsValues(): void
    {
        $this->userManager->method('search')->willReturn([]);
        $this->request->method('getParam')->willReturnMap([
            ['allow_helpdesk_admins', 'yes', 'no'],
            ['allow_helpdesk_agents', 'yes', 'yes'],
            ['allow_helpdesk_customers', 'yes', 'no'],
            ['extra_groups', '', 'qa_team, qa_team,ops'],
        ]);
        $group = $this->createMock(IGroup::class);
        $this->groupManager->method('get')->willReturnMap([
            ['qa_team', $group],
            ['ops', $group],
        ]);

        $saved = [];
        $this->config->method('setAppValue')->willReturnCallback(static function (string $app, string $key, string $value) use (&$saved): void {
            $saved[$key] = $value;
        });

        $response = $this->controller->updateAppAccess();
        self::assertSame(200, $response->getStatus());
        self::assertSame('no', $saved['app_access_helpdesk_admins'] ?? null);
        self::assertSame('yes', $saved['app_access_helpdesk_agents'] ?? null);
        self::assertSame('no', $saved['app_access_helpdesk_customers'] ?? null);
        self::assertSame('qa_team,ops', $saved['app_access_extra_groups'] ?? null);
    }

    public function testUpdateAppAccessRequiresAcknowledgementWhenItWouldBlockCurrentNonAdmins(): void
    {
        $user = $this->createMock(\OCP\IUser::class);
        $user->method('getUID')->willReturn('agent1');
        $user->method('getDisplayName')->willReturn('Agent One');
        $user->method('isEnabled')->willReturn(true);

        $this->userManager->method('search')->willReturn([$user]);
        $this->permissionService->method('getCurrentUserId')->willReturn('admin1');
        $this->permissionService->method('getAppAccessSettings')->willReturn([
            'allow_helpdesk_admins' => true,
            'allow_helpdesk_agents' => true,
            'allow_helpdesk_customers' => true,
            'extra_groups' => [],
        ]);
        $callIndex = 0;
        $this->permissionService->method('canUserAccessAppWithSettings')->willReturnCallback(
            static function (string $uid, array $settings) use (&$callIndex): bool {
                if ($uid !== 'agent1') {
                    return false;
                }
                $callIndex++;
                // calculatePolicyImpact checks current first, then proposed.
                return $callIndex % 2 === 1;
            }
        );
        $this->groupManager->method('isAdmin')->with('agent1')->willReturn(false);

        $this->request->method('getParam')->willReturnMap([
            ['allow_helpdesk_admins', 'yes', 'yes'],
            ['allow_helpdesk_agents', 'yes', 'no'],
            ['allow_helpdesk_customers', 'yes', 'yes'],
            ['extra_groups', '', ''],
            ['acknowledge_non_admin_lockout_risk', 'no', 'no'],
        ]);

        $response = $this->controller->updateAppAccess();
        self::assertSame(409, $response->getStatus());
    }

    public function testUpdateAppAccessPersistsAfterAcknowledgement(): void
    {
        $user = $this->createMock(\OCP\IUser::class);
        $user->method('getUID')->willReturn('agent1');
        $user->method('getDisplayName')->willReturn('Agent One');
        $user->method('isEnabled')->willReturn(true);

        $this->userManager->method('search')->willReturn([$user]);
        $this->permissionService->method('getCurrentUserId')->willReturn('admin1');
        $this->permissionService->method('getAppAccessSettings')->willReturn([
            'allow_helpdesk_admins' => true,
            'allow_helpdesk_agents' => true,
            'allow_helpdesk_customers' => true,
            'extra_groups' => [],
        ]);
        $callIndex = 0;
        $this->permissionService->method('canUserAccessAppWithSettings')->willReturnCallback(
            static function (string $uid, array $settings) use (&$callIndex): bool {
                if ($uid !== 'agent1') {
                    return false;
                }
                $callIndex++;
                // calculatePolicyImpact checks current first, then proposed.
                return $callIndex % 2 === 1;
            }
        );
        $this->groupManager->method('isAdmin')->with('agent1')->willReturn(false);

        $this->request->method('getParam')->willReturnMap([
            ['allow_helpdesk_admins', 'yes', 'yes'],
            ['allow_helpdesk_agents', 'yes', 'no'],
            ['allow_helpdesk_customers', 'yes', 'yes'],
            ['extra_groups', '', ''],
            ['acknowledge_non_admin_lockout_risk', 'no', 'yes'],
        ]);

        $saved = [];
        $this->config->method('setAppValue')->willReturnCallback(static function (string $app, string $key, string $value) use (&$saved): void {
            $saved[$key] = $value;
        });

        $response = $this->controller->updateAppAccess();
        self::assertSame(200, $response->getStatus());
        self::assertSame('no', $saved['app_access_helpdesk_agents'] ?? null);
    }

    // --- FM-19 (#19) per-type persist rule (AC-19.4/19.5) -------------------
    // Persist a per-type global only when present in the payload AND the
    // master is on; otherwise preserve the saved value (read-before-write).

    /** Request stub reading $params by reference, so a test can mutate the payload between sequential saves. */
    private function stubEmailRequestParams(array &$params): void
    {
        $this->request->method('getParam')->willReturnCallback(
            static function (string $key, mixed $default = null) use (&$params): mixed {
                return $params[$key] ?? $default;
            }
        );
    }

    /**
     * Controller on a fresh config mock backed by $store (get reads, set writes).
     * Deviation from naively re-stubbing $this->config: PHPUnit's
     * InvocationHandler returns the FIRST matching stub's value, so the
     * setUp stub `getAppValue -> 'yes'` permanently shadows any later
     * callback on the same mock — a saved 'no' can never be read back.
     * All other dependencies still come from setUp.
     */
    private function makeEmailControllerWithConfigStore(array &$store, ?ExternalMailOptoutService $optout = null): SettingsController
    {
        $config = $this->createMock(IConfig::class);
        $config->method('setAppValue')->willReturnCallback(
            static function (string $app, string $key, string $value) use (&$store): void {
                $store[$key] = $value;
            }
        );
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, string $default = '') use (&$store): string {
                return $store[$key] ?? $default;
            }
        );

        return new SettingsController(
            'ticketcheck',
            $this->request,
            $this->permissionService,
            $this->emailService,
            $config,
            $this->urlGenerator,
            $this->categoryService,
            $this->emailHeaderSanitizer,
            $this->l10nFactory,
            $this->logger,
            $this->escalationRuleMapper,
            $this->userManager,
            $this->groupManager,
            $this->createMock(LocaleFormatService::class),
            $this->createMock(NavigationContextService::class),
            $this->createMock(FrontEndAssetService::class),
            $this->createMock(\OCA\Ticketcheck\Service\LicenseService::class),
            new SettingsSectionCatalog(),
            $this->createMock(IUserSession::class),
            null, null, null, null, null, null, null, null, null, null, null, null,
            $optout,
        );
    }

    public function testAbsentPerTypeKeysPreserveSavedValues(): void
    {
        $store = ['customer_reply_email_enabled' => 'no'];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        // Master on, but the payload omits all 8 FM-19 per-type globals.
        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'yes',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
        ];
        $this->stubEmailRequestParams($params);

        $response = $controller->updateEmail();

        self::assertSame(200, $response->getStatus());
        self::assertSame('no', $store['customer_reply_email_enabled'] ?? null);
        $data = $response->getData();
        self::assertSame('no', $data['saved_values']['customer_reply_email_enabled'] ?? null);
        // Absent from both payload and store => preserved default 'yes'.
        self::assertSame('yes', $store['ticket_assignment_email_enabled'] ?? null);
    }

    public function testMasterOffDoesNotForcePerTypeValues(): void
    {
        $store = [
            'customer_reply_email_enabled' => 'yes',
            'ticket_assignment_email_enabled' => 'yes',
        ];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        // Master off with per-type values present ('yes'): they must not be
        // force-'no' — the master silences everything anyway.
        $params = array_merge([
            'from_name' => 'Helpdesk',
            'enabled' => 'no',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
        ], array_fill_keys(\OCA\Ticketcheck\Service\EmailPreferencesService::NEW_GLOBAL_KEYS, 'yes'));
        $this->stubEmailRequestParams($params);

        $response = $controller->updateEmail();

        self::assertSame(200, $response->getStatus());
        self::assertSame('yes', $store['customer_reply_email_enabled'] ?? null);
        self::assertSame('yes', $store['ticket_assignment_email_enabled'] ?? null);
        $data = $response->getData();
        self::assertSame('yes', $data['saved_values']['customer_reply_email_enabled'] ?? null);
    }

    public function testMasterOffSavePreservesPerTypeValues(): void
    {
        $store = [
            'customer_reply_email_enabled' => 'no',
            'ticket_assignment_email_enabled' => 'yes',
            'guest_ticket_comment_email_enabled' => 'no',
        ];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        // Shipped-JS-like payload while master is off: per-type keys absent.
        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'no',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
        ];
        $this->stubEmailRequestParams($params);

        $response = $controller->updateEmail();

        self::assertSame(200, $response->getStatus());
        self::assertSame('no', $store['customer_reply_email_enabled'] ?? null);
        self::assertSame('yes', $store['ticket_assignment_email_enabled'] ?? null);
        self::assertSame('no', $store['guest_ticket_comment_email_enabled'] ?? null);
        $data = $response->getData();
        self::assertSame('no', $data['saved_values']['customer_reply_email_enabled'] ?? null);
        self::assertSame('yes', $data['saved_values']['ticket_assignment_email_enabled'] ?? null);
    }

    public function testMasterOffDirectPayloadCannotResetPerTypeValues(): void
    {
        $store = [
            'customer_reply_email_enabled' => 'yes',
            'ticket_assignment_email_enabled' => 'yes',
        ];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        // Master off + a direct per-type payload trying to set 'no':
        // the saved 'yes' must be preserved, not reset.
        $params = array_merge([
            'from_name' => 'Helpdesk',
            'enabled' => 'no',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
        ], array_fill_keys(\OCA\Ticketcheck\Service\EmailPreferencesService::NEW_GLOBAL_KEYS, 'no'));
        $this->stubEmailRequestParams($params);

        $response = $controller->updateEmail();

        self::assertSame(200, $response->getStatus());
        self::assertSame('yes', $store['customer_reply_email_enabled'] ?? null);
        self::assertSame('yes', $store['ticket_assignment_email_enabled'] ?? null);
        $data = $response->getData();
        self::assertSame('yes', $data['saved_values']['customer_reply_email_enabled'] ?? null);
    }

    public function testConcurrentPartialSavesDoNotClobberUntouchedKeys(): void
    {
        $store = [];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'yes',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
            'customer_reply_email_enabled' => 'no',
        ];
        $this->stubEmailRequestParams($params);

        // Save 1: sets customer_reply_email_enabled='no'.
        $first = $controller->updateEmail();
        self::assertSame(200, $first->getStatus());
        self::assertSame('no', $store['customer_reply_email_enabled'] ?? null);

        // Save 2 (partial): omits customer_reply, sets ticket_assignment='no'.
        unset($params['customer_reply_email_enabled']);
        $params['ticket_assignment_email_enabled'] = 'no';
        $second = $controller->updateEmail();

        self::assertSame(200, $second->getStatus());
        self::assertSame('no', $store['customer_reply_email_enabled'] ?? null);
        self::assertSame('no', $store['ticket_assignment_email_enabled'] ?? null);
        $data = $second->getData();
        self::assertSame('no', $data['saved_values']['customer_reply_email_enabled'] ?? null);
        self::assertSame('no', $data['saved_values']['ticket_assignment_email_enabled'] ?? null);
    }

    // --- PM-06 (W4): global address cap + suppression admin list ---------

    public function testUpdateEmailPersistsAddressCapAndClearsSelectedSuppression(): void
    {
        $store = [];
        $hash = str_repeat('a', 32);
        // Real service over an in-memory appconfig store: it is final, and the
        // clear must be proven on real state, not a doubled class.
        $appStore = ['extmail_optout_global:' . $hash => '1700000000'];
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('searchKeys')->willReturnCallback(
            static function (string $app, string $prefix = '', bool $lazy = false) use (&$appStore): array {
                return array_values(array_filter(
                    array_keys($appStore),
                    static fn (string $key): bool => str_starts_with($key, $prefix)
                ));
            }
        );
        $appConfig->method('getValueString')->willReturnCallback(
            static function (string $app, string $key, string $default = '', bool $lazy = false) use (&$appStore): string {
                return $appStore[$key] ?? $default;
            }
        );
        $appConfig->method('deleteKey')->willReturnCallback(
            static function (string $app, string $key) use (&$appStore): void {
                unset($appStore[$key]);
            }
        );
        $optout = new ExternalMailOptoutService($this->createMock(IConfig::class), $appConfig, $this->createMock(IURLGenerator::class));
        $controller = $this->makeEmailControllerWithConfigStore($store, $optout);

        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'yes',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
            'external_leg_global_hourly_cap' => '5',
            'clear_suppressed' => [$hash],
        ];
        $this->stubEmailRequestParams($params);

        $response = $controller->updateEmail();

        self::assertSame(200, $response->getStatus());
        self::assertSame('5', $store['external_leg_global_hourly_cap'] ?? null);
        self::assertSame([], $optout->globalOptoutHashes(), 'selected suppression cleared');
        self::assertSame([], $response->getData()['saved_values']['suppressed_addresses'] ?? null);
    }

    public function testUpdateEmailRejectsInvalidAddressCapBeforeWrite(): void
    {
        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
            'external_leg_global_hourly_cap' => '1001',
        ];
        $this->stubEmailRequestParams($params);
        $this->config->expects(self::never())->method('setAppValue');

        $response = $this->controller->updateEmail();

        self::assertSame(422, $response->getStatus());
        self::assertSame('external_leg_global_hourly_cap_invalid', $response->getData()['error'] ?? null);
    }

    // --- FM-07 (email-attachment-fidelity): attachment egress controls ----

    /** Reject before ANY write — a bad cap must not half-persist. */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidAttachmentSizes')]
    public function testUpdateEmailRejectsInvalidAttachmentSize(string $badSize): void
    {
        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'yes',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
            'email_attachments_max_total_bytes' => $badSize,
        ];
        $this->request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default
        );
        $this->config->expects(self::never())->method('setAppValue');

        $response = $this->controller->updateEmail();

        self::assertSame(422, $response->getStatus());
        self::assertSame('email_attachments_invalid_size', $response->getData()['error_code'] ?? null);
    }

    public static function invalidAttachmentSizes(): array
    {
        return [['-1'], ['abc'], ['8.5'], ['26214401'], ['  99999999  ']];
    }

    public function testUpdateEmailPersistsAttachmentSettings(): void
    {
        $store = [];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'yes',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
            'email_attachments_enabled' => 'no',
            'email_attachments_max_total_bytes' => '1048576',
        ];
        $this->stubEmailRequestParams($params);

        $response = $controller->updateEmail();

        self::assertSame(200, $response->getStatus());
        self::assertSame('no', $store['email_attachments_enabled'] ?? null);
        self::assertSame('1048576', $store['email_attachments_max_total_bytes'] ?? null);
        $data = $response->getData();
        self::assertSame('no', $data['saved_values']['email_attachments_enabled'] ?? null);
        self::assertSame('1048576', $data['saved_values']['email_attachments_max_total_bytes'] ?? null);
    }

    public function testUpdateEmailAcceptsZeroAndCeilingAttachmentBudget(): void
    {
        $store = [];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'yes',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
            'email_attachments_max_total_bytes' => '0',
        ];
        $this->stubEmailRequestParams($params);

        self::assertSame(200, $controller->updateEmail()->getStatus());
        self::assertSame('0', $store['email_attachments_max_total_bytes'] ?? null);

        $params['email_attachments_max_total_bytes'] = '26214400';
        self::assertSame(200, $controller->updateEmail()->getStatus());
        self::assertSame('26214400', $store['email_attachments_max_total_bytes'] ?? null);
    }

    public function testMasterOffPreservesAttachmentSettings(): void
    {
        // The shipped UI disables + omits both controls while the master is
        // off — and a direct payload must not reset the saved values either.
        $store = [
            'email_attachments_enabled' => 'no',
            'email_attachments_max_total_bytes' => '4194304',
        ];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        $params = [
            'from_name' => 'Helpdesk',
            'enabled' => 'no',
            'daily_digest_enabled' => 'yes',
            'weekly_digest_enabled' => 'yes',
            'external_customer_mail_enabled' => 'yes',
            'inbound_email_enabled' => 'no',
            'inbound_email_address' => 'support@example.com',
            'email_attachments_enabled' => 'yes',
            'email_attachments_max_total_bytes' => '8388608',
        ];
        $this->stubEmailRequestParams($params);

        $response = $controller->updateEmail();

        self::assertSame(200, $response->getStatus());
        self::assertSame('no', $store['email_attachments_enabled'] ?? null);
        self::assertSame('4194304', $store['email_attachments_max_total_bytes'] ?? null);
        $data = $response->getData();
        self::assertSame('no', $data['saved_values']['email_attachments_enabled'] ?? null);
        self::assertSame('4194304', $data['saved_values']['email_attachments_max_total_bytes'] ?? null);
    }

    public function testEmailSettingsPayloadExposesAttachmentSettings(): void
    {
        // UI ↔ API contract: the settings GET surface (the email section's
        // rendered params) must hand the controls the stored values —
        // POST-only persistence would strand the toggles empty on reload.
        $store = [
            'email_attachments_enabled' => 'no',
            'email_attachments_max_total_bytes' => '1048576',
        ];
        $controller = $this->makeEmailControllerWithConfigStore($store);

        $response = $controller->section('email');
        $params = method_exists($response, 'getParams') ? $response->getParams() : [];
        $settings = $params['emailSettings'] ?? [];
        self::assertSame('no', $settings['email_attachments_enabled'] ?? null);
        self::assertSame('1048576', $settings['email_attachments_max_total_bytes'] ?? null);
    }

    public function testEmailSettingsPayloadExposesAddressCapAndHashedSuppressions(): void
    {
        // PM-06: the GET surface must hand the cap field and the hashed list to
        // the template (POST-only would strand them after a reload).
        $store = ['external_leg_global_hourly_cap' => '7'];
        $hash = str_repeat('b', 32);
        $controller = $this->makeEmailControllerWithConfigStore($store, $this->realOptoutWithHash($hash));

        $response = $controller->section('email');
        $params = method_exists($response, 'getParams') ? $response->getParams() : [];
        $settings = $params['emailSettings'] ?? [];
        self::assertSame('7', $settings['external_leg_global_hourly_cap'] ?? null);
        self::assertSame([$hash], $settings['suppressed_addresses'] ?? null);
    }

    /** Real (final) opt-out service over an in-memory appconfig store holding one global hash. */
    private function realOptoutWithHash(string $hash): ExternalMailOptoutService
    {
        $appStore = ['extmail_optout_global:' . $hash => '1700000000'];
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('searchKeys')->willReturnCallback(
            static function (string $app, string $prefix = '', bool $lazy = false) use (&$appStore): array {
                return array_values(array_filter(
                    array_keys($appStore),
                    static fn (string $key): bool => str_starts_with($key, $prefix)
                ));
            }
        );
        $appConfig->method('getValueString')->willReturnCallback(
            static function (string $app, string $key, string $default = '', bool $lazy = false) use (&$appStore): string {
                return $appStore[$key] ?? $default;
            }
        );
        $appConfig->method('deleteKey')->willReturnCallback(
            static function (string $app, string $key) use (&$appStore): void {
                unset($appStore[$key]);
            }
        );

        return new ExternalMailOptoutService($this->createMock(IConfig::class), $appConfig, $this->createMock(IURLGenerator::class));
    }
}

