'use strict';

/**
 * Agent-rights live cells — agent-rights-and-portal-consistency spec (#25–#32).
 *
 * FM-31 (NN-04): /portal "Your tickets" must be the actor's own
 * requester-scope list for every NC-managed actor — a staff-scope user with
 * zero own tickets sees the empty state, never the team queue of projects
 * they staff. The project-staff persona is intentionally a controlled NC
 * fixture user: specs never file tickets as that user, so "zero own tickets"
 * stays meaningful.
 *
 * FM-32 (AC-32.1/32.5/32.7): the same persona, as project Agent, gets real
 * work rights on tickets in a project where the test itself grants Agent —
 * internal notes visible + writable, edit/status controls rendered and
 * honoured — and uniform denial on a foreign project's ticket.
 *
 * Fixture rule: project/ticket/comment rows are disposable product-API
 * fixtures created in beforeAll and cascade-deleted in afterAll. Never
 * reintroduce semantic row ids such as project 7/ticket 841 here; lived-in
 * dev databases may not have them.
 */

const fs = require('fs');
const path = require('path');
const { test, expect } = require('@playwright/test');
const { resolveGuestStorageState, resolveProjectMemberStorageState, resolveRequesterStorageState, resolveStorageStateFor } = require('./helpers/guest-storage');
const { apiCall, createProjectFixture, deleteProjectFixture } = require('./helpers/durable-fixtures');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
const APP = `${BASE}/apps/ticketcheck`;
const APP_HOME = `${BASE}/index.php/apps/ticketcheck/guests`;

let liveFixture = null;

function fixture() {
	if (!liveFixture) {
		throw new Error('agent-rights disposable fixture was not initialised');
	}
	return liveFixture;
}

function staffStorageStatePath() {
	return process.env.E2E_STORAGE_STATE
		? path.resolve(process.env.E2E_STORAGE_STATE)
		: path.join(__dirname, '..', '.auth', 'storage-state.json');
}

async function openStaffPage(browser) {
	const state = staffStorageStatePath();
	expect(fs.existsSync(state), `staff storage state missing: ${state}`).toBeTruthy();
	const context = await browser.newContext({ storageState: state });
	const page = await context.newPage();
	await page.goto(APP_HOME, { waitUntil: 'domcontentloaded' });
	return { context, page };
}

async function cleanupFixtureProjects(browser) {
	if (!liveFixture) {
		return;
	}
	const staff = await openStaffPage(browser);
	const failures = [];
	try {
		for (const projectId of [liveFixture.ownProjectId, liveFixture.foreignProjectId]) {
			if (!projectId) {
				continue;
			}
			try {
				await deleteProjectFixture(staff.page, projectId);
			} catch (error) {
				failures.push(`${projectId}: ${error.message || error}`);
			}
		}
	} finally {
		await staff.context.close();
	}
	expect(failures, `fixture project cleanup failures: ${failures.join('; ')}`).toEqual([]);
}

