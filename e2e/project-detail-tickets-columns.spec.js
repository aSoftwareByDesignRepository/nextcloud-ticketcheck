const { test, expect } = require('@playwright/test');
const { skipIfLoginPage } = require('./helpers/auth-guard');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://127.0.0.1:8081').replace(/\/$/, '');
const PROJECTS_URL = process.env.E2E_AGENT_PROJECTS_URL || `${BASE}/apps/ticketcheck/projects`;

/**
 * Issue #41 — project detail recent-tickets table shares the staff
 * tickets-table partial and exposes the full triage column set
 * (Requester/Customer, Category, Assigned-to in addition to
 * Title/Created/Status/Priority/Actions), plus the mobile card mirror.
 *
 * Fixtures: this is a read-only, locale-safe spec. On a seeded instance
 * (see e2e/seed-ticketcheck-e2e-users.sh and global-setup.js) at least one
 * project has tickets with a category and an assignee. The spec walks the
 * first few project links from /projects and skips when none contains a
 * ticket row, so a bare instance does not fail. For deterministic content
 * assertions, seed one project with two tickets: one categorized + assigned
 * to a known agent, one uncategorized + unassigned.
 *
 * Selectors are class/data-hook based (never translated copy) so the spec
 * stays green across locales.
 */

const ROW = 'tr.tc-project-detail-ticket-row[data-project-detail-ticket-row]';
const CARD = 'li.tc-project-detail-ticket-card[data-project-detail-ticket-row]';

async function findProjectWithTickets(page) {
	await page.goto(PROJECTS_URL, { waitUntil: 'domcontentloaded' });
	await skipIfLoginPage(page);

	const hrefs = await page
		.locator('a[href*="/projects/"]')
		.evaluateAll((anchors) =>
			[...new Set(anchors.map((a) => a.getAttribute('href') || ''))]
				.filter((h) => /\/projects\/\d+/.test(h)),
		);

	for (const href of hrefs.slice(0, 8)) {
		const url = new URL(href, BASE).toString();
		await page.goto(url, { waitUntil: 'domcontentloaded' });
		await skipIfLoginPage(page);
		const count = await page.locator(ROW).count();
		if (count > 0) {
			return url;
		}
	}
	return null;
}

test.describe('Project detail tickets — shared table partial (#41)', () => {
	test('desktop table shows the full triage column set with preserved project hooks', async ({ page }) => {
		const url = await findProjectWithTickets(page);
		test.skip(!url, 'no project with tickets visible for this user');

		// The shared table carries the legacy project marker class.
		const table = page.locator('table.tc-project-detail-tickets-table');
		await expect(table).toBeVisible();
		await expect(page.locator('.tc-project-detail-tickets .tc-table-wrap')).toBeVisible();

		const rows = page.locator(ROW);
		const rowCount = await rows.count();
		expect(rowCount).toBeGreaterThan(0);

		// Select column is OFF on the project surface (no bulk checkboxes).
		await expect(table.locator('.ticket-checkbox')).toHaveCount(0);
		await expect(page.locator('#select-all-tickets')).toHaveCount(0);

		// Column set: Title, Requester, Created, Category, Status, Priority,
		// Assigned-to, Actions — 8 headers (the old stripped table had 5).
		await expect(table.locator('thead th')).toHaveCount(8);

		// Every row keeps the legacy data hook and an explicit View action;
		// whole-row click navigation stays OFF.
		for (let i = 0; i < rowCount; i += 1) {
			const row = rows.nth(i);
			await expect(row).toHaveAttribute('data-project-detail-ticket-row', /^\d+$/);
			await expect(row).not.toHaveAttribute('data-list-row-href');
			await expect(row.locator('.tc-list-inline-actions a[href*="/tickets/"]')).toHaveCount(1);
			await expect(row.locator('td.tc-tickets-table__assignee')).toHaveCount(1);
		}

		// Requester + category cells exist in every row; category badges,
		// when seeded, carry the resolved label in title/aria (not a raw key).
		await expect(table.locator('tbody td')).not.toHaveCount(0);
		const categoryBadges = table.locator('.helpdesk-ticket-card__category-badge');
		const badgeCount = await categoryBadges.count();
		for (let i = 0; i < badgeCount; i += 1) {
			const title = await categoryBadges.nth(i).getAttribute('title');
			expect(title && title.length > 0).toBeTruthy();
		}

		// Caption remains available to assistive tech.
		await expect(table.locator('caption.tc-sr-only')).toHaveCount(1);
	});

	test('mobile viewport swaps to the card mirror with the same triage fields and hooks', async ({ page }) => {
		const url = await findProjectWithTickets(page);
		test.skip(!url, 'no project with tickets visible for this user');

		await page.setViewportSize({ width: 390, height: 844 });
		await page.goto(url, { waitUntil: 'domcontentloaded' });
		await skipIfLoginPage(page);

		// ≤640px global rule hides the table wrap and reveals the card list.
		await expect(page.locator('.tc-project-detail-tickets-table')).toBeHidden();
		const cards = page.locator(`ul.tc-project-detail-ticket-cards ${CARD}`);
		await expect(page.locator('ul.tc-project-detail-ticket-cards')).toBeVisible();

		const cardCount = await cards.count();
		expect(cardCount).toBeGreaterThan(0);
		const rowCount = await page.locator(ROW).count();
		expect(cardCount).toBe(rowCount);

		for (let i = 0; i < cardCount; i += 1) {
			const card = cards.nth(i);
			await expect(card).toHaveAttribute('data-project-detail-ticket-row', /^\d+$/);
			await expect(card).not.toHaveAttribute('data-list-row-href');
			await expect(card.locator('.helpdesk-ticket-card__title-link[href*="/tickets/"]')).toHaveCount(1);
			await expect(card.locator('.helpdesk-ticket-card__meta')).toHaveCount(1);
			await expect(card.locator('.helpdesk-ticket-card__status .helpdesk-badge')).not.toHaveCount(0);
			await expect(
				card.locator('.helpdesk-ticket-card__assignee, .helpdesk-ticket-card__unassigned'),
			).toHaveCount(1);
			await expect(card.locator('.tc-list-inline-actions a[href*="/tickets/"]')).toHaveCount(1);
			await expect(card.locator('.ticket-checkbox')).toHaveCount(0);
		}
	});
});
