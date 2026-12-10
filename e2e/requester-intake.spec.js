const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://127.0.0.1:8081').replace(/\/$/, '');
const STAFF_PROJECTS = `${BASE}/index.php/apps/ticketcheck/projects`;
const PORTAL_CREATE = `${BASE}/index.php/apps/ticketcheck/portal/tickets/create`;
const REQUESTER_A = { user: 'tkcrequester', pass: 'TkC_Requester_E2e_2026!' };
const REQUESTER_B = { user: 'tkcrequester2', pass: 'TkC_Requester2_E2e_2026!' };
const INTAKE_GID = 'helpdesk_requesters';

/**
 * Per-project requester intake (spec: requester-intake-2026-12-09).
 * Admin card + dialog, requester portal journey, cross-requester isolation,
 * and staff-surface denial are exercised against the running app. Every
 * project is created for this spec and deleted afterwards; the one ticket the
 * requester journey files is deleted by the admin API in cleanup.
 */
test.describe.configure({ mode: 'serial' });
test.use({ video: 'off' });

async function loginAs(page, user, pass) {
	await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
	// global-setup may already have applied a staff storage state; such a
	// session is redirected away from /login, so there is nothing to do.
	if (!/\/login/.test(new URL(page.url()).pathname)) {
		return;
	}
	const account = page.locator('#user, input[name="user"]').first();
	await account.waitFor({ state: 'visible', timeout: 30_000 });
	await account.fill(user);
	await page.locator('#password, input[name="password"]').first().fill(pass);
	await page.locator('button[type="submit"], input[type="submit"]').last().click();
	await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
}

/** Logged-out context: ignores the global staff storage state. */
function freshContext(browser) {
	return browser.newContext({ storageState: { cookies: [], origins: [] } });
}

async function apiCall(page, method, path, body) {
	return page.evaluate(
		async ([m, p, b]) => {
			try {
				return { ok: true, data: await window.TicketCheckApi[m](p, b) };
			} catch (e) {
				return { ok: false, status: e.status, message: e.message, payload: e.payload };
			}
		},
		[method, path, body],
	);
}

