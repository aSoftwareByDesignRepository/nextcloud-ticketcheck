const { test, expect } = require('@playwright/test');
const fs = require('fs');
const { resolveRequesterStorageState } = require('./helpers/guest-storage');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
const FILES_NAME = 'Reasons to use Nextcloud.pdf';
const requesterStorageState = resolveRequesterStorageState();
const hasRequesterFixture = Boolean(process.env.E2E_REQUESTER_USER && process.env.E2E_REQUESTER_PASSWORD)
	|| (typeof requesterStorageState === 'string' && fs.existsSync(requesterStorageState));

test.use({ storageState: requesterStorageState });
test.skip(!hasRequesterFixture, 'No requester credentials or storage-state fixture — skipped.');




async function clickCenter(page, locator) {
	const box = await locator.boundingBox();
	expect(box).not.toBeNull();
	await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
}

async function dismissPrivacyNotice(page) {
	const accept = page.locator('#gdpr-notice-accept');
	if (await accept.isVisible().catch(() => false)) {
		await accept.focus();
		await expect(accept).toBeFocused();
		await page.keyboard.press('Enter');
		await expect(page.locator('#gdpr-notice-banner')).toBeHidden();
	}
}

test.describe('Attach from Nextcloud Files — authenticated requester portal', () => {
	test('standalone card copies a picker-selected PDF into the ticket', async ({ page }) => {
		const title = `Requester Files attach ${Date.now()}`;
		await page.goto(`${BASE}/apps/ticketcheck/portal/tickets/create`, { waitUntil: 'domcontentloaded' });
		await expect(page.locator('#create-ticket-form')).toBeVisible({ timeout: 15_000 });
		await page.locator('#create-ticket-form [name="title"]').fill(title);
		await page.locator('#create-ticket-form [name="description"], #create-ticket-form textarea').first().fill('portal Files attach proof');
		await page.locator('#create-ticket-form button[type="submit"], #create-ticket-form .helpdesk-btn--primary').first().click();
		await page.waitForURL(/\/apps\/ticketcheck\/portal\/tickets\/\d+/, { timeout: 20_000 });
		await expect(page.locator('#tc-main-content')).toBeVisible({ timeout: 15_000 });
		await expect(page.locator('body')).toContainText(title);
		await dismissPrivacyNotice(page);
		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(page.locator('#tc-main-content')).toBeVisible({ timeout: 15_000 });

		const openButton = page.locator('[data-tc-files-attach-mode="immediate"] [data-tc-files-attach-open]').first();
		await expect(openButton).toBeVisible();
		await openButton.evaluate((element) => {
			element.scrollIntoView({ block: 'center', inline: 'nearest' });
			element.focus();
		});
		await page.keyboard.press('Enter');
		const fileRow = page.locator('.dialog__modal .file-picker').getByText(FILES_NAME, { exact: true }).first();
		await expect(fileRow).toBeVisible({ timeout: 15_000 });
		// nc-vue picker rows/buttons can stay "unstable" to Playwright's
		// actionability engine in headless Chromium even though their live boxes
		// are constant. Use real mouse input at the current element centers —
		// never DOM click(), never hardcoded coordinates.
		await clickCenter(page, fileRow);
		await clickCenter(page, page.getByRole('button', { name: 'Choose' }));

		await expect(openButton).toBeFocused();
		await expect(page.locator('.ticket-detail-attachment-card').filter({ hasText: FILES_NAME })).toBeVisible({ timeout: 15_000 });

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(page.locator('.ticket-detail-attachment-card').filter({ hasText: FILES_NAME })).toBeVisible({ timeout: 15_000 });
	});

	test('reply composer sends picker-selected PDF with the reply and clears the composer', async ({ page }) => {
		const title = `Requester Files reply ${Date.now()}`;
		await page.goto(`${BASE}/apps/ticketcheck/portal/tickets/create`, { waitUntil: 'domcontentloaded' });
		await expect(page.locator('#create-ticket-form')).toBeVisible({ timeout: 15_000 });
		await page.locator('#create-ticket-form [name="title"]').fill(title);
		await page.locator('#create-ticket-form [name="description"], #create-ticket-form textarea').first().fill('portal Files reply proof');
		await page.locator('#create-ticket-form button[type="submit"], #create-ticket-form .helpdesk-btn--primary').first().click();
		await page.waitForURL(/\/apps\/ticketcheck\/portal\/tickets\/\d+/, { timeout: 20_000 });
		await dismissPrivacyNotice(page);

		const openButton = page.locator('#reply-form [data-tc-files-attach-open]');
		await expect(openButton).toBeVisible();
		await openButton.evaluate((element) => {
			element.scrollIntoView({ block: 'center', inline: 'nearest' });
		});
		await clickCenter(page, openButton);
		const fileRow = page.locator('.dialog__modal .file-picker').getByText(FILES_NAME, { exact: true }).first();
		await expect(fileRow).toBeVisible({ timeout: 15_000 });
		await clickCenter(page, fileRow);
		await clickCenter(page, page.getByRole('button', { name: 'Choose' }));

		await expect(page.locator('#reply-form input[name="attachment_file_ids"]')).toHaveValue(/^\[\d+\]$/);
		await expect(page.locator('#reply-form [data-tc-files-attach-list]')).toContainText(FILES_NAME);
		const comment = `reply with Files proof ${Date.now()}`;
		await page.locator('#reply-form textarea[name="comment"]').fill(comment);
		const submitButton = page.locator('#reply-form button[type="submit"]');
		await submitButton.evaluate((element) => {
			element.scrollIntoView({ block: 'center', inline: 'nearest' });
		});
		await clickCenter(page, submitButton);

		await expect(page.locator('#portal-conversation-section')).toContainText(comment, { timeout: 15_000 });
		await expect(page.locator('#portal-conversation-section')).toContainText(FILES_NAME, { timeout: 15_000 });
		await expect(page.locator('#reply-form [data-tc-files-attach-list]')).toBeEmpty();
		await expect(page.locator('#reply-form input[name="attachment_file_ids"]')).toHaveValue('[]');
		await expect(page.locator('#reply-preview')).toBeHidden();
	});

});
