<?php

declare(strict_types=1);

namespace OCA\Ticketcheck\Service;

use OCP\IL10N;

/**
 * Single source of truth for the split settings sub-pages.
 *
 * Every artifact that knows about settings sections derives from this class:
 *  - appinfo/routes.php pins its `{section}` requirement to {@see routeRequirement()},
 *  - SettingsController validates and titles pages through it,
 *  - templates/settings.php dispatches to templates/parts/settings/<section>.php,
 *  - js/settings-legacy-redirect.js mirrors {@see LEGACY_ANCHORS} for old `/settings#anchor` links.
 *
 * Contract tests in tests/Unit assert all four artifacts stay in sync, so a
 * drifting copy fails CI instead of shipping a dead link.
 */
final class SettingsSectionCatalog
{
	public const DEFAULT_SECTION = 'access';

	/**
	 * Ordered section slugs — order drives the sidebar sub-navigation.
	 *
	 * This is the registry of every known section, including hidden ones.
	 * Routable (reachable) sections are derived via {@see routableSections()}.
	 *
	 * @var list<string>
	 */
	public const SECTIONS = [
		'access',
		'categories',
		'statuses',
		'resources',
		'time-capture',
		'comments',
		'email',
		'inbound-mail',
		'mail-status',
		'knowledge-base',
		'kb-categories',
		'escalation',
		'sla',
		'license',
		'support',
		'about',
		'agent',
		'transfer',
	];

	/**
	 * Sections registered but not reachable — removed from routing, sidebar
	 * sub-navigation, chip bar, and legacy-anchor forwarding. Templates,
	 * controller params, and label/navLabel arms stay in place so restoring
	 * a hidden section is a one-line removal here.
	 *
	 * Currently empty: every registered section is routable (license and
	 * support were restored 2026-12-08). To hide a section again, add its
	 * slug here and move its anchors to {@see HIDDEN_LEGACY_ANCHORS}.
	 *
	 * @var list<string>
	 */
	public const HIDDEN_SECTIONS = [];

	/**
	 * Legacy single-page anchors → owning section slug.
	 *
	 * The old settings page was one long document with jump anchors. URL
	 * fragments never reach the server, so js/settings-legacy-redirect.js uses
	 * this map to forward stale bookmarks client-side.
	 *
	 * @var array<string, string>
	 */
	public const LEGACY_ANCHORS = [
		'settings-categories-heading' => 'categories',
		'ticket-categories' => 'categories',
		'settings-statuses-heading' => 'statuses',
		'ticket-statuses' => 'statuses',
		'ticket-resources' => 'resources',
		'settings-resources-heading' => 'resources',
		'settings-time-capture-heading' => 'time-capture',
		'settings-comments-heading' => 'comments',
		'settings-email-heading' => 'email',
		'settings-inbound-mail-heading' => 'inbound-mail',
		'settings-mail-status-heading' => 'mail-status',
		'settings-kb-heading' => 'knowledge-base',
		'settings-access-heading' => 'access',
		'app-access-preview-card' => 'access',
		'app-access-preview-heading' => 'access',
		'kb-categories' => 'kb-categories',
		'settings-kb-categories-heading' => 'kb-categories',
		'escalation-rules' => 'escalation',
		'settings-escalation-heading' => 'escalation',
		'settings-sla-heading' => 'sla',
		'settings-about-heading' => 'about',
		// The transfer cards are new (no legacy mega-page anchor existed);
		// the entry keeps the every-routable-section-needs-an-anchor
		// contract and gives deep links a stable target.
		// The agent surface is new (no legacy mega-page anchor existed); the
		// entry keeps the every-routable-section-needs-an-anchor contract and
		// gives deep links a stable target — the partial owns this id.
		'tc-agent-access' => 'agent',
		'tc-transfer-export-card' => 'transfer',
		'ticketcheck-license' => 'license',
		'tc-license-panel' => 'license',
		'tc-license-heading' => 'license',
		'tc-support-us' => 'support',
		'tc-support-us-title' => 'support',
	];

	/**
	 * Anchors owned by {@see HIDDEN_SECTIONS}. Removed from LEGACY_ANCHORS so
	 * stale bookmarks are not forwarded to a 404; restore together with the
	 * section.
	 *
	 * @var array<string, string>
	 */
	public const HIDDEN_LEGACY_ANCHORS = [];

