// @ts-check
/**
 * Atlas round 7 — FM-19/20/22/24 persona×config browser contracts.
 * Covers what unit/DOM tests could not: real settings rendering with the
 * master-off disable semantics, real door-off portal behaviour through the
 * middleware stack, real FM-22 picker rendering for a requester, and the
 * FM-20 fieldset visibility split between settings holders and project-only
 * staff. Config toggles are driven through the real settings form, checked
 * against MariaDB as the durable write postcondition, and restored in afterAll.
 *
 * This whole file is registered in STATEFUL_SPECS: every leg mutates or
 * depends on shared instance config/intake links, so it runs once after the
 * parallel viewport pool instead of racing sibling guest/portal tests.
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('node:child_process');
const { test, expect } = require('@playwright/test');
const { db, dbRows } = require('./helpers/db');
const { apiCall, createProjectFixture, deleteProjectFixture } = require('./helpers/durable-fixtures');

const APP = '/home/alex/Development/nextcloud-dev/nextcloud/apps/ticketcheck';
const agentState = `${APP}/.auth/storage-state.json`;
const requesterState = `${APP}/.auth/requester-storage-state.json`;
const pmState = `${APP}/.auth/projectmember-storage-state.json`;
const zeroSubmittableRequesterState = `${APP}/.auth/requester2-storage-state.json`;

/** Explicitly session-less context: Playwright merges the project's default staff storageState into browser.newContext() when omitted. */
function newAnonymousContext(browser) {
	return browser.newContext({ storageState: { cookies: [], origins: [] } });
}

/** SQL against the dev stack's MariaDB (test-data plumbing only). */
function mariadb(sql) {
	return db(sql);
}

const COMPOSE_DIR = path.resolve(APP, '..', '..');
const APP_ACCESS_CONFIG_KEYS = [
	'app_access_helpdesk_admins',
	'app_access_helpdesk_agents',
	'app_access_helpdesk_customers',
	'app_access_helpdesk_requesters',
	'app_access_requester_groups',
	'app_access_requester_all_users',
	'app_access_requester_project_access',
	'app_access_requester_require_project',
	'app_access_extra_groups',
	'access_restriction_enabled',
	'access_allowed_user_ids',
	'app_admin_user_ids',
];
const TIMECAPTURE_CONFIG_KEYS = [
	'timecapture_enabled',
	'timecapture_projectcheck_enabled',
	'timecapture_require_project',
];

function dcExec(args) {
	return execFileSync('docker', ['compose', 'exec', '-T', ...args], {
		cwd: COMPOSE_DIR,
		encoding: 'utf8',
		timeout: 60_000,
	});
}

/**
 * Drop per-web-process appconfig snapshots after a config mutation. Web writes
 * update the writer process, but sibling Apache children may already hold a
 * whole-table snapshot; polling otherwise turns the test into a process lottery.
 */
function gracefulWebConfig() {
	dcExec(['nextcloud', 'apache2ctl', '-k', 'graceful']);
}

/** Exact row snapshot (existence + value bytes + type/lazy) for fixed keys. */
function snapshotAppConfig(keys) {
	const keyList = keys.map((k) => `'${k}'`).join(',');
	const rows = dbRows(
		`SELECT configkey, HEX(configvalue), type, lazy FROM oc_appconfig WHERE appid='ticketcheck' AND configkey IN (${keyList}) ORDER BY configkey`,
	);
	const snapshot = {};
	for (const [key, hex, type, lazy] of rows) {
		snapshot[key] = {
			hex: hex === 'NULL' ? null : hex,
			type: Number(type),
			lazy: Number(lazy),
		};
	}
	return snapshot;
}

/** Restore the exact rows captured by snapshotAppConfig, including absent keys. */
function restoreAppConfig(keys, snapshot) {
	for (const key of keys) {
		const row = snapshot[key];
		if (!row) {
			mariadb(`DELETE FROM oc_appconfig WHERE appid='ticketcheck' AND configkey='${key}'`);
			continue;
		}
		const valueSql = row.hex === null ? 'NULL' : `UNHEX('${row.hex}')`;
		mariadb(
			`INSERT INTO oc_appconfig (appid, configkey, configvalue, type, lazy) VALUES ('ticketcheck', '${key}', ${valueSql}, ${row.type}, ${row.lazy}) `
			+ `ON DUPLICATE KEY UPDATE configvalue=${valueSql}, type=${row.type}, lazy=${row.lazy}`,
		);
	}
}


