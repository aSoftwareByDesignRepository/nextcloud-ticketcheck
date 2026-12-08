// @ts-check
/**
 * Contract self-proof for the `card-sibling-margin` leg of
 * _shared/e2e/atlas-rendered-surface-contract.js.
 *
 * The leg exists because `.card + .card { margin-top }` rules keep leaking
 * into gap-managed containers (ticketcheck setup cards 2026-12-07; same class
 * latent in learncheck/bookingcheck). This spec mutation-proves the detector
 * itself on the live app shell:
 *   - single-column grid + gap + sibling margin  → must flag
 *   - flex column + gap + sibling margin         → must flag
 *   - multi-column gap grid WITHOUT margin       → must NOT flag (green path)
 *   - plain flow block where margin is legit     → must NOT flag (flow rhythm)
 *
 * Deterministic: the fixtures are injected into #tc-main-content, so the
 * proof does not depend on seeded instance data.
 */
const { test, expect } = require('@playwright/test');
const { ensureAuthenticated } = require('./helpers/auth-guard');
const { assertAtlasRenderedSurface } = require('../../_shared/e2e/atlas-rendered-surface-contract');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
const SURFACE_OPTS = {
	content: '#tc-main-content, #app-content',
	navExclude: '#app-navigation, nav, .tc-nav',
	listAllow: '.tc-guests-project-access, .settings-app-access-preview__list, .tc-list-cards, .tc-stage__list, .tc-bucket__list ul',
	controlAllow: '.tc-sla-hours',
};

function injectFixtures() {
	const host = document.querySelector('#tc-main-content');
	const mk = (id, style, leaked) => {
		const box = document.createElement('div');
		box.id = id;
		box.setAttribute('style', style);
		box.innerHTML = '<article class="probe-card"><p>first</p></article><article class="probe-card"><p>second</p></article>';
		if (leaked) {
			box.children[1].style.marginTop = '24px';
		}
		host.appendChild(box);
	};
	mk('probe-grid-1col', 'display:grid; grid-template-columns:1fr; row-gap:12px;', true);
	mk('probe-flex-col', 'display:flex; flex-direction:column; row-gap:12px;', true);
	mk('probe-grid-clean', 'display:grid; grid-template-columns:1fr 1fr; gap:12px;', false);
	mk('probe-flow-plain', 'display:block;', true);
}

test.describe('card-sibling-margin contract leg — mutation proof', () => {
	test.beforeEach(async ({ page }) => {
		await ensureAuthenticated(page);
	});

	test('clean dashboard passes the margin leg', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		await assertAtlasRenderedSurface(page, SURFACE_OPTS);
	});

	test('margin leaks into gap grid + flex are flagged; legit rhythm is not', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		await page.evaluate(injectFixtures);

		let err = null;
		try {
			await assertAtlasRenderedSurface(page, SURFACE_OPTS);
		} catch (e) {
			err = e;
		}
		const msg = String(err && err.message);
		expect(err, 'contract passed despite injected margin leaks — detector is dead').toBeTruthy();
		expect(msg, 'leak in a gap-managed grid was not flagged').toContain('card-sibling-margin');
		expect(msg, 'single-column grid leak not flagged').toContain('probe-grid-1col');
		expect(msg, 'flex column leak not flagged').toContain('probe-flex-col');
		expect(msg, 'clean gap grid flagged — false positive').not.toContain('probe-grid-clean');
		expect(msg, 'plain flow margin flagged — false positive').not.toContain('probe-flow-plain');
	});
});
