<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Tests\Unit\Service;

use OCA\Ticketcheck\Service\SettingsSectionCatalog;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Pure unit tests for the settings sub-page catalog — the single source of
 * truth for routes, controller validation, template dispatch, and the legacy
 * anchor forwarding.
 */
final class SettingsSectionCatalogTest extends TestCase
{
	private SettingsSectionCatalog $catalog;

	protected function setUp(): void
	{
		parent::setUp();
		$this->catalog = new SettingsSectionCatalog();
	}

	private function l10n(): IL10N
	{
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, $parameters = []): string => 'T:' . $text,
		);
		return $l;
	}

	public function testDefaultSectionIsAccessAndListed(): void
	{
		self::assertSame('access', SettingsSectionCatalog::DEFAULT_SECTION);
		self::assertContains(SettingsSectionCatalog::DEFAULT_SECTION, SettingsSectionCatalog::SECTIONS);
		self::assertContains(SettingsSectionCatalog::DEFAULT_SECTION, SettingsSectionCatalog::routableSections());
		self::assertNotContains(SettingsSectionCatalog::DEFAULT_SECTION, SettingsSectionCatalog::HIDDEN_SECTIONS);
	}

	public function testSectionsAreUniqueLowercaseSlugs(): void
	{
		$sections = SettingsSectionCatalog::SECTIONS;
		self::assertSame($sections, array_values(array_unique($sections)), 'Section slugs must be unique');
		foreach ($sections as $section) {
			self::assertMatchesRegularExpression(
				'/^[a-z]+(-[a-z]+)*$/',
				$section,
				"Slug '{$section}' must be lowercase kebab-case (URL- and regex-safe)",
			);
		}
	}

	public function testHiddenSectionsAreSubsetOfCatalogAndDisjointFromRoutable(): void
	{
		self::assertSame([], SettingsSectionCatalog::HIDDEN_SECTIONS);
		foreach (SettingsSectionCatalog::HIDDEN_SECTIONS as $hidden) {
			self::assertContains($hidden, SettingsSectionCatalog::SECTIONS, "Hidden '{$hidden}' must stay registered");
			self::assertNotContains($hidden, SettingsSectionCatalog::routableSections());
		}
		// Routable = SECTIONS minus HIDDEN, order preserved.
		self::assertSame(
			['access', 'categories', 'statuses', 'resources', 'time-capture', 'comments', 'email', 'inbound-mail', 'mail-status', 'knowledge-base', 'kb-categories', 'escalation', 'sla', 'license', 'support', 'about', 'agent', 'transfer'],
			SettingsSectionCatalog::routableSections(),
		);
	}

	public function testIsSectionAcceptsEveryRoutableSlug(): void
	{
		foreach (SettingsSectionCatalog::routableSections() as $section) {
			self::assertTrue($this->catalog->isSection($section), "isSection('{$section}') must be true");
		}
	}

	public function testIsSectionRejectsHiddenSections(): void
	{
		foreach (SettingsSectionCatalog::HIDDEN_SECTIONS as $section) {
			self::assertFalse($this->catalog->isSection($section), "Hidden '{$section}' must not be reachable");
		}
		// Every section is routable today — pin the restored pair so this
		// cannot silently regress to a hidden license/support page.
		self::assertTrue($this->catalog->isSection('license'));
		self::assertTrue($this->catalog->isSection('support'));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function rejectedSectionProvider(): array
	{
		return [
			'empty string' => [''],
			'unknown slug' => ['nonsense'],
			'case variant' => ['Access'],
			'trailing whitespace' => ['access '],
			'leading whitespace' => [' access'],
			'path traversal' => ['../access'],
			'alternation injection' => ['access|email'],
			'null byte' => ["access\0"],
			'legacy anchor id' => ['settings-access-heading'],
		];
	}

	/**
	 * @dataProvider rejectedSectionProvider
	 */
	public function testIsSectionRejectsInvalidInput(string $candidate): void
	{
		self::assertFalse($this->catalog->isSection($candidate));
	}

	public function testRouteRequirementIsPipeJoinedAllowlist(): void
	{
		$requirement = SettingsSectionCatalog::routeRequirement();
		self::assertSame(implode('|', SettingsSectionCatalog::routableSections()), $requirement);
		self::assertMatchesRegularExpression('/^[a-z-]+(\|[a-z-]+)*$/', $requirement);
		foreach (SettingsSectionCatalog::routableSections() as $section) {
			self::assertSame(
				1,
				preg_match('/^(?:' . $requirement . ')$/', $section),
				"Requirement regex must accept '{$section}'",
			);
		}
		foreach (SettingsSectionCatalog::HIDDEN_SECTIONS as $hidden) {
			self::assertSame(
				0,
				preg_match('/^(?:' . $requirement . ')$/', $hidden),
				"Requirement regex must reject hidden '{$hidden}'",
			);
		}
		self::assertSame(0, preg_match('/^(?:' . $requirement . ')$/', 'not-a-section'));
	}

	public function testEveryLegacyAnchorMapsToARoutableSection(): void
	{
		self::assertNotSame([], SettingsSectionCatalog::LEGACY_ANCHORS);
		foreach (SettingsSectionCatalog::LEGACY_ANCHORS as $anchor => $section) {
			self::assertTrue(
				$this->catalog->isSection($section),
				"Legacy anchor '{$anchor}' targets non-routable section '{$section}'",
			);
		}
	}

	public function testHiddenLegacyAnchorsTargetHiddenSectionsOnly(): void
	{
		foreach (SettingsSectionCatalog::HIDDEN_LEGACY_ANCHORS as $anchor => $section) {
			self::assertContains($section, SettingsSectionCatalog::HIDDEN_SECTIONS, "Hidden anchor '{$anchor}' must target a hidden section");
			self::assertArrayNotHasKey($anchor, SettingsSectionCatalog::LEGACY_ANCHORS, "Hidden anchor '{$anchor}' must not forward while hidden");
		}
		// Restored anchors forward again — pin them so a re-hide without the
		// anchor move back fails loudly here instead of stranding bookmarks.
		self::assertSame('license', SettingsSectionCatalog::LEGACY_ANCHORS['tc-license-panel'] ?? null);
		self::assertSame('support', SettingsSectionCatalog::LEGACY_ANCHORS['tc-support-us'] ?? null);
	}

	public function testEveryRoutableSectionIsReachableFromALegacyAnchor(): void
	{
		$targets = array_values(array_unique(array_values(SettingsSectionCatalog::LEGACY_ANCHORS)));
		sort($targets);
		$sections = SettingsSectionCatalog::routableSections();
		sort($sections);
		self::assertSame($sections, $targets, 'Every routable section owns at least one legacy anchor');
	}

	public function testLabelsArePinnedAndTranslated(): void
	{
		$l = $this->l10n();
		$expected = [
			'access' => 'T:Access control',
			'categories' => 'T:Ticket categories',
			'statuses' => 'T:Ticket statuses',
			'resources' => 'T:Ticket resources',
			'time-capture' => 'T:timecapture_title',
			'comments' => 'T:Comment management',
			'email' => 'T:Email notifications',
			'inbound-mail' => 'T:Inbound email (IMAP)',
			'mail-status' => 'T:Mail diagnostics',
			'knowledge-base' => 'T:Knowledge base settings',
			'kb-categories' => 'T:Knowledge base categories',
			'escalation' => 'T:Escalation rules',
			'sla' => 'T:SLA targets',
			'license' => 'T:Mobile license',
			'support' => 'T:Support & us',
			'about' => 'T:About this project',
			'agent' => 'T:AI access (MCP)',
			'transfer' => 'T:Transfer configuration',
		];
		self::assertSame(array_keys($expected), SettingsSectionCatalog::SECTIONS, 'Label pinning must cover the catalog in order');
		foreach ($expected as $section => $label) {
			self::assertSame($label, $this->catalog->label($l, $section));
		}
	}

	public function testNavLabelsAreShortPinnedAndTranslated(): void
	{
		$l = $this->l10n();
		$expected = [
			'access' => 'T:Access',
			'categories' => 'T:Categories',
			'statuses' => 'T:Statuses',
			'resources' => 'T:Resources',
			'time-capture' => 'T:timecapture_title',
			'comments' => 'T:Comments',
			'email' => 'T:Email',
			'inbound-mail' => 'T:Inbound mail',
			'mail-status' => 'T:Mail status',
			'knowledge-base' => 'T:Knowledge base',
			'kb-categories' => 'T:KB categories',
			'escalation' => 'T:Escalation',
			'sla' => 'T:SLA',
			'license' => 'T:License',
			'support' => 'T:Support us',
			'about' => 'T:About this project',
			'agent' => 'T:AI access',
			'transfer' => 'T:Transfer',
		];
		self::assertSame(array_keys($expected), SettingsSectionCatalog::SECTIONS, 'Nav-label pinning must cover the catalog in order');
		foreach ($expected as $section => $label) {
			$nav = $this->catalog->navLabel($l, $section);
			self::assertSame($label, $nav);
			$page = $this->catalog->label($l, $section);
			self::assertLessThanOrEqual(
				strlen($page),
				strlen($nav),
				"navLabel('{$section}') must not be longer than label()",
			);
		}
		self::assertSame('T:Settings', $this->catalog->navLabel($l, 'nonsense'));
	}

	public function testLabelFallsBackToSettingsForUnknownSection(): void
	{
		self::assertSame('T:Settings', $this->catalog->label($this->l10n(), 'nonsense'));
		self::assertSame('T:Settings', $this->catalog->label($this->l10n(), ''));
	}

	public function testHelpTextsAreDistinctTranslatedAndSectionSpecific(): void
	{
		$l = $this->l10n();
		$fingerprints = [
			'access' => 'settings_app_access_lead',
			'categories' => 'settings_categories_lead',
			'statuses' => 'settings_statuses_lead',
			'resources' => 'settings_resources_lead',
			'email' => 'settings_email_lead',
			'knowledge-base' => 'settings_kb_lead',
			'kb-categories' => 'settings_kb_categories_lead',
			'escalation' => 'settings_escalation_lead',
			'sla' => 'settings_sla_lead',
			'about' => 'settings_about_lead',
		];
		$seen = [];
		foreach ($fingerprints as $section => $fingerprint) {
			$help = $this->catalog->help($l, $section);
			self::assertStringStartsWith('T:', $help, "help('{$section}') must be translated");
			self::assertStringContainsString($fingerprint, $help, "help('{$section}') lost its section-specific copy");
			self::assertNotContains($help, $seen, "help('{$section}') duplicates another section's copy");
			$seen[] = $help;
		}
	}

	public function testHelpIsEmptyForSelfDescribingPanelsAndUnknown(): void
	{
		$l = $this->l10n();
		self::assertSame('', $this->catalog->help($l, 'license'), 'License panel ships its own intro');
		self::assertSame('', $this->catalog->help($l, 'support'), 'Support panel ships its own intro');
		self::assertSame('', $this->catalog->help($l, 'nonsense'));
	}
}
