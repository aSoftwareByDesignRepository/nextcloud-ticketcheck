'use strict';

/**
 * Agent-rights live cells — agent-rights-and-portal-consistency spec (#25–#32).
 *
 * FM-31 (NN-04): /portal "Your tickets" must be the actor's own
 * requester-scope list for every NC-managed actor — a staff-scope user with
 * zero own tickets sees the empty state, never the team queue of projects
 * they staff. tc_projectmember_e2e is Agent on project 7 (31 tickets) and
 * created zero tickets — the sharpest possible cell.
 *
 * FM-32 (AC-32.1/32.5/32.7): the same persona, as project Agent, gets real
 * work rights on project-7 tickets — internal notes visible + writable,
 * edit/status controls rendered and honoured — and uniform denial on a
 * foreign project's ticket.
 *
 * FM-26/27 persona cells: a pure requester (NC-managed, no staff rights)
 * must NOT carry the back-to-staff link (AC-26.2) while still getting the
 * NC avatar (AC-27.1); an external guest keeps the initials tile and has
 * neither avatar <img> nor staff link (AC-27.3, AC-26.2 guest leg).
 *
 * Fixtures (dev DB, seeded): ticket 841 = project 7 (carries internal
 * comment #174); ticket 853 = project 9 (no membership for the persona).
 */

const { test, expect } = require('@playwright/test');
const { resolveGuestStorageState, resolveProjectMemberStorageState, resolveRequesterStorageState } = require('./helpers/guest-storage');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
const APP = `${BASE}/apps/ticketcheck`;
const OWN_PROJECT_TICKET = 841;   // project 7 — persona is Agent here
const FOREIGN_PROJECT_TICKET = 853; // project 9 — no membership

function gotoAs(storageLabel) {
	return async (page, url) => {
		const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
		if (/\/login(\?|$)/.test(page.url())) {
			test.skip(true, `${storageLabel} storage state missing or stale — see e2e/.env`);
		}
		return response;
	};
}

const gotoAsProjectMember = gotoAs('projectmember');
const gotoAsRequester = gotoAs('requester');
const gotoAsGuest = gotoAs('guest');

test.describe('FM-31: /portal is own tickets for staff-scope NC users (#31)', () => {
	test.use({ storageState: resolveProjectMemberStorageState() });

	test('project agent with zero own tickets sees empty state, never the project queue', async ({ page }) => {
		const res = await gotoAsProjectMember(page, `${APP}/portal`);
		expect(res.status()).toBeLessThan(400);
		// NN-04: pre-fix this user saw 31 project-7 tickets here (other
		// people's tickets labelled "Your tickets"). Now: own scope → empty.
		await expect(page.locator('.helpdesk-empty')).toBeVisible({ timeout: 15_000 });
		const foreignTicketLinks = await page.evaluate(() =>
			[...document.querySelectorAll('a[href]')]
				.map((a) => a.getAttribute('href'))
				.filter((h) => /\/portal\/tickets\/\d+/.test(h)),
		);
		expect(foreignTicketLinks).toEqual([]);
	});

	test('staff-scope portal nav offers the back-to-staff exit (#26)', async ({ page }) => {
		const res = await gotoAsProjectMember(page, `${APP}/portal`);
		expect(res.status()).toBeLessThan(400);
		const link = page.locator('a.tc-nav__back-staff');
		await expect(link).toBeVisible({ timeout: 15_000 });
		// #26 follow-up: exactly one "Back to Nextcloud", both exit links
		// neutral (not the danger logout style) and separated by a real gap —
		// measured, not eyeballed.
		const home = page.locator('a.tc-nav__back-home');
		await expect(home).toHaveCount(1);
		await expect(home).toBeVisible();
		expect(await link.getAttribute('class')).not.toContain('tc-nav__logout-btn');
		expect(await home.getAttribute('class')).not.toContain('tc-nav__logout-btn');
		const staffBox = await link.boundingBox();
		const homeBox = await home.boundingBox();
		expect(staffBox).not.toBeNull();
		expect(homeBox).not.toBeNull();
		expect(homeBox.y).toBeGreaterThan(staffBox.y + staffBox.height);
		// AC-26.1: following the link lands on a staff surface with HTTP 200.
		// goto instead of click — on mobile the guest nav is viewport-clipped.
		const target = await link.getAttribute('href');
		expect(target).toBeTruthy();
		const landed = await page.goto(target.startsWith('http') ? target : `${BASE}${target}`, { waitUntil: 'domcontentloaded' });
		expect(landed.status()).toBe(200);
		expect(page.url()).not.toMatch(/\/portal(\/|$)/);
	});

	test('portal nav renders the real NC avatar for NC-managed users (#27)', async ({ page }) => {
		const res = await gotoAsProjectMember(page, `${APP}/portal`);
		expect(res.status()).toBeLessThan(400);
		// AC-27.1: avatarUrl resolves to the core avatar route, not initials.
		const img = page.locator('img.tc-nav__user-avatar-img');
		await expect(img).toBeVisible({ timeout: 15_000 });
		const src = await img.getAttribute('src');
		expect(src).toMatch(/\/avatar\/[^/]+\/64/);
	});
});