	/**
	 * Sections that resolve to a real sub-page right now.
	 *
	 * @return list<string>
	 */
	public static function routableSections(): array
	{
		return array_values(array_diff(self::SECTIONS, self::HIDDEN_SECTIONS));
	}

	public function isSection(string $section): bool
	{
		return in_array($section, self::routableSections(), true);
	}

	/**
	 * Value for the `{section}` route placeholder requirement.
	 */
	public static function routeRequirement(): string
	{
		return implode('|', self::routableSections());
	}

	/**
	 * Human page title (H1 / breadcrumb current). Longer, descriptive copy.
	 */
	public function label(IL10N $l, string $section): string
	{
		return match ($section) {
			'access' => $l->t('Access control'),
			'categories' => $l->t('Ticket categories'),
			'statuses' => $l->t('Ticket statuses'),
			'resources' => $l->t('Ticket resources'),
			'time-capture' => $l->t('timecapture_title'),
			'comments' => $l->t('Comment management'),
			'email' => $l->t('Email notifications'),
			'inbound-mail' => $l->t('Inbound email (IMAP)'),
			'mail-status' => $l->t('Mail diagnostics'),
			'knowledge-base' => $l->t('Knowledge base settings'),
			'kb-categories' => $l->t('Knowledge base categories'),
			'escalation' => $l->t('Escalation rules'),
			'sla' => $l->t('SLA targets'),
			'license' => $l->t('Mobile license'),
			'support' => $l->t('Support & us'),
			'about' => $l->t('About this project'),
			'agent' => $l->t('AI access (MCP)'),
			'transfer' => $l->t('Transfer configuration'),
			default => $l->t('Settings'),
		};
	}

	/**
	 * Short sidebar / in-page chip label.
	 */
	public function navLabel(IL10N $l, string $section): string
	{
		return match ($section) {
			'access' => $l->t('Access'),
			'categories' => $l->t('Categories'),
			'statuses' => $l->t('Statuses'),
			'resources' => $l->t('Resources'),
			'time-capture' => $l->t('timecapture_title'),
			'comments' => $l->t('Comments'),
			'email' => $l->t('Email'),
			'inbound-mail' => $l->t('Inbound mail'),
			'mail-status' => $l->t('Mail status'),
			'knowledge-base' => $l->t('Knowledge base'),
			'kb-categories' => $l->t('KB categories'),
			'escalation' => $l->t('Escalation'),
			'sla' => $l->t('SLA'),
			'license' => $l->t('License'),
			'support' => $l->t('Support us'),
			// Intentionally the same string as label(): a bare "Über" reads
			// broken in German, and the full name still fits chips/sidebar.
			'about' => $l->t('About this project'),
			'agent' => $l->t('AI access'),
			'transfer' => $l->t('Transfer'),
			default => $l->t('Settings'),
		};
	}

	/**
	 * One-line page lead under the H1. Reuses existing settings_*_lead keys.
	 *
	 * License and support intentionally return '' — their panels ship a
	 * self-contained intro and a page lead would duplicate that copy.
	 */
	public function help(IL10N $l, string $section): string
	{
		return match ($section) {
			'access' => $l->t('settings_app_access_lead'),
			'categories' => $l->t('settings_categories_lead'),
			'statuses' => $l->t('settings_statuses_lead'),
			'resources' => $l->t('settings_resources_lead'),
			'time-capture' => $l->t('timecapture_admin_lead'),
			'comments' => $l->t('settings_comments_lead'),
			'email' => $l->t('settings_email_lead'),
			'inbound-mail' => $l->t('settings_inbound_mail_lead'),
			'mail-status' => $l->t('settings_mail_status_lead'),
			'knowledge-base' => $l->t('settings_kb_lead'),
			'kb-categories' => $l->t('settings_kb_categories_lead'),
			'escalation' => $l->t('settings_escalation_lead'),
			'sla' => $l->t('settings_sla_lead'),
			'about' => $l->t('settings_about_lead'),
			'agent' => $l->t('Connect an AI assistant with a scoped token. The token works only inside this app — never for your files, mail, or other apps.'),
			'transfer' => $l->t('Copy all settings, catalogues and data between a test and a production instance — one encrypted file, dry-run before anything is written.'),
			default => '',
		};
	}
}
