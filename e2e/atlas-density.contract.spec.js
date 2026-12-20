const { test, expect } = require('@playwright/test');
const { ensureAuthenticated } = require('./helpers/auth-guard');
const { resolveGuestStorageState } = require('./helpers/guest-storage');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');

/**
 * ATLAS_DENSITY_CONTRACT — computed-style pins for the #29 density pass.
 *
 * Eyeballed density is how ticketcheck drifted from the family: a fork-literal
 * copy of the shared chrome at space-5 looked plausible in every screenshot
 * review and only surfaced as a user complaint. This contract pins the target
 * values so a future regression back to the roomy scale fails CI instead of
 * waiting for another reporter.
 *
 * Precedent: atlas-rendered-surface.contract.spec.js (getComputedStyle pins).
 * Runs on the same storage states the screenshot matrix uses.
 */

/** Read one computed property of the first matching element. */
async function computed(page, selector, prop) {
	const locator = page.locator(selector).first();
	await expect(locator, `${selector} must exist for the density contract`).toBeVisible();
	return locator.evaluate((node, name) => getComputedStyle(node).getPropertyValue(name), prop);
}

/** Root font size: Nextcloud sets 15px, so rem-derived pins must be relative. */
async function rootFontSize(page) {
	return page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize));
}

/** Exact pin: the value must equal the density target. */
async function pin(page, selector, prop, expected) {
	const value = await computed(page, selector, prop);
	expect(value, `${selector} { ${prop} }`).toBe(expected);
}

/** Rem pin: computed px must equal <rem> × the document root font size. */
async function pinRem(page, selector, prop, rem) {
	const root = await rootFontSize(page);
	const value = await computed(page, selector, prop);
	expect(parseFloat(value), `${selector} { ${prop} } (expected ${rem}rem @${root}px)`).toBeCloseTo(rem * root, 1);
}

/** Mobile-tolerant pin: exact target on desktop, never the roomy value at 320. */
async function pinNotRoomy(page, selector, prop, desktop, mobileAllowed) {
	const width = page.viewportSize()?.width ?? 1280;
	const value = await computed(page, selector, prop);
	if (width >= 768) {
		expect(value, `${selector} { ${prop} } @${width}`).toBe(desktop);
	} else {
		expect(mobileAllowed, `${selector} { ${prop} } regressed to ${value} @${width}`).toContain(value);
	}
}

/** Viewport-exact rem pin: desktop and phone values are each asserted exactly. */
async function pinResponsiveRem(page, selector, prop, desktopRem, mobileRem) {
	const width = page.viewportSize()?.width ?? 1280;
	const root = await rootFontSize(page);
	const value = await computed(page, selector, prop);
	const rem = width >= 768 ? desktopRem : mobileRem;
	expect(parseFloat(value), `${selector} { ${prop} } @${width} (expected ${rem}rem @${root}px)`)
		.toBeCloseTo(rem * root, 1);
}

test.describe('Density contract — staff surfaces', () => {
	test.beforeEach(async ({ page }) => {
		await ensureAuthenticated(page);
	});

	test('ATLAS_DENSITY_CONTRACT dashboard chrome (FM-01/03/05)', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		// FM-01: full page-header shape, not just the margin.
		await pin(page, '.tc-page-header', 'margin-bottom', '16px');
		await pin(page, '.tc-page-header', 'gap', '8px');
		await pin(page, '.tc-page-header__icon', 'width', '40px');
		await pin(page, '.tc-page-header__icon', 'height', '40px');
		await pin(page, '.tc-page-header__icon-svg', 'width', '20px');
		await pin(page, '.tc-page-header__icon-svg', 'height', '20px');
		await pinResponsiveRem(page, '.tc-page-header__text h1', 'font-size', 1.5, 1.125);
		if ((page.viewportSize()?.width ?? 1280) >= 768) {
			const track = await page.locator('.tc-page-header__main').first()
				.evaluate((node) => getComputedStyle(node).gridTemplateColumns);
			expect(track, 'FM-01 first track must match the 40px icon tile').toMatch(/^40px /);
		}
		// FM-03: section rhythm space-4 on both margins and padding.
		await pin(page, '.tc-section', 'margin-bottom', '16px');
		await pin(page, '.tc-section', 'padding-bottom', '16px');
		// FM-05: staff KPI floor now matches the shipped portal override (8rem).
		await pinRem(page, '#app-content.tc-app--dashboard .tc-dashboard-kpi', 'min-height', 8);
		await pin(page, '#app-content.tc-app--dashboard .tc-dashboard-kpi', 'padding-bottom', '16px');
		// FM-04: the dominant card system's header chrome (visible on the
		// dashboard at every breakpoint; the KB page only renders bodies).
		await pin(page, '.helpdesk-card__header:visible', 'padding-top', '16px');
		await pin(page, '.helpdesk-card__header:visible', 'gap', '16px');
		await pinRem(page, '.helpdesk-card__title:visible', 'font-size', 1.125);
	});
});