let initialAppAccess = null;

/**
 * Set app-access checkboxes via the real settings form and save. Returns the
 * exact checkbox state observed before the mutation so callers can restore
 * that state — never a hardcoded “usual” baseline.
 */
async function setAppAccess(page, { door, requireProject, configSnapshot = null }) {
	await page.goto('/apps/ticketcheck/settings/access', { waitUntil: 'domcontentloaded' });
	const doorBox = page.locator('#app-access-helpdesk-customers');
	const reqBox = page.locator('#app-access-requester-require-project');
	await expect(doorBox).toBeVisible({ timeout: 15_000 });
	const before = {
		door: await doorBox.isChecked(),
		requireProject: await reqBox.isChecked(),
		configSnapshot: snapshotAppConfig(APP_ACCESS_CONFIG_KEYS),
	};
	if (!initialAppAccess) {
		initialAppAccess = { ...before };
	}
	if (typeof door === 'boolean') {
		door ? await doorBox.check() : await doorBox.uncheck();
		expect(await doorBox.isChecked(), 'door checkbox did not reach requested state before submit').toBe(door);
	}
	if (typeof requireProject === 'boolean') {
		requireProject ? await reqBox.check() : await reqBox.uncheck();
		expect(await reqBox.isChecked(), 'require-project checkbox did not reach requested state before submit').toBe(requireProject);
	}
	const saved = page.waitForResponse(
		(r) => r.url().includes('/settings/app-access') && r.request().method() === 'POST',
		{ timeout: 30_000 },
	);
	await page.locator('#app-access-form button[type="submit"]').first().click();
	const res = await saved;
	expect(res.ok(), `app-access save failed: ${res.status()}`).toBe(true);
	const body = await res.json().catch(() => ({}));
	const savedValues = body.saved_values || {};
	const assertDurableAppValue = (key, expected, label) => {
		expect(savedValues[label], `server response did not persist ${label}=${expected}: ${JSON.stringify(body)}`).toBe(expected);
		const dbValue = mariadb(
			`SELECT configvalue FROM oc_appconfig WHERE appid='ticketcheck' AND configkey='${key}'`,
		).trim();
		expect(dbValue, `MariaDB did not persist ${key}=${expected}`).toBe(expected);
	};
	if (typeof door === 'boolean') {
		assertDurableAppValue('app_access_helpdesk_customers', door ? 'yes' : 'no', 'allow_helpdesk_customers');
	}
	if (typeof requireProject === 'boolean') {
		assertDurableAppValue('app_access_requester_require_project', requireProject ? 'yes' : 'no', 'requester_require_project');
	}
	if (configSnapshot) {
		try {
			restoreAppConfig(APP_ACCESS_CONFIG_KEYS, configSnapshot);
		} finally {
			gracefulWebConfig();
		}
	} else {
		gracefulWebConfig();
	}
	return before;
}

/** Navigate until the portal login status reflects the just-saved config. */
async function expectPortalLoginStatus(page, expectedStatus) {
	const deadline = Date.now() + 15_000;
	let last = { status: 0, url: '', dbDoor: '', offCopy: false, otpForm: false };
	while (Date.now() < deadline) {
		const res = await page.goto('/apps/ticketcheck/portal/login', { waitUntil: 'domcontentloaded' });
		const html = await page.content();
		last = {
			status: res ? res.status() : 0,
			url: page.url(),
			dbDoor: mariadb("SELECT configvalue FROM oc_appconfig WHERE appid='ticketcheck' AND configkey='app_access_helpdesk_customers'").trim(),
			offCopy: /turned off|ausgeschaltet|abgeschaltet/i.test(html),
			otpForm: html.includes('id="tc-login-email"'),
		};
		if (last.status === expectedStatus) {
			return;
		}
		await page.waitForTimeout(350);
	}
	throw new Error(`portal login status ${last.status}, expected ${expectedStatus}; url=${last.url}; dbDoor=${last.dbDoor}; offCopy=${last.offCopy}; otpForm=${last.otpForm}`);
}

