// @ts-check
/**
 * Issue #42 (collapsed Done rail) + #43 (single Kanban chevron) E2E.
 *
 * Locale-safe on purpose: every lookup uses data attributes, classes or
 * URL patterns — never visible English/German text. The one ticket this
 * spec mutates is created through the real API with a unique title and
 * deleted in `finally`; no pre-existing fixture ticket is required.
 *
 * Covers AC-42-1/2/3/6/7 and AC-43-1:
 *  - hide_done=1 renders the done column as a narrow rail with the expand
 *    link carrying hide_done=0;
 *  - the card status <select> (keyboard-equivalent path) closes a ticket:
 *    PUT /tickets/{id}/status succeeds, the card leaves the board and the
 *    rail count increments;
 *  - expanding navigates to hide_done=0 and renders the full Done column;
 *  - the Kanban status select has no native background arrow and exactly
 *    one custom chevron;
 *  - the rail is a compact strip at 390px with no page-level overflow.
 */
const { test, expect } = require('@playwright/test');
const { ensureAuthenticated } = require('./helpers/auth-guard');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://127.0.0.1:8081').replace(/\/$/, '');
const KANBAN_URL = process.env.E2E_AGENT_KANBAN_URL || `${BASE}/apps/ticketcheck/tickets/kanban`;

/** Same in-page API bridge as multi-assignee.spec.js (CSRF handled). */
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

async function createTicket(page, label) {
	const created = await apiCall(page, 'post', '/apps/ticketcheck/api/tickets', {
		title: `E2E kanban done rail ${label} ${Date.now()}`,
		description: 'Disposable kanban-done-rail spec ticket',
	});
	expect(created.ok, `fixture ticket create failed: ${created.message || created.status}`).toBeTruthy();
	const id = Number(created.data?.ticket?.id ?? created.data?.id ?? 0);
	expect(id, 'fixture ticket id missing from create response').toBeGreaterThan(0);
	return id;
}

async function deleteTicket(page, id) {
	if (!id) return;
	await apiCall(page, 'del', `/apps/ticketcheck/api/tickets/${id}`).catch(() => {});
}

