'use strict';

/**
 * Request templates (spec request-templates-2026-12-12 FM-05/FM-06):
 * admin card/dialog CRUD, axe (light/dark/forced-colors), portal picker
 * prefill + dirty guard + literal injection render + real submit.
 * Fixtures: tkchdadmin (staff) + tkcrequester (requester group), same
 * pattern as requester-intake.spec.js. Every project/ticket created here
 * is deleted in afterAll.
 */
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;

const BASE = (process.env.E2E_BASE || 'http://192.168.178.66:8081').replace(/\/$/, '');
const STAFF_PROJECTS = `${BASE}/index.php/apps/ticketcheck/projects`;
const PORTAL_CREATE = `${BASE}/index.php/apps/ticketcheck/portal/tickets/create`;
const ADMIN = { user: process.env.E2E_USER || 'tkchdadmin', pass: process.env.E2E_PASSWORD || 'TkC_HdAdmin_E2e_2026!' };
const REQUESTER = { user: 'tkcrequester', pass: 'TkC_Requester_E2e_2026!' };

const NORMAL = 'Equipment request';
const NORMAL_BODY = 'Please provide the equipment details.';
const EVIL = '"><img src=x onerror=alert(1)>';

test.describe.configure({ mode: 'serial' });
test.use({ video: 'off' });