/** Set the time-capture master toggle through its real settings form. */
async function setTimeCaptureEnabled(page, enabled) {
	await page.goto('/apps/ticketcheck/settings/time-capture', { waitUntil: 'domcontentloaded' });
	const box = page.locator('#tc-setting-capture-enabled');
	await expect(box).toBeVisible({ timeout: 15_000 });
	const before = {
		enabled: await box.isChecked(),
		configSnapshot: snapshotAppConfig(TIMECAPTURE_CONFIG_KEYS),
	};
	if (before.enabled !== enabled) {
		const saved = page.waitForResponse(
			(r) => r.url().includes('/settings/time-capture') && r.request().method() === 'POST',
			{ timeout: 30_000 },
		);
		enabled ? await box.check() : await box.uncheck();
		await page.locator('#time-capture-settings-form button[type="submit"]').click();
		expect((await saved).ok()).toBe(true);
		gracefulWebConfig();
	}
	return before;
}

/** Restore a prior timecapture row snapshot exactly, then leave the visible checkbox state verified. */
async function restoreTimeCaptureEnabled(page, before) {
	if (!before) {
		return;
	}
	await setTimeCaptureEnabled(page, before.enabled);
	try {
		restoreAppConfig(TIMECAPTURE_CONFIG_KEYS, before.configSnapshot || {});
	} finally {
		gracefulWebConfig();
	}
}

test.describe.configure({ mode: 'serial' });

test.afterAll(async ({ browser }) => {
	if (!initialAppAccess) {
		return;
	}
	const ctx = await browser.newContext({ storageState: agentState });
	try {
		const page = await ctx.newPage();
		await setAppAccess(page, initialAppAccess);
	} finally {
		await ctx.close();
	}
});

test.describe('FM-19 settings email fieldset', () => {
	test.use({ storageState: agentState });

	test('renders the FM-19 per-type roster; master-off disables without unchecking', async ({ page }) => {
		await page.goto('/apps/ticketcheck/settings/email', { waitUntil: 'domcontentloaded' });
		await expect(page.locator('fieldset:has([data-email-global-type])')).toBeVisible({ timeout: 15_000 });

		// Full FM-19 roster equality (not a subset): a regression that drops a
		// type or silently adds an unrelated row to this fieldset fails here.
		// email_attachments_enabled is intentionally outside .tc-email-global-type;
		// it is a separate FM-07 control with the same master-off contract.
		const expectedTypes = [
			'ticket_assignment_email_enabled',
			'new_ticket_in_project_email_enabled',
			'customer_reply_email_enabled',
			'project_member_added_email_enabled',
			'guest_ticket_created_email_enabled',
			'guest_ticket_updated_email_enabled',
			'guest_ticket_status_changed_email_enabled',
			'guest_ticket_comment_email_enabled',
		];
		const rows = page.locator('.tc-email-global-type[data-email-global-type]');
		await expect(rows).toHaveCount(expectedTypes.length);
		expect(await rows.evaluateAll((els) => els.map((el) => el.getAttribute('data-email-global-type')))).toEqual(expectedTypes);
		await expect(page.locator('[data-email-global-type="email_attachments_enabled"]')).toHaveCount(1);

		const masterControlled = page.locator('[data-email-global-type]');
		const master = page.locator('#email-enabled');
		const before = await masterControlled.evaluateAll((els) => els.map((el) => el.checked));
		await master.uncheck();
		const after = await masterControlled.evaluateAll((els) => els.map((el) => ({ checked: el.checked, disabled: el.disabled })));
		expect(after.map((r) => r.checked)).toEqual(before); // never silently unchecked (UX-01)
		expect(after.every((r) => r.disabled)).toBe(true);

		await master.check();
		const restored = await masterControlled.evaluateAll((els) => els.map((el) => el.disabled));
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
		const anon = await newAnonymousContext(browser);
		const page = await anon.newPage();
		let before = null;
		try {
			before = await setAppAccess(agentPage, { door: false });
			await expectPortalLoginStatus(page, 403);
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
			if (before) {
				await setAppAccess(agentPage, before);
				// Restoration is part of the proof: the next request must observe
				// the restored door state rather than a stale worker snapshot.
				await expectPortalLoginStatus(page, before.door ? 200 : 403);
			}
		}
		await anon.close();
		await agentCtx.close();
	});

	test('door on: login 200 portal page without the door-off message', async ({ browser }) => {
		// Anon context: a staff session would be redirected to the staff index
		// (AC-24.6). On this instance overwritehost is a LAN IP, so the
		// door-on page is the pre-existing E-19 HTTPS-required variant — the
		// door invariant is 200 + no door-off copy, not a specific form.
		const agentCtx = await browser.newContext({ storageState: agentState });
		const agentPage = await agentCtx.newPage();
		const anon = await newAnonymousContext(browser);
		const page = await anon.newPage();
		let before = null;
		try {
			before = await setAppAccess(agentPage, { door: true });
			await expectPortalLoginStatus(page, 200);
			await expect(page.locator('.tc-portal-auth')).toBeVisible({ timeout: 15_000 });
			const bodyText = await page.locator('body').innerText();
			expect(bodyText).not.toMatch(/turned off/i);
		} finally {
			if (before) {
				await setAppAccess(agentPage, before);
			}
		}
		await anon.close();
		await agentCtx.close();
	});
});