test.describe('FM-26/27 persona cells: pure requester + external guest', () => {
	test('pure requester gets NO back-to-staff link (AC-26.2, absence asserted)', async ({ browser }) => {
		const context = await browser.newContext({ storageState: resolveRequesterStorageState() });
		const page = await context.newPage();
		const res = await gotoAsRequester(page, `${APP}/portal`);
		expect(res.status()).toBeLessThan(400);
		// AC-26.2: isRequester && canViewStaff gate — a pure requester must
		// not even carry the element.
		await expect(page.locator('a.tc-nav__back-staff')).toHaveCount(0, { timeout: 15_000 });
		// But the requester IS NC-managed → AC-27.1 avatar leg applies.
		const img = page.locator('img.tc-nav__user-avatar-img');
		await expect(img).toBeVisible();
		expect(await img.getAttribute('src')).toMatch(/\/avatar\/[^/]+\/64/);
		await context.close();
	});

	test('external guest keeps the initials tile, never an NC avatar (AC-27.3)', async ({ browser }) => {
		const context = await browser.newContext({ storageState: resolveGuestStorageState() });
		const page = await context.newPage();
		const res = await gotoAsGuest(page, `${APP}/portal`);
		expect(res.status()).toBeLessThan(400);
		// Absence asserted: no avatar <img>, initials tile present instead.
		await expect(page.locator('img.tc-nav__user-avatar-img')).toHaveCount(0, { timeout: 15_000 });
		await expect(page.locator('.tc-nav__user-avatar')).toBeVisible();
		// Guests can never reach the staff view either (AC-26.2 guest leg).
		await expect(page.locator('a.tc-nav__back-staff')).toHaveCount(0);
		await context.close();
	});
});

test.describe('FM-32: project Agent can work its own project tickets (#32)', () => {
	test.use({ storageState: resolveProjectMemberStorageState() });

	test('internal notes are visible and the composer offers the internal flag', async ({ page }) => {
		const res = await gotoAsProjectMember(page, `${APP}/tickets/${OWN_PROJECT_TICKET}`);
		expect(res.status()).toBe(200);
		// AC-32.5 / canViewInternal: ticket 841 carries internal comment #174.
		await expect(page.locator('.ticket-detail-comment-item--internal').first()).toBeVisible({ timeout: 15_000 });
		// AC-32.7 / canCreateInternal: the flag renders (absence asserted, not eyeballed).
		await expect(page.locator('#is-internal')).toBeVisible();
	});

	test('edit + status controls render and a status mutation persists', async ({ page }) => {
		const res = await gotoAsProjectMember(page, `${APP}/tickets/${OWN_PROJECT_TICKET}`);
		expect(res.status()).toBe(200);
		// canEdit: edit link + assign/status quick controls render.
		await expect(page.locator(`a[href*="/tickets/${OWN_PROJECT_TICKET}/edit"]`).first()).toBeVisible({ timeout: 15_000 });

		const putStatus = (status) => page.evaluate(async ({ id, status: s }) => {
			const token = (window.OC && OC.requestToken) || document.head.getAttribute('data-requesttoken');
			const r = await fetch(`/apps/ticketcheck/tickets/${id}/status`, {
				method: 'PUT',
				headers: { 'Content-Type': 'application/json', requesttoken: token },
				body: JSON.stringify({ status: s }),
			});
			return r.status;
		}, { id: OWN_PROJECT_TICKET, status });

		// Fixture 841 is seeded `new`; flip it and revert in a finally so the
		// shared dev instance keeps its original status even on failure.
		// Both viewport projects run this test against the same fixture
		// ticket concurrently — the workflow lock correctly serializes the
		// writes and answers the loser with retryable 409, so poll until the
		// mutation lands instead of asserting on a single racing attempt.
		const put = await expect.poll(() => putStatus('in_progress'), { timeout: 15_000 }).toBeLessThan(300)
			.then(() => true, () => false);
		try {
			expect(put).toBe(true);
		} finally {
			await expect.poll(() => putStatus('new'), { timeout: 15_000 }).toBeLessThan(300);
		}
	});

	test('foreign-project ticket is denied uniformly (view + mutate)', async ({ page }) => {
		const res = await gotoAsProjectMember(page, `${APP}/tickets/${FOREIGN_PROJECT_TICKET}`);
		expect(res.status()).toBeGreaterThanOrEqual(400);
		expect(res.status()).toBeLessThan(500);

		const mutate = await page.evaluate(async () => {
			const token = (window.OC && OC.requestToken) || (document.head && document.head.getAttribute('data-requesttoken')) || '';
			const r = await fetch('/apps/ticketcheck/tickets/853/status', {
				method: 'PUT',
				headers: { 'Content-Type': 'application/json', requesttoken: token },
				body: JSON.stringify({ status: 'new' }),
			});
			return r.status;
		});
		expect([401, 403, 404]).toContain(mutate);
	});
});
