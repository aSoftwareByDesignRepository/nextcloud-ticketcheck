<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use OCA\Ticketcheck\Service\EmailPreferencesService;
use PHPUnit\Framework\TestCase;

/**
 * #25 render contract for the shared email-preference partials (AC-25.1,
 * AC-25.4): a key whose mail type the administrator switched off globally
 * renders as a disabled checkbox with the admin hint appended to the help
 * line — never as a silently unchecked, still-editable control. An absent
 * `prefGlobalEnabled` map is the legacy render (all enabled).
 */
final class EmailPreferencesRenderTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		require_once dirname(__DIR__) . '/Unit/Support/template_stubs.php';
	}

	public function testStaffFieldsRenderDisabledControlAndHintForGlobalOffKey(): void
	{
		$html = $this->renderFields(false, [
			EmailPreferencesService::PREF_TICKET_ASSIGNMENT => false,
		]);

		// The disabled key renders the modifier class + disabled attribute.
		self::assertStringContainsString('tc-email-prefs__row--disabled', $html);
		self::assertMatchesRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_TICKET_ASSIGNMENT . '"[^>]*disabled/s',
			$html,
		);
		// The admin hint is appended inside that row's help line only.
		self::assertMatchesRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_TICKET_ASSIGNMENT . '-help"[^>]*>\s*email_pref_ticket_assignment_help email_pref_disabled_by_admin/s',
			$html,
		);
		// Enabled keys keep the legacy render — no modifier, no hint.
		self::assertMatchesRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_CUSTOMER_REPLY . '"[^>]*aria-describedby/s',
			$html,
		);
		self::assertDoesNotMatchRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_CUSTOMER_REPLY . '"[^>]*disabled/s',
			$html,
		);
		self::assertSame(1, substr_count($html, 'email_pref_disabled_by_admin'));
	}

	public function testGuestFieldsRenderDisabledControlAndHintForGlobalOffKey(): void
	{
		$html = $this->renderFields(true, [
			EmailPreferencesService::PREF_GUEST_TICKET_UPDATED => false,
		]);

		self::assertMatchesRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_GUEST_TICKET_UPDATED . '"[^>]*disabled/s',
			$html,
		);
		self::assertMatchesRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_GUEST_TICKET_UPDATED . '-help"[^>]*>\s*email_pref_guest_ticket_updated_help email_pref_disabled_by_admin/s',
			$html,
		);
		// Guest render shows only the guest section.
		self::assertStringNotContainsString('email_prefs_ticket_section', $html);
	}

	public function testPortalPartialRendersDisabledItemForGlobalOffKey(): void
	{
		$html = $this->renderPortal([
			EmailPreferencesService::PREF_GUEST_TICKET_CREATED => false,
		]);

		self::assertStringContainsString('portal-email-prefs__item--disabled', $html);
		self::assertMatchesRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_GUEST_TICKET_CREATED . '"[^>]*disabled/s',
			$html,
		);
		self::assertMatchesRegularExpression(
			'/id="pref-' . EmailPreferencesService::PREF_GUEST_TICKET_CREATED . '-help"[^>]*>\s*email_pref_guest_ticket_created_help email_pref_disabled_by_admin/s',
			$html,
		);
		self::assertSame(1, substr_count($html, 'email_pref_disabled_by_admin'));
	}

	public function testAbsentGlobalMapKeepsLegacyAllEnabledRender(): void
	{
		foreach ([$this->renderFields(true, null), $this->renderPortal(null)] as $html) {
			self::assertStringNotContainsString('disabled', $html);
			self::assertStringNotContainsString('email_pref_disabled_by_admin', $html);
		}
		self::assertStringNotContainsString('--disabled', $this->renderFields(false, null));
	}

	/**
	 * @param array<string,bool>|null $prefGlobalEnabled
	 */
	private function renderFields(bool $isGuest, ?array $prefGlobalEnabled): string
	{
		$l = $this->l10nStub();
		$pref = static fn (string $key, string $default = 'yes'): string => $default;
		$_ = [];
		if ($prefGlobalEnabled !== null) {
			$_['prefGlobalEnabled'] = $prefGlobalEnabled;
		}

		ob_start();
		include dirname(__DIR__, 2) . '/templates/common/email-preferences-fields.php';
		return (string)ob_get_clean();
	}

	/**
	 * @param array<string,bool>|null $prefGlobalEnabled
	 */
	private function renderPortal(?array $prefGlobalEnabled): string
	{
		$l = $this->l10nStub();
		$pref = static fn (string $key, string $default = 'yes'): string => $default;
		$_ = [];
		if ($prefGlobalEnabled !== null) {
			$_['prefGlobalEnabled'] = $prefGlobalEnabled;
		}

		ob_start();
		include dirname(__DIR__, 2) . '/templates/common/email-preferences-guest-portal.php';
		return (string)ob_get_clean();
	}

	private function l10nStub(): object
	{
		return new class () {
			public function t(string $text, array $parameters = []): string
			{
				$out = $text;
				foreach ($parameters as $parameter) {
					$out = preg_replace('/%s/', (string)$parameter, $out, 1) ?? $out;
				}
				return $out;
			}
		};
	}
}