test.beforeAll(async ({ browser }, testInfo) => {
	const staff = await openStaffPage(browser);
	const createdProjects = [];
	try {
		const ownProject = await createProjectFixture(staff.page, 'fm31fm32-own', testInfo);
		createdProjects.push(ownProject.id);
		const foreignProject = await createProjectFixture(staff.page, 'fm31fm32-foreign', testInfo);
		createdProjects.push(foreignProject.id);

		const pmUser = process.env.E2E_PROJECTMEMBER_USER || 'tc_projectmember_e2e';
		const grant = await apiCall(staff.page, 'post', `/apps/ticketcheck/api/projects/${ownProject.id}/members`, {
			user_id: pmUser,
			role: 'Agent',
		});
		expect(grant.ok, `project-member fixture grant failed: ${grant.message}`).toBeTruthy();

		const ownTitle = `FM32 own ${Date.now()}`;
		const ownCreate = await apiCall(staff.page, 'post', '/apps/ticketcheck/tickets', {
			title: ownTitle,
			description: 'Disposable FM-32 own-project fixture',
			project_id: ownProject.id,
		});
		expect(ownCreate.ok, `own fixture ticket create failed: ${ownCreate.message}`).toBeTruthy();
		const ownTicketId = Number(ownCreate.data.ticket && ownCreate.data.ticket.id);
		expect(ownTicketId).toBeGreaterThan(0);

		const note = await apiCall(staff.page, 'post', `/apps/ticketcheck/tickets/${ownTicketId}/comments`, {
			content: `FM-32 internal fixture note ${Date.now()}`,
			is_internal: true,
		});
		expect(note.ok, `internal fixture note create failed: ${note.message}`).toBeTruthy();

		const foreignTitle = `FM32 foreign ${Date.now()}`;
		const foreignCreate = await apiCall(staff.page, 'post', '/apps/ticketcheck/tickets', {
			title: foreignTitle,
			description: 'Disposable FM-32 foreign-project fixture',
			project_id: foreignProject.id,
		});
		expect(foreignCreate.ok, `foreign fixture ticket create failed: ${foreignCreate.message}`).toBeTruthy();
		const foreignTicketId = Number(foreignCreate.data.ticket && foreignCreate.data.ticket.id);
		expect(foreignTicketId).toBeGreaterThan(0);

		let dualRoleOwnTicketId = 0;
		let dualRoleOwnTitle = '';
		if (process.env.E2E_DUALROLE_USER && process.env.E2E_DUALROLE_PASSWORD) {
			const dualCtx = await browser.newContext({ storageState: resolveStorageStateFor('dualrole') });
			try {
				const dualPage = await dualCtx.newPage();
				await dualPage.goto(APP_HOME, { waitUntil: 'domcontentloaded' });
				dualRoleOwnTitle = `FM31 dual-role own ${Date.now()}`;
				const dualCreate = await apiCall(dualPage, 'post', '/apps/ticketcheck/tickets', {
					title: dualRoleOwnTitle,
					description: 'Disposable FM-31 dual-role own-request fixture',
					project_id: foreignProject.id,
				});
				expect(dualCreate.ok, `dual-role own fixture ticket create failed: ${dualCreate.message}`).toBeTruthy();
				dualRoleOwnTicketId = Number(dualCreate.data.ticket && dualCreate.data.ticket.id);
				expect(dualRoleOwnTicketId).toBeGreaterThan(0);
			} finally {
				await dualCtx.close();
			}
		}

		liveFixture = {
			ownProjectId: ownProject.id,
			foreignProjectId: foreignProject.id,
			ownTicketId,
			foreignTicketId,
			ownTitle,
			foreignTitle,
			dualRoleOwnTicketId,
			dualRoleOwnTitle,
		};
	} catch (error) {
		for (const projectId of createdProjects.reverse()) {
			try {
				await deleteProjectFixture(staff.page, projectId);
			} catch {
				// Preserve the original setup failure; afterAll still gets a chance
				// at any fixture ids that were published into liveFixture.
			}
		}
		throw error;
	} finally {
		await staff.context.close();
	}
});

