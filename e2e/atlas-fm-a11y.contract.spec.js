// @ts-check
/**
 * Atlas round 7 — axe (wcag2a+wcag2aa) over the FM-19/20/22 surfaces in
 * light/dark/high-contrast × mobile/desktop viewports, plus horizontal
 * overflow checks. Complements theme-responsive-a11y.spec.js (which covers
 * the generic routes) by closing the FM-surface gap.
 */
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { setUserTheme, resetUserTheme } = require('./helpers/theming');

const APP = '/home/alex/Development/nextcloud-dev/nextcloud/apps/ticketcheck';
const agentState = `${APP}/.auth/storage-state.json`;
const requesterState = `${APP}/.auth/requester-storage-state.json`;

const THEMES = ['light', 'dark', 'dark-highcontrast'];
const VIEWPORTS = [
	{ width: 375, height: 812 },
	{ width: 1280, height: 800 },
];

const AGENT_SURFACES = [
	{ id: 'settings-email', path: '/apps/ticketcheck/settings/email', ready: '#email-settings-form' },
	{ id: 'settings-access', path: '/apps/ticketcheck/settings/access', ready: '#app-access-form' },
	{ id: 'project-edit', path: '/apps/ticketcheck/projects/7/edit', ready: '#tc-main-content' },
];
const REQUESTER_SURFACES = [
	{ id: 'portal-create', path: '/apps/ticketcheck/portal/tickets/create', ready: '#create-ticket-form' },
];

async function assertNoOverflow(page, label) {
	const overflow = await page.evaluate(() => {
		const de = document.documentElement;
		return de.scrollWidth - de.clientWidth;
	});
	expect(overflow, `${label}: horizontal overflow ${overflow}px`).toBeLessThanOrEqual(1);
}

async function runAxe(page, label) {
	// Same scoping as theme-responsive-a11y.spec.js: app content only
	// (NC core chrome — e.g. #unified-search-trigger — is out of scope),
	// live regions excluded, landmark/region rules disabled by convention.
	await page.locator('#tc-live-region, #tc-alert-region, .tc-toast, .helpdesk-toast').evaluateAll((nodes) => {
		nodes.forEach((n) => { if (n.classList.contains('tc-toast') || n.classList.contains('helpdesk-toast')) n.remove(); });
	}).catch(() => {});
	const scope = await page.locator('#app-content.tc-app').count();
	const results = await new AxeBuilder({ page })
		.include(scope > 0 ? '#app-content.tc-app' : 'main')
		.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
		.disableRules(['landmark-one-main', 'region'])
		.exclude('#tc-live-region')
		.exclude('#tc-alert-region')
		.analyze();
	expect(
		results.violations,
		`axe violations at ${label}:\n${JSON.stringify(results.violations, null, 2)}`,
	).toEqual([]);
}

test.describe.configure({ mode: 'serial' });

for (const theme of THEMES) {
	test.describe(`FM surfaces a11y — ${theme}`, () => {
		test.use({ storageState: agentState });

		for (const surface of AGENT_SURFACES) {
			test(`${surface.id}`, async ({ page }) => {
				await page.goto(surface.path, { waitUntil: 'domcontentloaded' });
				await setUserTheme(page, theme);
				await page.reload({ waitUntil: 'domcontentloaded' });
				await expect(page.locator(surface.ready).first()).toBeVisible({ timeout: 20_000 });
				for (const vp of VIEWPORTS) {
					await page.setViewportSize(vp);
					await assertNoOverflow(page, `${theme}/${surface.id}@${vp.width}`);
					await runAxe(page, `${theme}/${surface.id}@${vp.width}px`);
				}
			});
		}

		test.afterAll(async ({ browser }) => {
			const ctx = await browser.newContext({ storageState: agentState });
			const page = await ctx.newPage();
			await page.goto('/apps/ticketcheck/', { waitUntil: 'domcontentloaded' });
			await resetUserTheme(page).catch(() => {});
			await ctx.close();
		});
	});
}

test.describe('FM surfaces a11y — requester portal create (default theme)', () => {
	test.use({ storageState: requesterState });

	for (const surface of REQUESTER_SURFACES) {
		test(`${surface.id}`, async ({ page }) => {
			await page.goto(surface.path, { waitUntil: 'domcontentloaded' });
			await expect(page.locator(surface.ready).first()).toBeVisible({ timeout: 20_000 });
			for (const vp of VIEWPORTS) {
				await page.setViewportSize(vp);
				await assertNoOverflow(page, `requester/${surface.id}@${vp.width}`);
				await runAxe(page, `requester/${surface.id}@${vp.width}px`);
			}
		});
	}
});

test.describe('FM surfaces render real text, never raw keys (Lens 5)', () => {
	test.use({ storageState: agentState });

	test('settings email + access: no raw l10n keys or FM key names visible', async ({ page }) => {
		await page.goto('/apps/ticketcheck/settings/email', { waitUntil: 'domcontentloaded' });
		await expect(page.locator('legend')).toContainText(/Individual mail types/i, { timeout: 15_000 });
		let text = await page.locator('body').innerText();
		expect(text).not.toMatch(/email_global_type_admin_help|individual_mail_types/);
		expect(text.length).toBeGreaterThan(200);

		await page.goto('/apps/ticketcheck/settings/access', { waitUntil: 'domcontentloaded' });
		await expect(page.locator('#app-access-requester-require-project')).toBeVisible({ timeout: 15_000 });
		text = await page.locator('body').innerText();
		expect(text).not.toMatch(/requester_require_project_(label|help)|allow_helpdesk_customers_door_help/);
		expect(text).toContain('Requesters must select a project');
	});
});