test.describe('Requester intake', () => {
	let projectId = null;
	let ticketId = null;
	const projectName = `E2E intake ${Date.now()}`;

	test.beforeAll(async ({ browser }) => {
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(
			page,
			process.env.E2E_USER || 'tkchdadmin',
			process.env.E2E_PASSWORD || 'TkC_HdAdmin_E2e_2026!',
		);
		await page.goto(STAFF_PROJECTS, { waitUntil: 'domcontentloaded' });
		const created = await apiCall(page, 'post', '/apps/ticketcheck/api/projects', {
			name: projectName,
			description: 'Playwright requester-intake proof project',
			active: true,
		});
		expect(created.ok, `project create failed: ${created.message || created.status}`).toBeTruthy();
		projectId = created.data.project_id;
		expect(projectId).toBeTruthy();
		await context.close();
	});

	test.afterAll(async ({ browser }) => {
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(
			page,
			process.env.E2E_USER || 'tkchdadmin',
			process.env.E2E_PASSWORD || 'TkC_HdAdmin_E2e_2026!',
		);
		await page.goto(STAFF_PROJECTS, { waitUntil: 'domcontentloaded' });
		if (ticketId) {
			await apiCall(page, 'del', `/apps/ticketcheck/api/tickets/${ticketId}`).catch(() => {});
		}
		if (projectId) {
			await apiCall(page, 'del', `/apps/ticketcheck/api/projects/${projectId}`).catch(() => {});
		}
		await context.close();
	});

	test('admin card renders modes and persists the selected mode', async ({ page }) => {
		await loginAs(
			page,
			process.env.E2E_USER || 'tkchdadmin',
			process.env.E2E_PASSWORD || 'TkC_HdAdmin_E2e_2026!',
		);
		await page.goto(`${BASE}/index.php/apps/ticketcheck/projects/${projectId}`, { waitUntil: 'domcontentloaded' });

		const card = page.locator('#project-intake-card');
		await expect(card).toBeVisible();
		await expect(card).toHaveAttribute('data-intake-mode', 'closed');
		await expect(page.locator('#requester-intake-closed')).toBeChecked();
		for (const id of ['#requester-intake-closed', '#requester-intake-all', '#requester-intake-groups']) {
			await expect(page.locator(id)).toBeVisible();
		}

		await page.locator('#requester-intake-all').check();
		await expect(card).toHaveAttribute('data-intake-mode', 'all', { timeout: 15_000 });

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(page.locator('#project-intake-card')).toHaveAttribute('data-intake-mode', 'all');
		await expect(page.locator('#requester-intake-all')).toBeChecked();

		const axe = await new AxeBuilder({ page }).include('#project-intake-card').analyze();
		const serious = axe.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
		expect(serious, JSON.stringify(serious, null, 2)).toEqual([]);
	});

	test('groups mode dialog links a group, unlink restores the warning', async ({ page }) => {
		await loginAs(
			page,
			process.env.E2E_USER || 'tkchdadmin',
			process.env.E2E_PASSWORD || 'TkC_HdAdmin_E2e_2026!',
		);
		await page.goto(`${BASE}/index.php/apps/ticketcheck/projects/${projectId}`, { waitUntil: 'domcontentloaded' });

		await apiCall(page, 'put', `/apps/ticketcheck/api/projects/${projectId}/intake`, { mode: 'groups' });
		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(page.locator('#project-intake-card')).toHaveAttribute('data-intake-mode', 'groups');
		await expect(page.locator('[data-intake-warning]')).toBeVisible();

		await page.locator('#intake-link-group-btn').click();
		const dialog = page.locator('#intake-group-dialog');
		await expect(dialog).toBeVisible();
		const search = page.locator('#intake-group-search');
		await expect(search).toHaveAttribute('role', 'combobox');
		await expect(page.locator('#intake-group-submit')).toBeDisabled();

		await search.fill(INTAKE_GID);
		const options = page.locator('#intake-group-search-results [role="option"]');
		await expect(options.first()).toBeVisible({ timeout: 15_000 });
		await options.filter({ hasText: INTAKE_GID }).first().click();
		await expect(page.locator('#intake-group-submit')).toBeEnabled();
		await page.locator('#intake-group-submit').click();

		const row = page.locator(`li.tc-project-intake-row[data-group-id="${INTAKE_GID}"]`);
		await expect(row).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('[data-intake-warning]')).toBeHidden();

		await row.locator('[data-intake-unlink]').click();
		// Structural selection: the modal's danger action is the confirm.
		const confirmBtn = page.locator('[role="dialog"] .tc-modal__actions button.helpdesk-btn--danger').last();
		await expect(confirmBtn).toBeVisible({ timeout: 10_000 });
		await confirmBtn.click();
		await expect(row).toBeHidden({ timeout: 15_000 });
		await expect(page.locator('[data-intake-warning]')).toBeVisible();
	});

	test('requester files into the intake project and sees the ticket', async ({ browser }) => {
		const admin = await freshContext(browser);
		const adminPage = await admin.newPage();
		await loginAs(
			adminPage,
			process.env.E2E_USER || 'tkchdadmin',
			process.env.E2E_PASSWORD || 'TkC_HdAdmin_E2e_2026!',
		);
		await adminPage.goto(STAFF_PROJECTS, { waitUntil: 'domcontentloaded' });
		const mode = await apiCall(adminPage, 'put', `/apps/ticketcheck/api/projects/${projectId}/intake`, {
			mode: 'groups',
		});
		expect(mode.ok, `intake mode failed: ${mode.message || mode.status}`).toBeTruthy();
		const link = await apiCall(adminPage, 'post', `/apps/ticketcheck/api/projects/${projectId}/requester-groups`, {
			group_id: INTAKE_GID,
		});
		// 409 is acceptable when a previous run left the link in place.
		expect(link.ok || link.status === 409, `link failed: ${link.message || link.status}`).toBeTruthy();
		await admin.close();

		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(page, REQUESTER_A.user, REQUESTER_A.pass);
		await page.goto(PORTAL_CREATE, { waitUntil: 'domcontentloaded' });

		const projectRadio = page.locator(`input[name="project_id"][value="${projectId}"]`);
		await expect(page.locator(`label[for="portal-project-${projectId}"]`)).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('label[for="portal-project-general"]')).toBeVisible();
		await page.locator(`label[for="portal-project-${projectId}"]`).click();
		await expect(projectRadio).toBeChecked();

		const title = `Requester intake ticket ${Date.now()}`;
		await page.locator('input[name="title"]').fill(title);
		await page.locator('textarea[name="description"]').fill('Filed by an internal requester through the intake project.');
		await page.locator('#portal-create-submit').click();
		await page.waitForURL(/\/portal\/tickets\/\d+/, { timeout: 30_000 });
		const match = page.url().match(/\/portal\/tickets\/(\d+)/);
		expect(match, `unexpected redirect: ${page.url()}`).toBeTruthy();
		ticketId = match[1];

		await page.goto(`${BASE}/index.php/apps/ticketcheck/portal/projects/${projectId}/tickets`, {
			waitUntil: 'domcontentloaded',
		});
		await expect(page.getByText(title).first()).toBeVisible({ timeout: 15_000 });

		await context.close();
	});

	test('second requester cannot see the first requester ticket', async ({ browser }) => {
		test.skip(!ticketId, 'requires the ticket filed by the previous test');
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(page, REQUESTER_B.user, REQUESTER_B.pass);
		await page.goto(`${BASE}/index.php/apps/ticketcheck/portal/projects/${projectId}/tickets`, {
			waitUntil: 'domcontentloaded',
		});
		await expect(page.getByText('Requester intake ticket')).toHaveCount(0);
		await context.close();
	});

	test('pure requester gets no staff project surface', async ({ browser }) => {
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(page, REQUESTER_A.user, REQUESTER_A.pass);
		const response = await page.goto(`${BASE}/index.php/apps/ticketcheck/projects/${projectId}`, {
			waitUntil: 'domcontentloaded',
		});
		await expect(page.locator('#project-intake-card')).toHaveCount(0);
		const blocked = response === null
			|| response.status() >= 400
			|| /\/login|\/apps\/ticketcheck\/portal/.test(page.url());
		expect(blocked, `requester reached the staff project page: ${page.url()}`).toBeTruthy();
		await context.close();
	});
});
