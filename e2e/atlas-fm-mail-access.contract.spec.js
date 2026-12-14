// @ts-check
/**
 * Atlas round 7 — FM-19/20/22/24 persona×config browser contracts.
 * Covers what unit/DOM tests could not: real settings rendering with the
 * master-off disable semantics, real door-off portal behaviour through the
 * middleware stack, real FM-22 picker rendering for a requester, and the
 * FM-20 fieldset visibility split between settings holders and project-only
 * staff. Config toggles are driven through the real settings form (same
 * FPM process space as reads — CLI occ writes cannot invalidate FPM APCu,
 * which made an earlier occ-based probe read a stale door state) and
 * restored in afterAll.
 *
 * RUN WITH `--workers=1` — every leg mutates shared instance config
 * (app-access toggles, intake links). Projects (viewports) run in separate
 * workers by default and will race each other's toggle windows.
 */
const fs = require('fs');
const { execFileSync } = require('child_process');
const { test, expect } = require('@playwright/test');

const APP = '/home/alex/Development/nextcloud-dev/nextcloud/apps/ticketcheck';
const COMPOSE_DIR = '/home/alex/Development/nextcloud-dev/nextcloud';
const agentState = `${APP}/.auth/storage-state.json`;
const requesterState = `${APP}/.auth/requester-storage-state.json`;
const pmState = `${APP}/.auth/projectmember-storage-state.json`;
const emptyState = `${APP}/.auth/requesterempty-storage-state.json`;

/** SQL against the dev stack's MariaDB (test-data plumbing only). */
function mariadb(sql) {
	return execFileSync('docker', [
		'compose', 'exec', '-T', 'mariadb',
		'mariadb', '-u', 'nextcloud', '-pnextcloud_password', 'nextcloud', '-N', '-e', sql,
	], { cwd: COMPOSE_DIR, encoding: 'utf8', timeout: 60_000 });
}

/** Set app-access checkboxes via the real settings form and save. */
async function setAppAccess(page, { door, requireProject }) {
	await page.goto('/apps/ticketcheck/settings/access', { waitUntil: 'domcontentloaded' });
	const doorBox = page.locator('#app-access-helpdesk-customers');
	const reqBox = page.locator('#app-access-requester-require-project');
	await expect(doorBox).toBeVisible({ timeout: 15_000 });
	if (typeof door === 'boolean') {
		door ? await doorBox.check() : await doorBox.uncheck();
	}
	if (typeof requireProject === 'boolean') {
		requireProject ? await reqBox.check() : await reqBox.uncheck();
	}
	const saved = page.waitForResponse(
		(r) => r.url().includes('/settings/app-access') && r.request().method() === 'POST',
		{ timeout: 30_000 },
	);
	await page.locator('#app-access-form button[type="submit"]').first().click();
	const res = await saved;
	expect(res.ok(), `app-access save failed: ${res.status()}`).toBe(true);
}

test.describe.configure({ mode: 'serial' });

test.afterAll(async ({ browser }) => {
	const ctx = await browser.newContext({ storageState: agentState });
	const page = await ctx.newPage();
	await setAppAccess(page, { door: true, requireProject: false }).catch(() => {});
	await ctx.close();
});

test.describe('FM-19 settings email fieldset', () => {
	test.use({ storageState: agentState });

	test('renders 8 per-type rows; master-off disables without unchecking', async ({ page }) => {
		await page.goto('/apps/ticketcheck/settings/email', { waitUntil: 'domcontentloaded' });
		await expect(page.locator('fieldset:has([data-email-global-type])')).toBeVisible({ timeout: 15_000 });

		const rows = page.locator('[data-email-global-type]');
		await expect(rows).toHaveCount(8);

		const master = page.locator('#email-enabled');
		const before = await rows.evaluateAll((els) => els.map((el) => el.checked));
		await master.uncheck();
		const after = await rows.evaluateAll((els) => els.map((el) => ({ checked: el.checked, disabled: el.disabled })));
		expect(after.map((r) => r.checked)).toEqual(before); // never silently unchecked (UX-01)
		expect(after.every((r) => r.disabled)).toBe(true);

		await master.check();
		const restored = await rows.evaluateAll((els) => els.map((el) => el.disabled));
		expect(restored).not.toContain(true);
	});
});

