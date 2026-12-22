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
	{
		// W2 (FM-07): the typed MIME tree is the only classifier. A consumer
		// that reads raw BODYSTRUCTURE-shaped keys re-opens the three-walker
		// bug class this slice retires. Allowed patterns are named below with
		// a written reason, never a blanket exemption.
		name: 'no raw MIME part metadata outside the Mime namespace',
		pattern: "\\$[A-Za-z_][A-Za-z0-9_]*\\[(?:'|\")(?:disposition|encoding|cid|params)(?:'|\")\\]",
		glob: 'lib',
		extraArgs: '--glob "!lib/Support/Mime/**" --glob "!lib/Support/ImapSyncClient.php"',
		allow: [
			{
				file: 'lib/Service/InboundAttachmentIngestService.php',
				match: "$part['encoding']",
				reason: 'fetch-plan entry produced by planFetch, not BODYSTRUCTURE metadata',
			},
			{
				file: 'lib/Middleware/AgentAuthMiddleware.php',
				match: "$tool['params']",
				reason: 'LLM tool schema, not a MIME part',
			},
		],
	},
	{
		// W2 (FM-07): S-expression parsing stays in the IMAP protocol layer
		// and its Mime adapter.
		name: 'no BODYSTRUCTURE parsing outside the IMAP protocol layer / Mime namespace',
		pattern: 'parseBodyStructure\\(',
		glob: 'lib',
		extraArgs: '--glob "!lib/Support/Mime/**" --glob "!lib/Support/ImapSyncClient.php"',
	},
];

function selfTest() {
	const rawGate = gates.find((g) => g.name.startsWith('no raw MIME part metadata'));
	const parseGate = gates.find((g) => g.name.startsWith('no BODYSTRUCTURE parsing'));
	if (!rawGate || !parseGate) {
		console.error('FAIL self-test: MIME gates missing');
		return 1;
	}
	const rawPattern = new RegExp(rawGate.pattern);
	const parsePattern = new RegExp(parseGate.pattern);
	const violation = "$part['disposition'] === 'attachment';";
	const clean = '$part->disposition();';
	const parseViolation = 'ImapSyncClient::parseBodyStructure($sexp);';
	if (!rawPattern.test(violation)) {
		console.error('FAIL self-test: raw metadata violation not detected');
		return 1;
	}
	if (rawPattern.test(clean)) {
		console.error('FAIL self-test: clean typed access flagged');
		return 1;
	}
	if (!parsePattern.test(parseViolation)) {
		console.error('FAIL self-test: BODYSTRUCTURE parse violation not detected');
		return 1;
	}
	if (parsePattern.test('$tree = MimeTree::fromStructureSexp($sexp);')) {
		console.error('FAIL self-test: typed adapter call flagged');
		return 1;
	}
	console.log('OK: gate self-test (violations detected, clean patterns pass)');
	return 0;
}

if (process.argv.includes('--self-test')) {
	process.exit(selfTest());
}

let failed = false;
	for (const gate of gates) {
	const extra = (gate.extraArgs ? gate.extraArgs + ' ' : '') + '--glob "!vendor/**"';
	let hits = rg(gate.pattern, gate.glob, extra);
	const allowed = [];
	if (hits && gate.allow) {
		const kept = [];
		for (const line of hits.split('\n')) {
			const entry = gate.allow.find((a) => line.startsWith(a.file + ':') && line.includes(a.match));
			if (entry) {
				allowed.push(`${entry.reason}\n    ${line}`);
				continue;
			}
			kept.push(line);
		}
		hits = kept.join('\n');
	}
	for (const note of allowed) {
		console.log(`ALLOWED: ${gate.name}\n  ${note}`);
	}
	if (hits) {
		console.error(`FAIL: ${gate.name}\n${hits}\n`);
		failed = true;
	} else {
		console.log(`OK: ${gate.name}`);
	}
}

process.exit(failed ? 1 : 0);
