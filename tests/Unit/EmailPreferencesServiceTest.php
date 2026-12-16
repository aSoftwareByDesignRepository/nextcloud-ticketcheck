<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Service\EmailPreferencesService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FM-19 (#19): per-type global email switches.
 * - AC-19.1: a global-off suppression logs exactly one layer line with
 *   preference/global keys only (no uid, no address).
 * - AC-19.2: global back on + user pref yes sends.
 * - AC-19.3: the legacy receive_digest path does not bypass the daily
 *   global (map check first).
 * - NN-03: the PREF->global roster is exactly the 10 canonical entries
 *   (8 new keys + the 2 pre-existing digest keys); auth/test/SLA mail is
 *   never in the map.
 */
class EmailPreferencesServiceTest extends TestCase
{
	/**
	 * @param array<string,string> $appValues
	 * @param array<string,string> $userValues
	 */
	private function makeService(array $appValues, array $userValues = [], ?LoggerInterface $logger = null): EmailPreferencesService
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use ($appValues): string {
				return $appValues[$key] ?? $default;
			}
		);
		$config->method('getUserValue')->willReturnCallback(
			static function (string $userId, string $app, string $key, string $default = '') use ($userValues): string {
				return $userValues[$key] ?? $default;
			}
		);
		return new EmailPreferencesService($config, null, $logger);
	}

	public function testGlobalTypeOffLogsLayerLine(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		// Exact message + exact context: no uid / address keys can sneak in.
		$logger->expects(self::once())->method('info')
			->with('ticketcheck.email_global_type_off', [
				'preference_key' => EmailPreferencesService::PREF_CUSTOMER_REPLY,
				'global_key' => 'customer_reply_email_enabled',
			]);

		$service = $this->makeService(
			[
				'email_notifications_enabled' => 'yes',
				'customer_reply_email_enabled' => 'no',
			],
			['receive_customer_reply' => 'yes'],
			$logger,
		);

		self::assertFalse($service->userWantsEmail('alice', EmailPreferencesService::PREF_CUSTOMER_REPLY));
	}

	public function testPrefToGlobalKeyRosterHasTenEntries(): void
	{
		self::assertSame([
			EmailPreferencesService::PREF_DAILY_DIGEST => 'daily_digest_enabled',
			EmailPreferencesService::PREF_WEEKLY_DIGEST => 'weekly_digest_enabled',
			EmailPreferencesService::PREF_TICKET_ASSIGNMENT => 'ticket_assignment_email_enabled',
			EmailPreferencesService::PREF_NEW_TICKET_IN_PROJECT => 'new_ticket_in_project_email_enabled',
			EmailPreferencesService::PREF_CUSTOMER_REPLY => 'customer_reply_email_enabled',
			EmailPreferencesService::PREF_PROJECT_MEMBER_ADDED => 'project_member_added_email_enabled',
			EmailPreferencesService::PREF_GUEST_TICKET_CREATED => 'guest_ticket_created_email_enabled',
			EmailPreferencesService::PREF_GUEST_TICKET_UPDATED => 'guest_ticket_updated_email_enabled',
			EmailPreferencesService::PREF_GUEST_TICKET_STATUS_CHANGED => 'guest_ticket_status_changed_email_enabled',
			EmailPreferencesService::PREF_GUEST_TICKET_COMMENT => 'guest_ticket_comment_email_enabled',
		], EmailPreferencesService::PREF_TO_GLOBAL_KEY);
		self::assertCount(10, EmailPreferencesService::PREF_TO_GLOBAL_KEY);

		self::assertSame([
			'ticket_assignment_email_enabled',
			'new_ticket_in_project_email_enabled',
			'customer_reply_email_enabled',
			'project_member_added_email_enabled',
			'guest_ticket_created_email_enabled',
			'guest_ticket_updated_email_enabled',
			'guest_ticket_status_changed_email_enabled',
			'guest_ticket_comment_email_enabled',
		], EmailPreferencesService::NEW_GLOBAL_KEYS);
		self::assertCount(8, EmailPreferencesService::NEW_GLOBAL_KEYS);

		// Every new global is a value of the roster; digests pre-existed.
		foreach (EmailPreferencesService::NEW_GLOBAL_KEYS as $globalKey) {
			self::assertContains($globalKey, EmailPreferencesService::PREF_TO_GLOBAL_KEY);
		}
		self::assertNotContains('daily_digest_enabled', EmailPreferencesService::NEW_GLOBAL_KEYS);
		self::assertNotContains('weekly_digest_enabled', EmailPreferencesService::NEW_GLOBAL_KEYS);

		// Roster keys are exactly the valid preference keys (incl. guest).
		self::assertEqualsCanonicalizing(
			array_keys(EmailPreferencesService::PREF_TO_GLOBAL_KEY),
			EmailPreferencesService::getValidKeys(true)
		);
	}

	public function testGlobalTypeEnabledUnknownKeyFailsClosed(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		// globalTypeEnabled is a pure read: suppression logging lives in
		// userWantsEmail()/userWantsDailyDigest(), never here.
		$logger->expects(self::never())->method('info');

		$service = $this->makeService([], [], $logger);

		self::assertFalse($service->globalTypeEnabled('receive_not_a_real_pref'));
		self::assertNull(EmailPreferencesService::globalKeyFor('receive_not_a_real_pref'));

		// Missing global key for a known pref defaults to enabled (yes).
		self::assertTrue($service->globalTypeEnabled(EmailPreferencesService::PREF_CUSTOMER_REPLY));

		self::assertFalse($service->userWantsEmail('alice', 'receive_not_a_real_pref'));
	}

	public function testLegacyDailyDigestRespectsGlobalOff(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')
			->with('ticketcheck.email_global_type_off', [
				'preference_key' => EmailPreferencesService::PREF_DAILY_DIGEST,
				'global_key' => 'daily_digest_enabled',
			]);

		$service = $this->makeService(
			[
				'email_notifications_enabled' => 'yes',
				'daily_digest_enabled' => 'no',
			],
			[
				'receive_digest' => 'yes',
				'receive_daily_digest' => 'yes',
			],
			$logger,
		);

		// AC-19.3: legacy receive_digest=yes cannot bypass the daily global.
		self::assertFalse($service->userWantsDailyDigest('alice'));
	}

	public function testLegacyDailyDigestAllowedWhenGlobalOn(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('info');

		$service = $this->makeService(
			[
				'email_notifications_enabled' => 'yes',
				'daily_digest_enabled' => 'yes',
			],
			['receive_digest' => 'yes'],
			$logger,
		);

		self::assertTrue($service->userWantsDailyDigest('alice'));
	}

	public function testGlobalBackOnSendsWhenUserPrefYes(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('info');

		$service = $this->makeService(
			[
				'email_notifications_enabled' => 'yes',
				'customer_reply_email_enabled' => 'yes',
			],
			['receive_customer_reply' => 'yes'],
			$logger,
		);

		self::assertTrue($service->globalTypeEnabled(EmailPreferencesService::PREF_CUSTOMER_REPLY));
		// AC-19.2: global back on + user pref yes sends.
		self::assertTrue($service->userWantsEmail('alice', EmailPreferencesService::PREF_CUSTOMER_REPLY));
	}

	public function testUserPrefNoBlocksWhenGlobalOn(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('info');

		$service = $this->makeService(
			[
				'email_notifications_enabled' => 'yes',
				'customer_reply_email_enabled' => 'yes',
			],
			['receive_customer_reply' => 'no'],
			$logger,
		);

		self::assertFalse($service->userWantsEmail('alice', EmailPreferencesService::PREF_CUSTOMER_REPLY));
	}

	/**
	 * #25 (AC-25.5): the render/GET payload must mirror the same per-key
	 * truth the send layer enforces — globalEnabledMap is globalTypeEnabled
	 * applied key-by-key, so an admin-off type surfaces as false while
	 * untouched keys default to enabled. Pure read: no suppression logging.
	 */
	public function testGlobalEnabledMapMirrorsAdminSwitchesPerKey(): void
	{
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('info');

		$service = $this->makeService(
			[
				'guest_ticket_updated_email_enabled' => 'no',
				'customer_reply_email_enabled' => 'no',
			],
			[],
			$logger,
		);

		$map = $service->globalEnabledMap(EmailPreferencesService::getValidKeys(true));

		self::assertEqualsCanonicalizing(
			EmailPreferencesService::getValidKeys(true),
			array_keys($map),
		);
		self::assertFalse($map[EmailPreferencesService::PREF_GUEST_TICKET_UPDATED]);
		self::assertFalse($map[EmailPreferencesService::PREF_CUSTOMER_REPLY]);
		self::assertTrue($map[EmailPreferencesService::PREF_GUEST_TICKET_CREATED]);
		self::assertTrue($map[EmailPreferencesService::PREF_DAILY_DIGEST]);
	}
}