test.describe('FM-22 settings access toggle', () => {
	test.use({ storageState: agentState });

	test('requester_require_project checkbox + help rendered', async ({ page }) => {
		await page.goto('/apps/ticketcheck/settings/access', { waitUntil: 'domcontentloaded' });
		const box = page.locator('#app-access-requester-require-project');
		await expect(box).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('#app-access-requester-require-project-help')).toBeVisible();
	});
});

test.describe('FM-24 portal door', () => {
	test('door off: login 403 unavailable, no OTP form, uniform OTP 202, sessions exempt', async ({ browser }) => {
		const agentCtx = await browser.newContext({ storageState: agentState });
		const agentPage = await agentCtx.newPage();
		const anon = await browser.newContext();
		const page = await anon.newPage();
		try {
			await setAppAccess(agentPage, { door: false });
			const res = await page.goto('/apps/ticketcheck/portal/login', { waitUntil: 'domcontentloaded' });
			expect(res && res.status()).toBe(403);
			await expect(page.locator('#tc-login-email')).toHaveCount(0);
			await expect(page.locator('body')).toContainText(/turned off|ausgeschaltet|abgeschaltet/i);
			// uniform OTP no-op (door-off shape == door-on unknown shape)
			const api = await page.request.post('/apps/ticketcheck/portal/auth/otp', {
				form: { email: 'door-probe@example.org' },
			});
			expect(api.status()).toBe(202);
			// sessions exemption: not door-403 (may redirect to login)
			const sess = await page.goto('/apps/ticketcheck/portal/sessions', { waitUntil: 'domcontentloaded' });
			expect(sess && sess.status()).not.toBe(403);
		} finally {
			await setAppAccess(agentPage, { door: true });
		}
		await anon.close();
		await agentCtx.close();
	});

	test('door on: login 200 portal page without the door-off message', async ({ browser }) => {
		// Anon context: a staff session would be redirected to the staff index
		// (AC-24.6). On this instance overwritehost is a LAN IP, so the
		// door-on page is the pre-existing E-19 HTTPS-required variant — the
		// door invariant is 200 + no door-off copy, not a specific form.
		const anon = await browser.newContext();
		const page = await anon.newPage();
		const res = await page.goto('/apps/ticketcheck/portal/login', { waitUntil: 'domcontentloaded' });
		expect(res && res.status()).toBe(200);
		await expect(page.locator('.tc-portal-auth')).toBeVisible({ timeout: 15_000 });
		const bodyText = await page.locator('body').innerText();
		expect(bodyText).not.toMatch(/turned off/i);
		await anon.close();
	});
});

