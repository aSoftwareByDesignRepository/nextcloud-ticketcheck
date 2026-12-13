#!/usr/bin/env node
/**
 * CI grep gates for TicketCheck visual refactor (ARCH-19).
 */
const { execSync } = require('child_process');
const path = require('path');

const root = path.join(__dirname, '..');

function rg(pattern, glob, extraArgs = '') {
	try {
		const out = execSync(
			`rg -n ${extraArgs} '${pattern.replace(/'/g, "'\\''")}' ${glob} 2>/dev/null || true`,
			{ cwd: root, encoding: 'utf8', shell: '/bin/bash' }
		).trim();
		return out;
	} catch {
		return '';
	}
}

const gates = [
	{
		name: 'no prompt() in js/',
		pattern: 'prompt\\(',
		glob: 'js',
	},
	{
		name: 'no force-dark-mode',
		pattern: 'force-dark-mode',
		glob: '.',
		extraArgs:
			'--glob "!scripts/lint-grep-gates.js" --glob "!docs/**" --glob "!**/README.md" --glob "!pm/**"',
	},
	{
		name: 'no English date format in templates',
		pattern: "->format\\('M d, Y'|date\\('M d, Y'",
		glob: 'templates',
	},
	{
		name: 'no OC::$server in templates',
		pattern: 'OC::\\$server',
		glob: 'templates',
	},
	{
		name: 'no REQUEST_URI in templates',
		pattern: 'REQUEST_URI',
		glob: 'templates',
	},
	{
		name: 'no duplicate h1 outside shell/access-denied',
		pattern: '<h1 ',
		glob: 'templates',
		extraArgs: '--glob "!templates/common/page-start.php" --glob "!templates/access-denied.php" --glob "!templates/redirect.php" --glob "!templates/kb/index.php" --glob "!templates/portal/kb.php" --glob "!templates/needs-role.php" --glob "!templates/optout.php"',
	},
	{
		name: 'no window.confirm in js',
		pattern: '\\bconfirm\\(',
		glob: 'js',
		extraArgs: '--glob "!js/common/components.js"',
	},
	{
		// Native alert() is a blocking modal — use TicketCheckMessaging via window.tcAlert
		name: 'no window.alert in js',
		pattern: '(?<![A-Za-z0-9_.$])alert\\(',
		glob: 'js',
		extraArgs: '-P --glob "!js/common/messaging.js"',
	},
	{
		name: 'no emoji in js UI',
		pattern: '📎|💾|✅|❌|🔒|⭐|🎉',
		glob: 'js',
	},
	{
		name: 'no English sentence keys in CustomerPortalController l10n',
		pattern: "\\$l->t\\('[A-Z][^']{8,}'\\)",
		glob: 'lib/Controller/CustomerPortalController.php',
	},
	{
		name: 'no raw fetch(OC.generateUrl) in js (use TicketCheckApi)',
		pattern: 'fetch\\(OC\\.generateUrl',
		glob: 'js',
		extraArgs: '--glob "!js/common/api.js"',
	},
	{
		// Templates may only register assets via PageRenderTrait/FrontEndAssetService.
		// Permitted exceptions: layout.guest.php (NC guest shell wrapper) and the
		// no-shell calm-state pages access-denied.php / needs-role.php (each loads
		// only app.css — there is no PageRenderTrait shell on those routes).
		name: 'no Util::addScript/Style in templates',
		pattern: 'Util::add(Script|Style)',
		glob: 'templates',
		extraArgs: '-P --glob "!templates/layout.guest.php" --glob "!templates/access-denied.php" --glob "!templates/needs-role.php"',
	},
	{
		// Templates must use IconCatalog / data-lucide — not hand-rolled SVG.
		// license-page.php is exempt: it is a canonical _shared pack file
		// synced into ~15 apps, most of which have no icons.js/IconCatalog,
		// so inline SVG is its only portable icon mechanism.
		// parts/settings/transfer.php is exempt for the same reason: it is
		// rendered from the shared config-transfer template into every
		// consumer app, several of which ship no icons pack.
		name: 'no inline <svg> in templates',
		pattern: '<svg\\b',
		glob: 'templates',
		extraArgs: '--glob "!templates/layout.guest.php" --glob "!templates/common/license-page.php" --glob "!templates/parts/settings/transfer.php"',
	},
	{
		// Guest portal must rely on `tc-*` body/html classes (set by
		// `js/common/nav.js`) — never the legacy `helpdesk-has-nav` or
		// `helpdesk-nav-docked` markers, which are dead code.
		name: 'no helpdesk-has-nav / helpdesk-nav-docked in js',
		pattern: 'helpdesk-has-nav|helpdesk-nav-docked',
		glob: 'js',
	},
	{
		name: 'no body.guest-user helpdesk-nav selectors in app.css',
		pattern: 'body\\.guest-user.*helpdesk-nav',
		glob: 'css/app.css',
	},
	{
		name: 'no legacy NC button primary/secondary in templates',
		pattern: 'class="button (primary|secondary)"',
		glob: 'templates',
	},
	{
		name: 'no legacy NC button primary/secondary in lib',
		pattern: "'button primary'|\"button primary\"|'button secondary'|\"button secondary\"",
		glob: 'lib',
	},
	{
		name: 'no legacy NC button classes in js',
		pattern: "class: 'button",
		glob: 'js',
	},
	{
		// NN-03 (SPEC ticketcheck-category-labels-2026-10): render surfaces must
		// resolve labels via categoryLabelMap / TicketCategoryService — never
		// compose `category_*` l10n keys directly. Exception:
		// portal-ticket-row.php keeps one `??`-guarded degrade fallback for when
		// the controller omits the map (rollback/mid-upgrade safety).
		name: 'no direct category_* l10n composition in templates/js',
		pattern: "'category_'\\s*[.+]|\"category_\"\\s*[.+]|`category_\\$\\{",
		glob: '{templates,js}',
		extraArgs: '--glob "!templates/common/portal-ticket-row.php"',
	},
];

let failed = false;
	for (const gate of gates) {
	const extra = (gate.extraArgs ? gate.extraArgs + ' ' : '') + '--glob "!vendor/**"';
	const hits = rg(gate.pattern, gate.glob, extra);
	if (hits) {
		console.error(`FAIL: ${gate.name}\n${hits}\n`);
		failed = true;
	} else {
		console.log(`OK: ${gate.name}`);
	}
}

process.exit(failed ? 1 : 0);
