const { test, expect } = require('@playwright/test');
const { ensureAuthenticated } = require('./helpers/auth-guard');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
const FILES_NAME = 'Reasons to use Nextcloud.pdf';


async function clickCenter(page, locator) {
	const box = await locator.boundingBox();
	expect(box).not.toBeNull();
	await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
}

const apiCall = (page, method, path, body) => page.evaluate(
	async ([m, p, b]) => {
		try {
			return { ok: true, data: await window.TicketCheckApi[m](p, b) };
		} catch (e) {
			return { ok: false, status: e.status, message: e.message, payload: e.payload };
		}
	},
	[method, path, body],
);

async function createTicket(page, tag) {
	const res = await apiCall(page, 'post', '/apps/ticketcheck/tickets', {
		title: `E2E Files attach ${tag}`,
		description: `Scratch ticket for Files attach e2e (${tag})`,
		customer_name: 'E2E Customer',
		customer_email: `e2e-files-${tag}@example.invalid`,
		category: 'general',
		priority: 'normal',
	});
	expect(res.ok, `ticket create failed: ${res.message} (${res.status})`).toBeTruthy();
	const id = res.data.ticket?.id ?? res.data.id;
	expect(id).toBeTruthy();
	return id;
}

test.describe('Attach from Nextcloud Files — staff web', () => {
	test.skip(!process.env.E2E_REQUIRE_AUTH && !process.env.E2E_USER, 'E2E credentials not set');

	test.beforeEach(async ({ page }) => {
		await page.goto(`${BASE}/apps/ticketcheck/tickets`);
		await ensureAuthenticated(page);
	});

	test('reply composer copies a picker-selected PDF into the comment', async ({ page }) => {
		const tag = `${Date.now()}`;
		const ticketId = await createTicket(page, tag);
		try {
			await page.goto(`${BASE}/apps/ticketcheck/tickets/${ticketId}`, { waitUntil: 'domcontentloaded' });

			const openButton = page.locator('#reply-form [data-tc-files-attach-open]');
			await expect(openButton).toBeVisible();
			await openButton.click();

			const fileRow = page.getByText(FILES_NAME, { exact: true }).first();
			await expect(fileRow).toBeVisible();
			await clickCenter(page, fileRow);
			await clickCenter(page, page.getByRole('button', { name: 'Choose' }));

			// Picker close restores focus to the invoking control and the copy/visibility
			// mitigation is visible before submission.
			await expect(openButton).toBeFocused();
			await expect(page.locator('#reply-form [data-tc-files-attach-notice]')).toBeVisible();
			await expect(page.locator('#reply-form [data-tc-files-attach-list]')).toContainText(FILES_NAME);
			await expect(page.locator('#reply-form [data-tc-files-attach-list] .tc-files-attach__selected')).toHaveCount(1);

			const comment = `Files attach proof ${tag}`;
			await page.locator('#reply-content').fill(comment);
			await page.locator('#reply-form button[type="submit"]').click();

			await expect(page.locator('body')).toContainText(comment, { timeout: 15_000 });
			await expect(page.locator('body')).toContainText(FILES_NAME, { timeout: 15_000 });
		} finally {
			await apiCall(page, 'del', `/apps/ticketcheck/tickets/${ticketId}`);
		}
	});

	test('standalone attachment card copies a picker-selected PDF into the ticket', async ({ page }) => {
		const tag = `${Date.now()}-standalone`;
		const ticketId = await createTicket(page, tag);
		try {
			await page.goto(`${BASE}/apps/ticketcheck/tickets/${ticketId}`, { waitUntil: 'domcontentloaded' });

			const openButton = page.locator('#upload-form [data-tc-files-attach-open]');
			await expect(openButton).toBeVisible();
			await openButton.click();

			const fileRow = page.locator('.dialog__modal .file-picker').getByText(FILES_NAME, { exact: true }).first();
			await expect(fileRow).toBeVisible({ timeout: 15_000 });
			await clickCenter(page, fileRow);
			await clickCenter(page, page.getByRole('button', { name: 'Choose' }));

			await expect(page.locator('.ticket-detail-attachment-card').filter({ hasText: FILES_NAME })).toBeVisible({ timeout: 15_000 });
			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(page.locator('.ticket-detail-attachment-card').filter({ hasText: FILES_NAME })).toBeVisible({ timeout: 15_000 });
		} finally {
			await apiCall(page, 'del', `/apps/ticketcheck/tickets/${ticketId}`);
		}
	});

});
