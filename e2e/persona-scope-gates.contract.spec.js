'use strict';

/**
 * Persona × scope contract gates for issues #18/#21/#23 (2026-12-13).
 *
 * Why this file exists: those bugs lived in persona/config cells no suite
 * exercised — project-only staff had no storage state anywhere (farm craft
 * captured only staff+guest), the NC-managed requester portal variant was
 * never asserted for guest-only chrome, and rendered language options were
 * never compared to the shipped locale roster. Each cell below is the
 * regression tripwire; a missing persona state skips loudly (never borrows
 * another persona's session via programmatic login).
 */

const fs = require('fs');
const path = require('path');
const { test, expect } = require('@playwright/test');
const {
	resolveGuestStorageState,
	resolveRequesterStorageState,
	resolveProjectMemberStorageState,
} = require('./helpers/guest-storage');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');

/** Goto without programmatic login: a login redirect means the persona
 *  storage state is missing/stale — skip instead of silently becoming
 *  another persona (ensureAuthenticated could log in as agent/guest). */
async function gotoAsPersona(page, url, personaLabel) {
	const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
	if (/\/login(\?|$)/.test(page.url())) {
		test.skip(true, `${personaLabel} storage state missing or stale — provide its E2E_* credentials in global-setup (see e2e/global-setup.js).`);
	}
	// A 500 error page satisfies locator-absence assertions spuriously —
	// persona pages must actually render (Atlas round 6 self-critique).
	expect(response.status(), `persona page ${url} must render, not error`).toBeLessThan(400);
	return page;
}

/**
 * POST the guest language endpoint from an authenticated persona page.
 * Mirrors js/common/api.js + js/guest-layout-boot.js: guest-identity pages
 * carry no usable NC requesttoken for this route — the app guard expects the
 * `tkc_csrf` double-submit cookie (field + X-TKC-CSRF header). NC-session
 * personas (requester) fall back to the requesttoken header and must get 403.
 */
async function postGuestLanguage(page, language) {
	return page.evaluate(async (lang) => {
		const headers = { 'Content-Type': 'application/x-www-form-urlencoded' };
		const body = { language: lang };
		const tkc = (document.cookie.match(/(?:^|;\s*)tkc_csrf=([^;]+)/) || [])[1];
		if (tkc) {
			const value = decodeURIComponent(tkc);
			headers['X-TKC-CSRF'] = value;
			body.tkc_csrf = value;
		} else {
			headers.requesttoken =
				(window.OC && OC.requestToken) ||
				document.head.getAttribute('data-requesttoken') ||
				(document.querySelector('input[name="requesttoken"]') || {}).value ||
				'';
		}
		const res = await fetch('/apps/ticketcheck/api/guest/language', {
			method: 'POST',
			headers,
			body: new URLSearchParams(body).toString(),
		});
		return { status: res.status, body: await res.text() };
	}, language);
}

test.describe('Persona gate: project-only staff (#18)', () => {
	test.use({ storageState: resolveProjectMemberStorageState() });

	test('app root redirects to projects, never the global dashboard', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/`, 'projectmember');
		await expect(page).toHaveURL(/\/apps\/ticketcheck\/projects\/?($|\?)/, { timeout: 15_000 });
	});

	test('dashboard URL redirects to projects instead of 403', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/dashboard`, 'projectmember');
		await expect(page).toHaveURL(/\/apps\/ticketcheck\/projects\/?($|\?)/, { timeout: 15_000 });
	});

	// Atlas round 6 (Lens 4 dead-end): ticket creation is overview-gated
	// server-side, so no surface reachable by project-only staff may render a
	// create-ticket link (it would 403). Project detail empty-state and the
	// KB help footer both shipped such a link.
	test('project detail and KB render no create-ticket link for scoped staff', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/projects/7`, 'projectmember');
		await expect(page.locator('a[href*="/tickets/create"]')).toHaveCount(0);
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/kb`, 'projectmember');
		await expect(page.locator('a[href*="/tickets/create"]')).toHaveCount(0);
	});

	test('staff shell nav offers scoped surfaces only — no global dashboard link', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/tickets`, 'projectmember');
		await expect(page.locator('.tc-nav a[href*="/apps/ticketcheck/tickets"]')).not.toHaveCount(0);
		await expect(page.locator('.tc-nav a[href*="/apps/ticketcheck/dashboard"]')).toHaveCount(0);
		await expect(page.locator('.tc-nav a[href*="/apps/ticketcheck/projects"]')).not.toHaveCount(0);
	});
});

test.describe('Persona gate: NC-managed requester (#23)', () => {
	test.use({ storageState: resolveRequesterStorageState() });

	test('portal hides the guest language switcher (locale owned by NC profile)', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/portal`, 'requester');
		await expect(page.locator('#tc-guest-language-select')).toHaveCount(0);
	});

	test('setLanguage endpoint refuses NC-managed users server-side (403)', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/portal`, 'requester');
		const res = await postGuestLanguage(page, 'de');
		expect(res.status).toBe(403);
	});
});

test.describe('Persona gate: contained guest language roster (#23)', () => {
	test.use({ storageState: resolveGuestStorageState() });

	test('rendered language options equal the shipped l10n roster', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/portal`, 'guest');
		const select = page.locator('#tc-guest-language-select');
		await expect(select).toBeVisible();
		const rendered = (await select.locator('option').evaluateAll((els) => els.map((el) => el.value))).sort();
		const shipped = fs.readdirSync(path.join(__dirname, '..', 'l10n'))
			.filter((f) => f.endsWith('.json'))
			.map((f) => f.slice(0, -'.json'.length))
			.sort();
		expect(rendered).toEqual(shipped);
	});

	// Atlas round 6 Lens 5: the stored choice must actually render — the
	// switcher previously persisted to session/identity while every portal
	// page rendered in the instance default (en).
	test('portal renders in the persisted guest language after switching', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/portal`, 'guest');
		try {
			expect((await postGuestLanguage(page, 'fr')).status).toBe(200);
			await gotoAsPersona(page, `${BASE}/apps/ticketcheck/portal`, 'guest');
			await expect(page.locator('#tc-guest-language-select')).toHaveValue('fr');
			await expect(page.getByRole('heading', { name: /Tableau de bord de soutien/i })).toBeVisible(); // i18n: literal fr heading is the assertion — proves the persisted choice renders, not just stores
			const htmlLang = await page.locator('html').getAttribute('lang');
			expect(htmlLang).toMatch(/^fr\b/);
		} finally {
			await postGuestLanguage(page, 'en').catch(() => {});
		}
	});

	test('setLanguage accepts shipped locales and rejects unknown codes', async ({ page }) => {
		await gotoAsPersona(page, `${BASE}/apps/ticketcheck/portal`, 'guest');
		try {
			expect((await postGuestLanguage(page, 'fr')).status).toBe(200);
			expect((await postGuestLanguage(page, 'xx')).status).toBe(400);
		} finally {
			// Restore the disposable guest fixture to en so sibling suites
			// that assume the default locale are not polluted.
			await postGuestLanguage(page, 'en').catch(() => {});
		}
	});
});