test.describe('FM-22 requester portal create', () => {
	test('toggle on: no general-request control; direct POST without project → 400', async ({ browser }) => {
		const agentCtx = await browser.newContext({ storageState: agentState });
		const agentPage = await agentCtx.newPage();
		const reqCtx = await browser.newContext({ storageState: requesterState });
		const page = await reqCtx.newPage();
		try {
			await setAppAccess(agentPage, { requireProject: true });
			await page.goto('/apps/ticketcheck/portal/tickets/create', { waitUntil: 'domcontentloaded' });
			// Invariant: no general-request control in EITHER picker branch —
			// no #portal-project-general radio, and no "general" option in the
			// project select (its empty placeholder reads "Select a project").
			await expect.poll(async () => {
				const general = await page.evaluate(() => {
					const radio = document.querySelector('#portal-project-general') !== null;
					const opt = [...document.querySelectorAll('.portal-project-select option')]
						.some((o) => /general/i.test(o.textContent || ''));
					return radio || opt;
				}).catch(() => true);
				const form = await page.locator('#create-ticket-form').isVisible().catch(() => false);
				const blocked = await page.locator('#portal-create-blocked-title').isVisible().catch(() => false);
				return { general, ready: (form || blocked) && !general };
			}, { timeout: 20_000 }).toMatchObject({ ready: true });

			// Direct POST with the session CSRF token (the app 412s tokenless
			// session POSTs — correct guard; the browser form always sends it).
			const token = await page.evaluate(() => document.head.getAttribute('data-requesttoken'));
			const res = await page.request.post('/apps/ticketcheck/portal/tickets', {
				form: { title: 'atlas fm22 probe', description: 'probe body' },
				headers: { requesttoken: token },
			});
			expect(res.status()).toBe(400);
			expect(await res.text()).toContain('project');
		} finally {
			await setAppAccess(agentPage, { requireProject: false });
		}
		await reqCtx.close();
		await agentCtx.close();
	});

	// AC-22.4 live leg (closes farm cell `personamatrixhole-mail-and-access-controls`):
	// zero-submittable is manufactured for the duration of this leg by
	// unlinking `helpdesk_requesters` from the group-intake projects in
	// oc_hd_proj_req_groups; every deleted row is re-inserted with its exact
	// original values in `finally` (byte-identical restore). e2e_requesterempty
	// carries no other grants, so its submittable set is then empty and the
	// requester blocked card (never the guest keys) must render.
	test('toggle on + zero submittable projects: requester blocked card, direct POST 400', async ({ browser }) => {
		const rows = mariadb(
			`SELECT CONCAT_WS('|', id, project_id, group_id, added_at, added_by) FROM oc_hd_proj_req_groups WHERE group_id='helpdesk_requesters' ORDER BY id`,
		).split('\n').map((l) => l.trim()).filter(Boolean);
		test.skip(rows.length === 0, 'no helpdesk_requesters intake links on this instance');
		test.skip(!fs.existsSync(emptyState), 'e2e_requesterempty storage state missing');

		const agentCtx = await browser.newContext({ storageState: agentState });
		const agentPage = await agentCtx.newPage();
		const reqCtx = await browser.newContext({ storageState: emptyState });
		const page = await reqCtx.newPage();
		let unlinked = false;
		try {
			await setAppAccess(agentPage, { requireProject: true });
			mariadb(`DELETE FROM oc_hd_proj_req_groups WHERE group_id='helpdesk_requesters'`);
			unlinked = true;

			const res = await page.goto('/apps/ticketcheck/portal/tickets/create', { waitUntil: 'domcontentloaded' });
			expect(res && res.status()).toBeLessThan(400);
			const title = page.locator('#portal-create-blocked-title');
			await expect(title).toBeVisible({ timeout: 15_000 });
			// Requester copy, never the guest-only keys (AC-22.4).
			await expect(title).toHaveText(/No project available/i);
			await expect(page.locator('.portal-create__actions--blocked')).toBeVisible();
			// No submit control and no general-request affordance anywhere.
			await expect(page.locator('#create-ticket-form')).toHaveCount(0);
			await expect(page.locator('button[type="submit"]')).toHaveCount(0);
			await expect(page.locator('#portal-project-general')).toHaveCount(0);

			const token = await page.evaluate(() => document.head.getAttribute('data-requesttoken'));
			const post = await page.request.post('/apps/ticketcheck/portal/tickets', {
				form: { title: 'atlas fm22 zero-submittable probe', description: 'probe body' },
				headers: { requesttoken: token },
			});
			expect(post.status()).toBe(400);
			expect(await post.text()).toContain('project');
		} finally {
			if (unlinked) {
				for (const row of rows) {
					const [id, projectId, groupId, addedAt, addedBy] = row.split('|');
					mariadb(
						`INSERT INTO oc_hd_proj_req_groups (id, project_id, group_id, added_at, added_by) VALUES (${id}, ${projectId}, '${groupId}', '${addedAt}', '${addedBy}')`,
					);
				}
			}
			await setAppAccess(agentPage, { requireProject: false });
		}
		await reqCtx.close();
		await agentCtx.close();
	});
});

