<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * PM-08 template contract: the mail diagnostics page is dispatched, read-only,
 * renders from the service payload, and its strings are all translated.
 */
class MailStatusTemplateContractTest extends TestCase
{
	private function read(string $rel): string
	{
		$path = dirname(__DIR__, 2) . '/' . $rel;
		self::assertFileExists($path);
		return (string)file_get_contents($path);
	}

	public function testSectionIsRoutedDispatchedAndAnchored(): void
	{
		self::assertStringContainsString('mail-status', $this->read('appinfo/routes.php'));
		self::assertStringContainsString("'mail-status' => 'mail-status.php'", $this->read('templates/settings.php'));
		self::assertStringContainsString('settings-mail-status-heading', $this->read('templates/parts/settings/mail-status.php'));
		self::assertStringContainsString("'settings-mail-status-heading' => 'mail-status'", $this->read('lib/Service/SettingsSectionCatalog.php'));
	}

	public function testPageIsReadOnly(): void
	{
		$tpl = $this->read('templates/parts/settings/mail-status.php');
		self::assertStringNotContainsString('<form', $tpl);
		self::assertStringNotContainsString('method="post"', $tpl);
		self::assertStringNotContainsString('requesttoken', $tpl);
		// The only control is the clipboard copy of the already-rendered bundle.
		self::assertSame(1, substr_count($tpl, '<button'));
		self::assertStringContainsString('type="button"', $tpl);
	}

	public function testRendersFromServicePayloadIncludingReviewLink(): void
	{
		$tpl = $this->read('templates/parts/settings/mail-status.php');
		self::assertStringContainsString("\$_['mailStatus']", $tpl);
		self::assertStringContainsString("\$_['mailStatusBundle']", $tpl);
		self::assertStringContainsString("\$_['mailStatusReviewUrl']", $tpl);
		self::assertStringContainsString('id="mail-status-events"', $tpl);
		self::assertStringContainsString('id="mail-status-bundle"', $tpl);
		// The bundle scrolls; a scrollable region needs keyboard access (axe
		// scrollable-region-focusable, e2e /settings/mail-status).
		self::assertStringContainsString('tabindex="0"', $tpl);
		self::assertStringContainsString('id="mail-status-copy"', $tpl);
		self::assertStringContainsString("t('mail_status_events_empty')", $tpl);
	}

	public function testEventsTableUsesMobileCardContract(): void
	{
		$tpl = $this->read('templates/parts/settings/mail-status.php');
		self::assertStringContainsString('id="mail-status-events-card"', $tpl);
		self::assertStringContainsString('class="helpdesk-table tc-table--cards"', $tpl);
		self::assertSame(7, substr_count($tpl, 'data-cell="'), 'every rendered events cell carries exactly one localized card label');
		foreach (['direction', 'event', 'transport', 'reason', 'recipient', 'attachments', 'time'] as $column) {
			self::assertStringContainsString('data-cell="<?php p($l->t(\'mail_status_col_' . $column . '\')); ?>"', $tpl, 'missing data-cell for ' . $column);
		}

		$css = $this->read('css/app.css');
		self::assertStringContainsString('#mail-status-events.tc-table--cards td[data-cell]::before', $css);
		self::assertStringContainsString('content: attr(data-cell)', $css);
		self::assertStringContainsString('white-space: normal;', $css);
		self::assertStringContainsString('overflow-wrap: anywhere;', $css);
		self::assertStringContainsString('container-type: inline-size;', $css);
		self::assertStringContainsString('@container tc-mail-status-events (width < 768px)', $css);
	}

	public function testNeverRendersRawAddressesOrPayloads(): void
	{
		$tpl = $this->read('templates/parts/settings/mail-status.php');
		foreach (['to_email', 'from_addr', 'customer_addr', 'getSubject', 'payload'] as $forbidden) {
			self::assertStringNotContainsString($forbidden, $tpl);
		}
	}

	public function testEveryTemplateStringExistsInEnglishCatalog(): void
	{
		$tpl = $this->read('templates/parts/settings/mail-status.php');
		$catalog = json_decode($this->read('l10n/en.json'), true, 512, JSON_THROW_ON_ERROR)['translations'];
		preg_match_all("/t\\('([^']+)'/", $tpl, $m);
		self::assertNotSame([], $m[1]);
		foreach (array_unique($m[1]) as $key) {
			self::assertArrayHasKey($key, $catalog, 'missing l10n key: ' . $key);
		}
	}
}