test.describe('Density contract — staff cards, scope strip, controls', () => {
	test.beforeEach(async ({ page }) => {
		await ensureAuthenticated(page);
	});

	test('ATLAS_DENSITY_CONTRACT tickets list chrome (FM-01/02)', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/tickets`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		await pin(page, '.tc-page-header', 'margin-bottom', '16px');
		// FM-02: pack-verbatim scope strip padding + gap.
		await pin(page, '.tc-scope-strip', 'padding-top', '8px');
		await pin(page, '.tc-scope-strip', 'padding-left', '12px');
		await pin(page, '.tc-scope-strip', 'gap', '8px');
	});

	test('ATLAS_DENSITY_CONTRACT card systems (FM-04)', async ({ page }) => {
		// Pin each card family where its base rule is actually in effect:
		// settings/transfer renders a plain .tc-card (the KB article cards
		// zero the outer padding and pad the inner __body instead).
		await page.goto(`${BASE}/index.php/apps/ticketcheck/settings/transfer`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		await pin(page, '.tc-card:visible', 'padding-top', '16px');

		// KB index renders the dominant .helpdesk-card__body visibly at
		// desktop width (the tickets list only shows its mobile mirror).
		await page.goto(`${BASE}/index.php/apps/ticketcheck/kb`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		await pinNotRoomy(page, '.helpdesk-card__body:visible', 'padding-top', '16px', ['8px', '16px']);
		await pin(page, '.tc-card__body:visible', 'padding-top', '16px');

		// FM-04/NN-06: the .tc-modal__dialog node is JS-mounted only while a
		// dialog is open. Prove the cascade value on a live page without
		// opening a destructive dialog (the armor specs cover the real mount).
		const dialogPadding = await page.evaluate(() => {
			const node = document.createElement('div');
			node.className = 'tc-modal__dialog';
			document.body.appendChild(node);
			const value = getComputedStyle(node).paddingTop;
			node.remove();
			return value;
		});
		expect(dialogPadding, '.tc-modal__dialog must be compacted at the top-layer scope').toBe('16px');
	});

	test('ATLAS_DENSITY_CONTRACT create form controls (FM-08)', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/tickets/create`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		// FM-08: family recipe space-2/4, 44px floor untouched.
		await pinNotRoomy(page, 'input.helpdesk-form-control', 'padding-top', '8px', ['4px', '8px']);
		await pinNotRoomy(page, 'input.helpdesk-form-control', 'padding-left', '16px', ['8px', '16px']);
		await pin(page, 'input.helpdesk-form-control', 'min-height', '44px');
		await pinNotRoomy(page, '.helpdesk-btn', 'padding-left', '16px', ['8px', '16px']);
		await pin(page, '.helpdesk-btn', 'min-height', '44px');
	});

	test('ATLAS_DENSITY_CONTRACT ticket detail header (FM-07)', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/tickets`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		// Row href is the canonical detail URL (table rows carry
		// data-list-row-href; the mobile mirror duplicates it).
		const row = page.locator('[data-list-row-href]:visible').first();
		if (!(await row.count())) {
			test.skip(true, 'No ticket row to open');
		}
		const href = await row.getAttribute('data-list-row-href');
		await page.goto(`${BASE}/index.php${href}`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		await pin(page, '.ticket-detail-header', 'padding-top', '16px');
		await pin(page, '.ticket-detail-header', 'margin-bottom', '24px');
		// No template currently renders `.ticket-detail-header__title` (staff
		// detail uses .tc-page-header; portal detail has no __title), so the
		// fs-xl substitution has no rendered surface to pin yet.
	});

	test('ATLAS_DENSITY_CONTRACT kanban chrome (FM-06)', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/tickets/kanban`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		// FM-06: columns and card list at the compact rhythm.
		await pin(page, '.tc-kanban__cards', 'padding-top', '12px');
		await pin(page, '.tc-kanban__cards', 'gap', '12px');
	});

	test('ATLAS_DENSITY_CONTRACT settings rhythm (FM-09)', async ({ page }) => {
		await page.goto(`${BASE}/index.php/apps/ticketcheck/settings/access`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);

		// FM-09: settings preview rhythm at space-4 (the local space-5s that
		// the entity sweep converges).
		await pin(page, '.settings-app-access-preview__stats', 'margin-bottom', '16px');
		await pin(page, '.settings-app-access-preview__columns', 'gap', '16px');
	});
});

test.describe('Density contract — guest portal (shared chrome)', () => {
	test.use({ storageState: resolveGuestStorageState() });

	test('ATLAS_DENSITY_CONTRACT portal header + create card (FM-01/04)', async ({ page }) => {
		await page.goto(`${BASE}/apps/ticketcheck/portal`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		if (!(await page.locator('.tc-page-header').count())) {
			// Portal storage state can expire; the staff leg still covers the
			// shared chrome. Never silently pass a login page.
			test.skip(true, 'Portal guest session not authenticated (expired storage state)');
		}
		await pin(page, '.tc-page-header', 'margin-bottom', '16px');

		await page.goto(`${BASE}/apps/ticketcheck/portal/tickets/create`, { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		if (!(await page.locator('.helpdesk-card__body').count())) {
			test.skip(true, 'Portal guest session not authenticated (expired storage state)');
		}
		await pinNotRoomy(page, '.helpdesk-card__body:visible', 'padding-top', '16px', ['8px', '16px']);
	});
});