test.describe('Issue #21 timecapture_enabled OFF render', () => {
	test('toggle off: ticket detail renders without the time-capture panel', async ({ browser }) => {
		const ctx = await browser.newContext({ storageState: agentState });
		const page = await ctx.newPage();
		try {
			await page.goto('/apps/ticketcheck/tickets', { waitUntil: 'domcontentloaded' });
			const href = await page.evaluate(() => {
				const hit = [...document.querySelectorAll('a[href]')]
					.map((a) => a.getAttribute('href'))
					.find((h) => h && /\/tickets\/\d+/.test(h) && !/\/(create|edit|kanban)/.test(h));
				return hit || null;
			});
			test.skip(!href, 'no ticket detail link on staff list');

			await page.goto('/apps/ticketcheck/settings/time-capture', { waitUntil: 'domcontentloaded' });
			const box = page.locator('#tc-setting-capture-enabled');
			await expect(box).toBeVisible({ timeout: 15_000 });
			const saved = () => page.waitForResponse(
				(r) => r.url().includes('/settings/time-capture') && r.request().method() === 'POST',
				{ timeout: 30_000 },
			);
			await box.uncheck();
			const off = saved();
			await page.locator('#time-capture-settings-form button[type="submit"]').click();
			expect((await off).ok()).toBe(true);

			const res = await page.goto(href, { waitUntil: 'domcontentloaded' });
			expect(res && res.status()).toBeLessThan(400);
			// The OFF render is the cell issue #21 broke: the panel must be
			// absent from the DOM, not merely hidden or read-only.
			await expect(page.locator('#tc-time-capture')).toHaveCount(0);

			await page.goto('/apps/ticketcheck/settings/time-capture', { waitUntil: 'domcontentloaded' });
			const restore = saved();
			await page.locator('#tc-setting-capture-enabled').check();
			await page.locator('#time-capture-settings-form button[type="submit"]').click();
			expect((await restore).ok()).toBe(true);
		} finally {
			// Belt-and-braces restore: if the in-test restore was skipped (fail
			// before it ran), leave the feature ON for sibling suites.
			await page.goto('/apps/ticketcheck/settings/time-capture', { waitUntil: 'domcontentloaded' }).catch(() => {});
			const b = page.locator('#tc-setting-capture-enabled');
			if (await b.count() && !(await b.isChecked())) {
				const s = page.waitForResponse(
					(r) => r.url().includes('/settings/time-capture') && r.request().method() === 'POST',
					{ timeout: 30_000 },
				);
				await b.check();
				await page.locator('#time-capture-settings-form button[type="submit"]').click();
				await s.catch(() => {});
			}
		}
		await ctx.close();
	});
});

test.describe('FM-20 project form fieldset visibility', () => {
	test('settings holder sees mailbox fieldset with exactly the 3 delivery modes', async ({ browser }) => {
		const ctx = await browser.newContext({ storageState: agentState });
		const page = await ctx.newPage();
		await page.goto('/apps/ticketcheck/projects/7/edit', { waitUntil: 'domcontentloaded' });
		const select = page.locator('select[name="notification_delivery"]');
		await expect(select).toBeVisible({ timeout: 15_000 });
		const values = await select.locator('option').evaluateAll((els) => els.map((el) => el.value));
		expect(values).toEqual(['none', 'only', 'plus_members']);
		await expect(page.locator('input[name="notification_email"]')).toBeVisible();
		await ctx.close();
	});

	test('project-only staff never sees the fieldset', async ({ browser }) => {
		const ctx = await browser.newContext({ storageState: pmState });
		const page = await ctx.newPage();
		await page.goto('/apps/ticketcheck/projects/7/edit', { waitUntil: 'domcontentloaded' });
		await expect(page.locator('select[name="notification_delivery"]')).toHaveCount(0);
		await ctx.close();
	});
});
