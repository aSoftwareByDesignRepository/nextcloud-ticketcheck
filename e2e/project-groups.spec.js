const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { skipIfLoginPage } = require('./helpers/auth-guard');
const { setUserTheme, resetUserTheme } = require('./helpers/theming');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://127.0.0.1:8081').replace(/\/$/, '');
const PROJECTS_URL = process.env.E2E_AGENT_PROJECTS_URL || `${BASE}/apps/ticketcheck/projects`;

/**
 * Project group membership (spec: project-group-membership-2026-11-29).
 * The linked-groups card renders for every project member; managers get the
 * link dialog. Full flow: open dialog → combobox search → pick → submit →
 * row appears → unlink via row menu → danger confirm → row gone. Net zero.
 */
test.describe('Project detail — linked groups', () => {
	// Viewport projects run on parallel workers against the SAME instance
	// (first project, same 'team' search). Mutation journeys partition the
	// picked group by testInfo.parallelIndex so concurrent runs never
	// touch the same link row — a loser's DELETE would correctly 404
	// group_not_found and its DOM row would never clear.
	async function openFirstProject(page) {
		await page.goto(PROJECTS_URL, { waitUntil: 'domcontentloaded' });
		await skipIfLoginPage(page);
		const detailLink = await page.locator('a[href*="/apps/ticketcheck/projects/"]').evaluateAll(
			(anchors) => anchors.map((a) => a.getAttribute('href')).find((h) => /\/projects\/\d+/.test(h || ''))
		);
		if (!detailLink) {
			test.skip(true, 'no projects visible for this user');
			return null;
		}
		await page.goto(detailLink, { waitUntil: 'domcontentloaded' });
		await skipIfLoginPage(page);
		return detailLink;
	}

	test('linked-groups card renders with rows or an explained empty state', async ({ page }) => {
		const detailLink = await openFirstProject(page);
		if (!detailLink) return;

		const card = page.locator('#project-groups-card');
		await expect(card).toBeVisible();
		const rows = card.locator('li.tc-project-group-row');
		const empty = card.locator('[data-group-links-empty]');
		expect(
			(await rows.count()) + (await empty.count()),
			'groups card must show link rows or an explained empty state'
		).toBeGreaterThan(0);
	});

	test('link dialog: search, pick, link, then unlink restores state', async ({ page }, testInfo) => {
		const detailLink = await openFirstProject(page);
		if (!detailLink) return;

		const linkBtn = page.locator('#link-group-btn');
		if ((await linkBtn.count()) === 0) {
			test.skip(true, 'current user cannot manage group links — dialog correctly absent');
			return;
		}

		// Dialog opens, combobox is focused and interactive.
		await linkBtn.click();
		const dialog = page.locator('#link-group-dialog');
		await expect(dialog).toBeVisible();
		const search = page.locator('#link-group-search');
		await expect(search).toHaveAttribute('role', 'combobox');
		await expect(page.locator('#link-group-submit')).toBeDisabled();

		// Type a query — results must render as listbox options.
		await search.fill('team');
		const options = page.locator('#link-group-search-results [role="option"]');
		await expect(options.first()).toBeVisible({ timeout: 10_000 });
		const count = await options.count();
		expect(count).toBeGreaterThan(0);

		// Pick a linkable (non-reserved) option by worker offset → submit
		// arms. Concurrent viewport projects choose different gids.
		const reserved = new Set(['admin', 'helpdesk_customers', 'helpdesk_agents', 'helpdesk_admins']);
		const linkable = [];
		for (let i = 0; i < count; i += 1) {
			const label = await options.nth(i).locator('.tc-select-combobox__option-label').innerText();
			if (!reserved.has(label.trim())) {
				linkable.push(i);
			}
		}
		if (!linkable.length) {
			test.skip(true, 'no linkable (non-reserved) group found in search results');
			return;
		}
		await options.nth(linkable[testInfo.parallelIndex % linkable.length]).click();
		await expect(page.locator('#link-group-submit')).toBeEnabled();

		// Choose a role and submit — a row must appear without reload.
		await page.locator('#link-group-role').selectOption('Support User');
		await page.locator('#link-group-submit').click();
		const gid = await page.locator('#link-group-id').inputValue();
		const row = page.locator('li.tc-project-group-row[data-group-id="' + gid + '"]');
		await expect(row).toBeVisible({ timeout: 10_000 });

		// Unlink restores net-zero state: row menu → unlink → danger confirm.
		const menuBtn = row.locator('[data-group-menu]');
		await expect(menuBtn).toBeVisible();
		await menuBtn.click();
		const unlinkBtn = row.locator('[data-group-unlink]');
		await expect(unlinkBtn).toBeVisible();
		await unlinkBtn.click();
		const confirm = page.locator('.tc-modal');
		await expect(confirm).toBeVisible();
		await confirm.locator('.helpdesk-btn--danger, .helpdesk-btn--primary').first().click();
		await expect(row).toHaveCount(0, { timeout: 10_000 });
	});

	test('link flow is keyboard-complete with a correct combobox a11y tree', async ({ page }, testInfo) => {
		const detailLink = await openFirstProject(page);
		if (!detailLink) return;

		const linkBtn = page.locator('#link-group-btn');
		if ((await linkBtn.count()) === 0) {
			test.skip(true, 'current user cannot manage group links — dialog correctly absent');
			return;
		}

		// Open via keyboard only — dialog must focus the combobox input.
		await linkBtn.focus();
		await page.keyboard.press('Enter');
		const dialog = page.locator('#link-group-dialog');
		await expect(dialog).toBeVisible();
		const search = page.locator('#link-group-search');
		await expect(search).toBeFocused();

		// Combobox a11y tree: role, listbox wiring, collapsed state.
		await expect(search).toHaveAttribute('role', 'combobox');
		await expect(search).toHaveAttribute('aria-expanded', 'false');
		await expect(search).toHaveAttribute('aria-controls', 'link-group-search-results');
		await expect(search).toHaveAttribute('aria-autocomplete', 'list');
		await expect(dialog).toHaveAttribute('aria-labelledby', 'link-group-dialog-title');

		// Type a query — listbox opens with option roles.
		await page.keyboard.type('team');
		const options = page.locator('#link-group-search-results [role="option"]');
		await expect(options.first()).toBeVisible({ timeout: 10_000 });
		await expect(search).toHaveAttribute('aria-expanded', 'true');
		const count = await options.count();
		expect(count).toBeGreaterThan(0);

		// Arrow down to a linkable (non-reserved) option chosen by worker
		// offset — the combobox must track it via aria-activedescendant +
		// aria-selected.
		const reserved = new Set(['admin', 'helpdesk_customers', 'helpdesk_agents', 'helpdesk_admins']);
		const linkable = [];
		for (let i = 0; i < count; i += 1) {
			const label = await options.nth(i).locator('.tc-select-combobox__option-label').innerText();
			if (!reserved.has(label.trim())) {
				linkable.push(i);
			}
		}
		if (!linkable.length) {
			test.skip(true, 'no linkable (non-reserved) group found in search results');
			return;
		}
		const targetIndex = linkable[testInfo.parallelIndex % linkable.length];
		for (let i = 0; i <= targetIndex; i += 1) {
			await page.keyboard.press('ArrowDown');
		}
		const targetId = await options.nth(targetIndex).getAttribute('id');
		await expect(search).toHaveAttribute('aria-activedescendant', targetId);
		await expect(options.nth(targetIndex)).toHaveAttribute('aria-selected', 'true');

		// Enter picks the highlighted option → submit arms.
		await page.keyboard.press('Enter');
		await expect(page.locator('#link-group-submit')).toBeEnabled();

		// Role select via first-letter navigation, then Tab to submit + Enter.
		const roleSelect = page.locator('#link-group-role');
		await roleSelect.focus();
		await page.keyboard.press('s');
		expect(await roleSelect.inputValue()).toBe('Support User');
		await page.locator('#link-group-submit').focus();
		await page.keyboard.press('Enter');

		const gid = await page.locator('#link-group-id').inputValue();
		const row = page.locator('li.tc-project-group-row[data-group-id="' + gid + '"]');
		await expect(row).toBeVisible({ timeout: 10_000 });

		// Unlink keyboard-only: menu → unlink item → danger confirm.
		const menuBtn = row.locator('[data-group-menu]');
		await menuBtn.focus();
		await page.keyboard.press('Enter');
		const unlinkBtn = row.locator('[data-group-unlink]');
		await expect(unlinkBtn).toBeVisible();
		for (let i = 0; i < 8 && !(await unlinkBtn.evaluate((el) => el === document.activeElement)); i += 1) {
			await page.keyboard.press('Tab');
		}
		await expect(unlinkBtn).toBeFocused();
		await page.keyboard.press('Enter');
		const confirm = page.locator('.tc-modal');
		await expect(confirm).toBeVisible();
		const confirmBtn = confirm.locator('.helpdesk-btn--danger, .helpdesk-btn--primary').first();
		for (let i = 0; i < 8 && !(await confirmBtn.evaluate((el) => el === document.activeElement)); i += 1) {
			await page.keyboard.press('Tab');
		}
		await page.keyboard.press('Enter');
		await expect(row).toHaveCount(0, { timeout: 10_000 });
	});

	test('axe: groups card and link dialog clean across themes and viewports', async ({ page }, testInfo) => {
		test.skip(testInfo.project.name !== 'chromium-1280', 'theme state is per-user; run matrix once');
		const detailLink = await openFirstProject(page);
		if (!detailLink) return;

		const card = page.locator('#project-groups-card');
		await expect(card).toBeVisible();
		const themes = ['light', 'dark', 'light-highcontrast'];
		const viewports = [
			{ width: 320, height: 800 },
			{ width: 768, height: 1024 },
			{ width: 1440, height: 900 },
		];
		const runAxe = async (sel, label) => {
			const results = await new AxeBuilder({ page })
				.include(sel)
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.disableRules(['landmark-one-main', 'region'])
				.analyze();
			expect(results.violations, `axe violations at ${label}:\n${JSON.stringify(results.violations, null, 2)}`).toEqual([]);
		};

		try {
			for (const theme of themes) {
				await setUserTheme(page, theme);
				for (const vp of viewports) {
					await page.setViewportSize(vp);
					await runAxe('#project-groups-card', `${theme} card @${vp.width}px`);
				}
			}
		} finally {
			await resetUserTheme(page);
			await page.setViewportSize({ width: 1280, height: 800 });
		}

		// Open dialog → axe the modal surface (combobox + role field + actions).
		const linkBtn = page.locator('#link-group-btn');
		if ((await linkBtn.count()) > 0) {
			await linkBtn.click();
			await expect(page.locator('#link-group-dialog')).toBeVisible();
			await runAxe('#link-group-dialog', 'link dialog @1280px');
			await page.keyboard.press('Escape');
		}
	});

	test('groups card has no horizontal overflow at phone width', async ({ page }) => {
		await page.setViewportSize({ width: 320, height: 800 });
		const detailLink = await openFirstProject(page);
		if (!detailLink) return;

		const card = page.locator('#project-groups-card');
		await expect(card).toBeVisible();
		const overflow = await card.evaluate((el) => el.scrollWidth - el.clientWidth);
		expect(overflow, 'groups card h-scroll').toBeLessThanOrEqual(1);
	});
});