test.afterAll(async ({ browser }) => {
	await cleanupFixtureProjects(browser);
});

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
		// NN-04: pre-fix this user saw other people's staffed-project tickets
		// here. Now: own scope → empty for the controlled zero-own-tickets user.
		await expect(page.locator('.helpdesk-empty')).toBeVisible({ timeout: 15_000 });
		const foreignTicketLinks = await page.evaluate(() =>
			[...document.querySelectorAll('a[href]')]
				.map((a) => a.getAttribute('href'))
				.filter((h) => /\/portal\/tickets\/\d+/.test(h)),
		);
		expect(foreignTicketLinks).toEqual([]);
	});

	test('dual-role portal list shows own cross-project request and hides the staffed team queue', async ({ browser }) => {
		test.skip(!fixture().dualRoleOwnTicketId, 'No E2E_DUALROLE_* fixture — skipped.');
		const context = await browser.newContext({ storageState: resolveStorageStateFor('dualrole') });
		try {
			const page = await context.newPage();
			const res = await page.goto(`${APP}/portal`, { waitUntil: 'domcontentloaded' });
			expect(res.status()).toBeLessThan(400);
			// Positive leg: created_by survives even when the request sits in a
			// different project. Negative leg: the two admin-created team-queue
			// tickets in the same disposable fixture universe are not relabelled
			// as the actor's own requests.
			await expect(page.locator('body')).toContainText(fixture().dualRoleOwnTitle, { timeout: 15_000 });
			const body = await page.locator('body').innerText();
			expect(body).not.toContain(fixture().ownTitle);
			expect(body).not.toContain(fixture().foreignTitle);
		} finally {
			await context.close();
		}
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
		const res = await gotoAsProjectMember(page, `${APP}/tickets/${fixture().ownTicketId}`);
		expect(res.status()).toBe(200);
		// AC-32.5 / canViewInternal: the disposable fixture carries a private note.
		await expect(page.locator('.ticket-detail-comment-item--internal').first()).toBeVisible({ timeout: 15_000 });
		// AC-32.7 / canCreateInternal: the flag renders (absence asserted, not eyeballed).
		await expect(page.locator('#is-internal')).toBeVisible();
	});

	test('edit + status controls render and a status mutation persists', async ({ page }) => {
		const id = fixture().ownTicketId;
		const res = await gotoAsProjectMember(page, `${APP}/tickets/${id}`);
		expect(res.status()).toBe(200);
		// canEdit: edit link + assign/status quick controls render.
		await expect(page.locator(`a[href*="/tickets/${id}/edit"]`).first()).toBeVisible({ timeout: 15_000 });

		const putStatus = (status) => page.evaluate(async ({ id: ticketId, status: s }) => {
			const token = (window.OC && OC.requestToken) || document.head.getAttribute('data-requesttoken');
			const r = await fetch(`/apps/ticketcheck/tickets/${ticketId}/status`, {
				method: 'PUT',
				headers: { 'Content-Type': 'application/json', requesttoken: token },
				body: JSON.stringify({ status: s }),
			});
			return r.status;
		}, { id, status });

		const put = await expect.poll(() => putStatus('in_progress'), { timeout: 15_000 }).toBeLessThan(300)
			.then(() => true, () => false);
		try {
			expect(put).toBe(true);
			// Durable postcondition: re-read the ticket through the JSON API rather
			// than trusting the mutation response.
			const readback = await apiCall(page, 'get', `/apps/ticketcheck/api/tickets/${id}`);
			expect(readback.ok, `status readback failed: ${readback.message}`).toBeTruthy();
			expect(readback.data.status).toBe('in_progress');
		} finally {
			await expect.poll(() => putStatus('new'), { timeout: 15_000 }).toBeLessThan(300);
		}
	});

	test('foreign-project ticket is denied uniformly (view + mutate)', async ({ page }) => {
		const id = fixture().foreignTicketId;
		const res = await gotoAsProjectMember(page, `${APP}/tickets/${id}`);
		expect(res.status()).toBeGreaterThanOrEqual(400);
		expect(res.status()).toBeLessThan(500);

		const mutate = await page.evaluate(async (ticketId) => {
			const token = (window.OC && OC.requestToken) || (document.head && document.head.getAttribute('data-requesttoken')) || '';
			const r = await fetch(`/apps/ticketcheck/tickets/${ticketId}/status`, {
				method: 'PUT',
				headers: { 'Content-Type': 'application/json', requesttoken: token },
				body: JSON.stringify({ status: 'new' }),
			});
			return r.status;
		}, id);
		expect([401, 403, 404]).toContain(mutate);
	});
});