test.describe('FM-22 requester portal create', () => {
	test('toggle on: no general-request control; direct POST without project → 400', async ({ browser }) => {
		const agentCtx = await browser.newContext({ storageState: agentState });
		const agentPage = await agentCtx.newPage();
		const reqCtx = await browser.newContext({ storageState: requesterState });
		const page = await reqCtx.newPage();
		let before = null;
		try {
			before = await setAppAccess(agentPage, { requireProject: true });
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
			if (before) {
				await setAppAccess(agentPage, before);
			}
		}
		await reqCtx.close();
		await agentCtx.close();
	});

	// AC-22.4 live leg (closes farm cell `personamatrixhole-mail-and-access-controls`):
	// zero-submittable is manufactured for the duration of this leg by
	// unlinking `helpdesk_requesters` from the group-intake projects in
	// oc_hd_proj_req_groups; every deleted row is re-inserted with its exact
	// original values in `finally` (byte-identical restore). tkcrequester2 is
	// a canonical seeded pure requester with no other grants, so its
	// submittable set is then empty and the requester blocked card (never the
	// guest keys) must render.
	test('toggle on + zero submittable projects: requester blocked card, direct POST 400', async ({ browser }) => {
		// Hex-encode every restored value so NULL and punctuation survive
		// byte-identically; CONCAT_WS would silently drop NULL columns.
		const rows = mariadb(
			`SELECT id, project_id, HEX(group_id), HEX(added_at), HEX(added_by) FROM oc_hd_proj_req_groups WHERE group_id='helpdesk_requesters' ORDER BY id`,
		).split('\n').map((l) => l.trim()).filter(Boolean).map((l) => l.split('\t'));
		test.skip(rows.length === 0, 'no helpdesk_requesters intake links on this instance');
		test.skip(!fs.existsSync(zeroSubmittableRequesterState), 'requester2 storage state missing');

		const agentCtx = await browser.newContext({ storageState: agentState });
		const agentPage = await agentCtx.newPage();
		const reqCtx = await browser.newContext({ storageState: zeroSubmittableRequesterState });
		const page = await reqCtx.newPage();
		let unlinked = false;
		let before = null;
		try {
			before = await setAppAccess(agentPage, { requireProject: true });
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
				const hexOrNull = (v) => (v === 'NULL' ? 'NULL' : `UNHEX('${v}')`);
				for (const [id, projectId, groupHex, addedAtHex, addedByHex] of rows) {
					mariadb(
						`INSERT INTO oc_hd_proj_req_groups (id, project_id, group_id, added_at, added_by) VALUES (${Number(id)}, ${Number(projectId)}, ${hexOrNull(groupHex)}, ${hexOrNull(addedAtHex)}, ${hexOrNull(addedByHex)})`,
					);
				}
			}
			if (before) {
				await setAppAccess(agentPage, before);
			}
		}
		await reqCtx.close();
		await agentCtx.close();
	});
});