async function loginAs(page, user, pass) {
	await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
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

function freshContext(browser, options = {}) {
	return browser.newContext({ storageState: { cookies: [], origins: [] }, ...options });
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

async function openMoreOptions(page) {
	// The <details> keeps its open state across dialog opens; force open.
	await page.evaluate(() => {
		const d = document.querySelector('#tc-request-template-dialog details');
		if (d) d.open = true;
	});
}

async function axeSerious(page, include) {
	const axe = await new AxeBuilder({ page }).include(include).analyze();
	return axe.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
}

test.describe('Request templates proof', () => {
	let projectId = null;
	let ticketId = null;

	test.beforeAll(async ({ browser }) => {
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(page, ADMIN.user, ADMIN.pass);
		await page.goto(STAFF_PROJECTS, { waitUntil: 'domcontentloaded' });
		const created = await apiCall(page, 'post', '/apps/ticketcheck/api/projects', {
			name: `E2E templates ${Date.now()}`,
			description: 'Playwright request-templates proof project',
			active: true,
		});
		expect(created.ok, `project create failed: ${created.message || created.status}`).toBeTruthy();
		projectId = created.data.project_id;
		expect(projectId).toBeTruthy();
		const intake = await apiCall(page, 'put', `/apps/ticketcheck/api/projects/${projectId}/intake`, { mode: 'all' });
		expect(intake.ok, `intake mode failed: ${intake.message || intake.status}`).toBeTruthy();
		await context.close();
	});

	test.afterAll(async ({ browser }) => {
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(page, ADMIN.user, ADMIN.pass);
		await page.goto(STAFF_PROJECTS, { waitUntil: 'domcontentloaded' });
		if (ticketId) {
			await apiCall(page, 'del', `/apps/ticketcheck/api/tickets/${ticketId}`).catch(() => {});
		}
		if (projectId) {
			await apiCall(page, 'del', `/apps/ticketcheck/api/projects/${projectId}`).catch(() => {});
		}
		await context.close();
	});

	test('admin dialog: create (keyboard), duplicate inline error, edit, toggle', async ({ browser }) => {
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(page, ADMIN.user, ADMIN.pass);
		await page.goto(`${BASE}/index.php/apps/ticketcheck/projects/${projectId}`, { waitUntil: 'domcontentloaded' });

		const card = page.locator('#tc-request-templates-card');
		await expect(card).toBeVisible({ timeout: 15_000 });
		await expect(card.locator('[data-tc-templates-empty]')).toBeVisible();
		const dialog = page.locator('#tc-request-template-dialog');

		// Create the normal template through the dialog (keyboard entry for name).
		await card.locator('[data-tc-template-add]').first().click();
		await expect(dialog).toBeVisible();
		await page.locator('#tc-template-name').click();
		await page.keyboard.type(NORMAL);
		await expect(page.locator('#tc-template-name')).toHaveValue(NORMAL);
		await page.locator('#tc-template-body').fill(NORMAL_BODY);
		await openMoreOptions(page);
		await page.locator('#tc-template-subject').fill('Equipment needed');
		await page.locator('#tc-template-hint').fill('Hardware for new hires');
		await page.evaluate(() => {
			const s = document.getElementById('tc-template-priority');
			s.value = 'high';
			s.dispatchEvent(new Event('change', { bubbles: true }));
		});
		await page.locator('#tc-template-submit').click();
		await expect(dialog).toBeHidden({ timeout: 15_000 });

		const normalRow = card.locator(`.tc-request-template-row[data-template-name="${NORMAL}"]`);
		await expect(normalRow).toBeVisible({ timeout: 15_000 });

		// Create the injection-shaped template name (must render literally).
		await card.locator('[data-tc-template-add]').first().click();
		await expect(dialog).toBeVisible();
		await page.locator('#tc-template-name').fill(EVIL);
		await page.locator('#tc-template-body').fill('literal body');
		await page.locator('#tc-template-submit').click();
		await expect(dialog).toBeHidden({ timeout: 15_000 });
		const evilRow = card.locator('.tc-request-template-row', { hasText: 'onerror=alert' });
		await expect(evilRow).toBeVisible({ timeout: 15_000 });
		await expect(card.locator('#tc-request-templates-card img')).toHaveCount(0);

		// Duplicate name: inline field error, dialog stays open.
		await card.locator('[data-tc-template-add]').first().click();
		await expect(dialog).toBeVisible();
		await page.locator('#tc-template-name').fill(NORMAL);
		await page.locator('#tc-template-submit').click();
		const nameError = page.locator('#tc-template-name-error');
		await expect(nameError).toBeVisible({ timeout: 15_000 });
		expect((await nameError.textContent()) || '').not.toBe('');
		await expect(dialog).toBeVisible();
		await page.locator('#tc-template-cancel').click();
		await expect(dialog).toBeHidden({ timeout: 15_000 });

		// Edit the normal template subject.
		await normalRow.locator('[data-tc-template-edit]').click();
		await expect(dialog).toBeVisible();
		await expect(page.locator('#tc-template-name')).toHaveValue(NORMAL);
		await openMoreOptions(page);
		await page.locator('#tc-template-subject').fill('Edited equipment needed');
		await page.locator('#tc-template-submit').click();
		await expect(dialog).toBeHidden({ timeout: 15_000 });

		// Toggle the evil template inactive then active again.
		const evilToggle = evilRow.locator('[data-tc-template-active-toggle]');
		await evilToggle.uncheck();
		await expect(evilToggle).not.toBeChecked({ timeout: 15_000 });
		await evilToggle.check();
		await expect(evilToggle).toBeChecked({ timeout: 15_000 });

		// Delete leg (audit: Playwright previously never exercised delete) —
		// on a THROWAWAY template (the evil one must survive for the
		// portal test below): cancel keeps the row, confirm removes it,
		// focus lands on the Add button.
		await card.locator('[data-tc-template-add]').first().click();
		await expect(dialog).toBeVisible();
		await page.locator('#tc-template-name').fill('DeleteMe');
		await page.locator('#tc-template-body').fill('delete body');
		await page.locator('#tc-template-submit').click();
		await expect(dialog).toBeHidden({ timeout: 15_000 });
		const deleteMeRow = card.locator(`.tc-request-template-row[data-template-name="DeleteMe"]`);
		await expect(deleteMeRow).toBeVisible({ timeout: 15_000 });

		await deleteMeRow.locator('[data-tc-template-delete]').click();
		const deleteDialog = page.locator('#tc-request-template-delete-dialog');
		await expect(deleteDialog).toBeVisible({ timeout: 15_000 });
		await page.locator('#tc-template-delete-cancel').click();
		await expect(deleteDialog).toBeHidden({ timeout: 15_000 });
		await expect(deleteMeRow).toBeVisible();

		await deleteMeRow.locator('[data-tc-template-delete]').click();
		await expect(deleteDialog).toBeVisible({ timeout: 15_000 });
		await page.locator('#tc-template-delete-confirm').click();
		await expect(deleteDialog).toBeHidden({ timeout: 15_000 });
		await expect(card.locator('.tc-request-template-row', { hasText: 'DeleteMe' })).toHaveCount(0, { timeout: 15_000 });
		await expect(normalRow).toBeVisible();
		await expect(evilRow).toBeVisible();
		const focusAfterDelete = await page.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-tc-template-add'));
		expect(focusAfterDelete, 'focus must land on the Add button after delete, not <body>').not.toBeNull();

		// Axe (light) on the card.
		const serious = await axeSerious(page, '#tc-request-templates-card');
		expect(serious, JSON.stringify(serious, null, 2)).toEqual([]);

		await context.close();
	});

	test('axe: admin card + dialog in dark and forced-colors schemes', async ({ browser }) => {
		for (const options of [{ colorScheme: 'dark' }, { forcedColors: 'active', colorScheme: 'dark' }]) {
			const context = await freshContext(browser, options);
			const page = await context.newPage();
			await loginAs(page, ADMIN.user, ADMIN.pass);
			await page.goto(`${BASE}/index.php/apps/ticketcheck/projects/${projectId}`, { waitUntil: 'domcontentloaded' });
			await expect(page.locator('#tc-request-templates-card')).toBeVisible({ timeout: 15_000 });
			const cardViolations = await axeSerious(page, '#tc-request-templates-card');
			expect(cardViolations, JSON.stringify(cardViolations, null, 2)).toEqual([]);
			await page.locator('[data-tc-template-add]').first().click();
			await expect(page.locator('#tc-request-template-dialog')).toBeVisible();
			const dialogViolations = await axeSerious(page, '#tc-request-template-dialog');
			expect(dialogViolations, JSON.stringify(dialogViolations, null, 2)).toEqual([]);
			await context.close();
		}
	});

	test('portal: pick prefills clean fields, dirty subject kept, announce, literal evil name, submit', async ({ browser }) => {
		const context = await freshContext(browser);
		const page = await context.newPage();
		await loginAs(page, REQUESTER.user, REQUESTER.pass);
		await page.goto(PORTAL_CREATE, { waitUntil: 'domcontentloaded' });

		await expect(page.locator(`label[for="portal-project-${projectId}"]`)).toBeVisible({ timeout: 15_000 });
		await page.locator(`label[for="portal-project-${projectId}"]`).click();
		await expect(page.locator(`input[name="project_id"][value="${projectId}"]`)).toBeChecked();

		const picker = page.locator('#tc-request-template-picker');
		await expect(picker).toBeVisible({ timeout: 15_000 });
		await expect(picker.locator('input[name="request_template"]')).toHaveCount(3, { timeout: 15_000 });
		await expect(picker.locator('img')).toHaveCount(0);
		const pickerText = await picker.textContent();
		expect(pickerText).toContain(NORMAL);
		expect(pickerText).toContain('onerror=alert');

		// Dirty-guard: typed subject survives a template pick; body/priority prefill.
		await page.locator('#title').fill('My own subject');
		await picker.locator('label', { hasText: NORMAL }).first().click();
		await expect(page.locator('#title')).toHaveValue('My own subject');
		await expect(page.locator('#description')).toHaveValue(NORMAL_BODY, { timeout: 10_000 });
		await expect(page.locator('#priority')).toHaveValue('high');
		const live = (await page.locator('#tc-request-template-live').textContent()) || '';
		expect(live).toContain(NORMAL);

		// Evil-named template renders literally and announces literally.
		await picker.locator('label', { hasText: 'onerror=alert' }).first().click();
		await expect(page.locator('#title')).toHaveValue('My own subject');
		await expect(picker.locator('img')).toHaveCount(0);
		const live2 = (await page.locator('#tc-request-template-live').textContent()) || '';
		expect(live2).toContain('onerror=alert');

		// Real submit through the portal write path (NN-04 surface).
		await page.locator('#portal-create-submit').click();
		await page.waitForURL(/\/portal\/tickets\/\d+/, { timeout: 30_000 });
		const match = page.url().match(/\/portal\/tickets\/(\d+)/);
		expect(match, `unexpected redirect: ${page.url()}`).toBeTruthy();
		ticketId = match[1];

		await context.close();
	});
});