test.describe('Kanban collapsed Done rail (#42)', () => {
	test('rail geometry, select-to-done close, count bump and expand', async ({ page }) => {
		test.setTimeout(120_000);
		await page.setViewportSize({ width: 1280, height: 900 });

		// Authenticate on the kanban origin so window.TicketCheckApi exists.
		await page.goto(`${KANBAN_URL}?hide_done=1`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		const board = page.locator('.tc-kanban');
		await expect(board).toBeVisible();

		// Provision the ticket before the board render that must show it.
		const ticketId = await createTicket(page, 'desktop');
		try {
			await page.goto(`${KANBAN_URL}?hide_done=1`, { waitUntil: 'domcontentloaded' });
			await ensureAuthenticated(page);
			await expect(board).toBeVisible();

			const rail = page.locator('[data-kanban-status="done"].tc-kanban__column--rail');
			await expect(rail).toHaveCount(1);
			await expect(board).toHaveClass(/tc-kanban--done-rail/);

			// --- #43: exactly one custom chevron per card select, no native arrow ---
			const firstSelect = page.locator('[data-kanban-status-select]').first();
			await expect(firstSelect).toBeVisible();
			const selectCount = await page.locator('[data-kanban-status-select]').count();
			const chevronCount = await page.locator('.tc-kanban__status-chevron').count();
			expect(chevronCount, 'each status select keeps its custom chevron span').toBe(selectCount);
			const selectArrow = await firstSelect.evaluate((node) => {
				const cs = getComputedStyle(node);
				return { image: cs.backgroundImage, appearance: cs.appearance };
			});
			expect(selectArrow.appearance).toBe('none');
			expect(selectArrow.image === 'none' || selectArrow.image === 'initial' || selectArrow.image === '').toBeTruthy();

			// --- Desktop geometry: slim rail, wider active columns ---
			const railBox = await rail.boundingBox();
			expect(railBox, 'rail must have a box').toBeTruthy();
			expect(railBox.width, 'done rail must be a slim strip (<100px)').toBeLessThan(100);

			const activeColumn = page.locator('.tc-kanban__column:not(.tc-kanban__column--rail)').first();
			const activeBox = await activeColumn.boundingBox();
			expect(activeBox, 'active column must have a box').toBeTruthy();
			expect(activeBox.width, 'active columns must be wider than the rail').toBeGreaterThan(railBox.width + 100);

			// --- Expand control is a real GET link carrying hide_done=0 ---
			const expand = rail.locator('a.tc-kanban__rail-expand');
			await expect(expand).toHaveCount(1);
			await expect(expand).toBeVisible();
			const expandHref = await expand.getAttribute('href');
			expect(expandHref, 'rail expand must be an href').toBeTruthy();
			expect(expandHref).toContain('hide_done=0');

			// --- Keyboard-equivalent close via the card status <select> ---
			const card = page.locator(`.tc-kanban__card[data-ticket-id="${ticketId}"]`);
			await expect(card).toHaveCount(1);
			const railCount = rail.locator('[data-kanban-count]');
			const beforeCount = parseInt((await railCount.textContent())?.replace(/[^0-9]/g, '') || '0', 10);

			const statusResponse = page.waitForResponse(
				(response) => response.request().method() === 'PUT'
					&& response.url().includes(`/tickets/${ticketId}/status`),
				{ timeout: 20_000 },
			);
			await card.locator('[data-kanban-status-select]').selectOption('done');
			const response = await statusResponse;
			expect(response.ok(), `status PATCH must succeed (got ${response.status()})`).toBeTruthy();

			// Card is removed from the hidden rail board; rail badge bumps.
			await expect(card).toHaveCount(0, { timeout: 15_000 });
			await expect(railCount).toHaveText(new RegExp(`\\(${beforeCount + 1}\\)`));
			// Rail hooks survive the move.
			await expect(rail).toHaveClass(/tc-kanban__column--rail/);
			await expect(rail.locator('[data-kanban-cards]')).toHaveCount(1);

			// --- Expand: full Done column with the moved ticket ---
			await expand.click();
			await page.waitForURL(/hide_done=0/, { timeout: 20_000 });
			await expect(board).not.toHaveClass(/tc-kanban--done-rail/);
			const doneColumn = page.locator('[data-kanban-status="done"]');
			await expect(doneColumn).toHaveCount(1);
			await expect(doneColumn).not.toHaveClass(/tc-kanban__column--rail/);
			await expect(doneColumn.locator(`.tc-kanban__card[data-ticket-id="${ticketId}"]`)).toBeVisible({ timeout: 15_000 });
		} finally {
			await deleteTicket(page, ticketId);
		}
	});

	test('390px: rail is a compact strip without page-level horizontal overflow', async ({ page }) => {
		await page.setViewportSize({ width: 390, height: 844 });
		await page.goto(`${KANBAN_URL}?hide_done=1`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		const rail = page.locator('[data-kanban-status="done"].tc-kanban__column--rail');
		await expect(rail).toHaveCount(1);
		await expect(rail.locator('a.tc-kanban__rail-expand')).toBeVisible();

		// Let any transient layout settle before measuring.
		await page.waitForTimeout(300);
		const metrics = await page.evaluate(() => {
			const doc = document.documentElement;
			const railEl = document.querySelector('[data-kanban-status="done"].tc-kanban__column--rail');
			const boardEl = document.querySelector('.tc-kanban');
			const railRect = railEl ? railEl.getBoundingClientRect() : null;
			const boardRect = boardEl ? boardEl.getBoundingClientRect() : null;
			return {
				docOverflow: doc.scrollWidth - doc.clientWidth,
				innerWidth: window.innerWidth,
				railWidth: railRect ? Math.round(railRect.width) : 0,
				railHeight: railRect ? Math.round(railRect.height) : 0,
				railRight: railRect ? Math.round(railRect.right) : 0,
				boardRight: boardRect ? Math.round(boardRect.right) : 0,
			};
		});

		expect(metrics.docOverflow, 'document must not scroll horizontally at 390px').toBeLessThanOrEqual(2);
		expect(metrics.boardRight, 'kanban board must stay inside the viewport').toBeLessThanOrEqual(metrics.innerWidth + 2);
		expect(metrics.railRight, 'rail must stay inside the viewport').toBeLessThanOrEqual(metrics.innerWidth + 2);
		// Mobile rail is a horizontal strip: near-full width, compact height.
		expect(metrics.railWidth).toBeGreaterThan(200);
		expect(metrics.railHeight).toBeLessThan(120);
	});
});