test.describe('Issue #21 timecapture_enabled OFF render', () => {
	test('toggle off: ticket detail renders without the time-capture panel', async ({ browser }) => {
		const ctx = await browser.newContext({ storageState: agentState });
		const page = await ctx.newPage();
		let before = null;
		try {
			await page.goto('/apps/ticketcheck/tickets', { waitUntil: 'domcontentloaded' });
			const href = await page.evaluate(() => {
				const hit = [...document.querySelectorAll('a[href]')]
					.map((a) => a.getAttribute('href'))
					.find((h) => h && /\/tickets\/\d+/.test(h) && !/\/(create|edit|kanban)/.test(h));
				return hit || null;
			});
			test.skip(!href, 'no ticket detail link on staff list');

			before = await setTimeCaptureEnabled(page, false);
			await expect.poll(async () => {
				const res = await page.goto(href, { waitUntil: 'domcontentloaded' });
				if (!res || res.status() >= 400) {
					return -1;
				}
				return await page.locator('#tc-time-capture').count();
			}, { timeout: 15_000 }).toBe(0);
		} finally {
			if (before !== null) {
				// Restore the exact pre-test state — never assume the shared instance
				// started with the feature enabled.
				await restoreTimeCaptureEnabled(page, before);
			}
			await ctx.close();
		}
	});
});

test.describe('FM-20 project form fieldset visibility', () => {
	test('settings holder sees mailbox fieldset with exactly the 3 delivery modes', async ({ browser }, testInfo) => {
		const ctx = await browser.newContext({ storageState: agentState });
		const page = await ctx.newPage();
		await page.goto('/apps/ticketcheck/projects', { waitUntil: 'domcontentloaded' });
		const project = await createProjectFixture(page, 'fm20-settings-holder', testInfo);
		try {
			await page.goto(`/apps/ticketcheck/projects/${project.id}/edit`, { waitUntil: 'domcontentloaded' });
			const select = page.locator('select[name="notification_delivery"]');
			await expect(select).toBeVisible({ timeout: 15_000 });
			const values = await select.locator('option').evaluateAll((els) => els.map((el) => el.value));
			expect(values).toEqual(['none', 'only', 'plus_members']);
			await expect(page.locator('input[name="notification_email"]')).toBeVisible();
		} finally {
			await deleteProjectFixture(page, project.id);
			await ctx.close();
		}
	});

	test('project-only staff never sees the fieldset', async ({ browser }, testInfo) => {
		const agentCtx = await browser.newContext({ storageState: agentState });
		const agentPage = await agentCtx.newPage();
		await agentPage.goto('/apps/ticketcheck/projects', { waitUntil: 'domcontentloaded' });
		const project = await createProjectFixture(agentPage, 'fm20-project-member', testInfo);
		const pmUser = process.env.E2E_PROJECTMEMBER_USER || 'tc_projectmember_e2e';
		const pmCtx = await browser.newContext({ storageState: pmState });
		try {
			const add = await apiCall(agentPage, 'post', `/apps/ticketcheck/api/projects/${project.id}/members`, {
				user_id: pmUser,
				role: 'Agent',
			});
			expect(add.ok, `project-member fixture grant failed: ${add.message}`).toBeTruthy();

			const page = await pmCtx.newPage();
			await page.goto(`/apps/ticketcheck/projects/${project.id}/edit`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('select[name="notification_delivery"]')).toHaveCount(0);
		} finally {
			await deleteProjectFixture(agentPage, project.id);
			await pmCtx.close();
			await agentCtx.close();
		}
	});
});
