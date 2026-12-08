// @ts-check
/**
 * Atlas UI invariants — shared-contract coverage for ticketcheck web surfaces.
 *
 * Wires nextcloud/apps/_shared/e2e/atlas-ui-invariants.js onto representative
 * surfaces. Covered classes: a11y-dom (icon-only names, <24px targets,
 * focusable-in-aria-hidden, unannounced error callouts), stored-xss (ticket
 * title payload rendered on /tickets + /tickets/{id}), console errors, raw
 * i18n keys, n+1 request count, mutation->surface freshness, double-submit
 * on the create form, form-survival on forced 5xx.
 *
 * Runs in both configured projects (1280 + 320 widths) unless noted.
 */
const { test, expect } = require('@playwright/test');
const {
	ATLAS_XSS_PAYLOADS,
	assertA11yDom,
	assertNoConsoleErrors,
	assertNoDuplicateSubmit,
	assertNoInjection,
	assertNoRawI18nKeys,
	assertSurfaceFresh,
	assertFormSurvivesFailure,
	countApiRequests,
	trackConsoleErrors,
} = require('../../_shared/e2e/atlas-ui-invariants');
const { ensureAuthenticated } = require('./helpers/auth-guard');
const { resolveGuestStorageState } = require('./helpers/guest-storage');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
const APP = `${BASE}/index.php/apps/ticketcheck`;
const CONTENT = '#tc-main-content';
const RUNID = `tck-ui-inv-${Date.now()}`;
const REQUIRE_AUTH = /^(1|true|yes)$/i.test(process.env.E2E_REQUIRE_AUTH || '');

/**
 * WCAG 2.5.8 note: native checkbox/radio inputs render ~19px — under the 24px
 * minimum — but every one sits inside a <label> (.helpdesk-form-checkbox /
 * .tc-filter-checkbox / .portal-filter-checkbox) whose own box is ≥44px
 * (--tc-touch-min) and forwards the click to the input. The label IS the
 * conforming target; the bare <input> rect alone is not the hit surface.
 * Deliberate exemption — do not allowlist anything else here.
 */
const LABEL_WRAPPED_INPUTS = '.helpdesk-form-checkbox, .tc-filter-checkbox, .portal-filter-checkbox';

/** E2E_REQUIRE_AUTH=1 (set in e2e/.env): missing creds must fail, not skip. */
function requireCreds(envName, hint) {
	if (process.env[envName]) {
		return;
	}
	if (REQUIRE_AUTH) {
		throw new Error(`E2E_REQUIRE_AUTH=1 but ${envName} is unset — ${hint}`);
	}
	test.skip(true, `Set ${hint}`);
}

/** session-cookie call through the app's real API client (CSRF handled). */
const apiCall = (page, method, p, body) => page.evaluate(
	async ([m, pp, b]) => {
		try {
			return { ok: true, data: await window.TicketCheckApi[m](pp, b) };
		} catch (e) {
			return { ok: false, status: e.status, message: e.message, payload: e.payload };
		}
	},
	[method, p, body],
);

const gotoApp = async (page, url) => {
	await page.goto(url, { waitUntil: 'domcontentloaded' });
	await ensureAuthenticated(page);
};

test.describe('ticketcheck UI invariants (atlas-ui-invariants)', () => {
	test.beforeEach(async () => {
		requireCreds('E2E_USER', 'E2E_USER + E2E_PASSWORD in e2e/.env');
	});

	for (const [label, url] of [
		['tickets-list', `${APP}/tickets`],
		['ticket-create', `${APP}/tickets/create`],
	]) {
		test(`a11y-dom sweep /${label}`, async ({ page }) => {
			await gotoApp(page, url);
			const findings = await assertA11yDom(page, { content: CONTENT, sizeAllow: LABEL_WRAPPED_INPUTS });
			expect(findings, `a11y-dom findings on /${label}:\n${findings.join('\n')}`).toEqual([]);
		});

		test(`console errors + raw i18n keys /${label}`, async ({ page }) => {
			const errs = trackConsoleErrors(page);
			await gotoApp(page, url);
			assertNoConsoleErrors(errs, { allow: [/favicon/] });
			await assertNoRawI18nKeys(page, { content: CONTENT });
		});
	}

	test('n+1: /tickets issues a bounded number of app API requests', async ({ page }) => {
		const hits = await countApiRequests(page, async () => {
			await gotoApp(page, `${APP}/tickets`);
			await page.waitForLoadState('networkidle').catch(() => {});
		}, '/apps/ticketcheck/api/');
		expect(
			hits.length,
			`tickets list fired ${hits.length} app API requests (N+1 suspect): ${hits.map((h) => `${h.method} ${h.url}`).join(' | ')}`,
		).toBeLessThanOrEqual(10);
	});

	test('freshness: created ticket shows on /tickets without manual reload', async ({ page }) => {
		const title = `${RUNID} fresh`;
		await gotoApp(page, `${APP}/guests`); // any authed surface to init TicketCheckApi
		const created = await apiCall(page, 'post', '/apps/ticketcheck/tickets', {
			title, description: `${RUNID} freshness probe`,
		});
		expect(created.ok, `create failed: ${created.message}`).toBeTruthy();
		const tid = created.data?.ticket?.id || created.data?.ticket_id;
		try {
			await assertSurfaceFresh(page, {
				content: CONTENT,
				mutate: async () => {}, // mutation already performed via API
				visit: () => page.goto(`${APP}/tickets`, { waitUntil: 'domcontentloaded' }),
				expect: { present: title },
			});
		} finally {
			if (tid) await apiCall(page, 'del', `/apps/ticketcheck/tickets/${tid}`);
		}
	});

	test('stored-xss: payload ticket title renders escaped on list + detail', async ({ page }) => {
		await gotoApp(page, `${APP}/guests`);
		const title = `${RUNID} ${ATLAS_XSS_PAYLOADS[0]}${ATLAS_XSS_PAYLOADS[2]}`;
		const created = await apiCall(page, 'post', '/apps/ticketcheck/tickets', {
			title, description: `${RUNID} xss probe`,
		});
		expect(created.ok, `create failed: ${created.message}`).toBeTruthy();
		const tid = created.data?.ticket?.id || created.data?.ticket_id;
		expect(tid).toBeTruthy();
		try {
			await page.goto(`${APP}/tickets`, { waitUntil: 'domcontentloaded' });
			await assertNoInjection(page);
			await page.goto(`${APP}/tickets/${tid}`, { waitUntil: 'domcontentloaded' });
			await assertNoInjection(page);
		} finally {
			await apiCall(page, 'del', `/apps/ticketcheck/tickets/${tid}`);
		}
	});

	test('double-submit: rapid create submits at most one write', async ({ page }, testInfo) => {
		await gotoApp(page, `${APP}/tickets/create`);
		// project name in the title keeps the persisted-row lookup unique when
		// both viewport projects run the same millisecond RUNID concurrently.
		const title = `${RUNID} dblsubmit ${testInfo.project.name}`;
		await page.locator('#title').fill(title);
		await page.locator('#description').fill(`${RUNID} double submit probe`);
		// native project select is aria-hidden behind the combobox — pick the
		// first real option so client validation sees a project.
		const projectValue = await page.$eval('#project_id', (el) => {
			const opt = Array.from(/** @type {HTMLSelectElement} */ (el).options).find((o) => o.value !== '');
			if (opt) {
				/** @type {HTMLSelectElement} */ (el).value = opt.value;
				el.dispatchEvent(new Event('change', { bubbles: true }));
			}
			return opt ? opt.value : '';
		});
		expect(projectValue, 'create form exposed no selectable project').not.toEqual('');

		let createdId = null;
		try {
			await assertNoDuplicateSubmit(page, {
				mutatingUrl: /\/apps\/ticketcheck\/tickets$/,
				method: 'POST',
				// first click may trigger a successful submit + redirect; the
				// second click must not block on navigation (or die on a
				// detached/disabled button — that IS the dedup behaviour).
				submit: () => page.locator('#ticket-form-submit').click({ noWaitAfter: true, timeout: 10000 }).catch(() => {}),
			});
			// Durable postcondition: the create succeeded AND persisted. The
			// success path redirects to /tickets/{id} 400ms after the promise
			// resolves — the id in the URL is race-free where the POST response
			// body is not (observed chromium-320 flake: write landed, response
			// body unread post-navigation → leaked row + false failure).
			// No redirect = validation blocked both clicks = invariant theater.
			await page.waitForURL(/\/apps\/ticketcheck\/tickets\/\d+/, { timeout: 5000 }).catch(() => {});
			const redirectMatch = page.url().match(/\/apps\/ticketcheck\/tickets\/(\d+)/);
			createdId = redirectMatch ? parseInt(redirectMatch[1], 10) : null;
			expect(createdId, `expected one create to reach the server (no ticket-detail redirect; landed on ${page.url()})`).toBeTruthy();
			const row = await apiCall(page, 'get', `/apps/ticketcheck/api/tickets/${createdId}`);
			expect(
				row.ok && row.data && row.data.title === title,
				`persisted ticket ${createdId} did not re-read with title "${title}": ${JSON.stringify(row.data && row.data.title)}`,
			).toBeTruthy();
		} finally {
			if (createdId) await apiCall(page, 'del', `/apps/ticketcheck/tickets/${createdId}`);
		}
	});

	test('dashboard setup action cards keep gap-owned grid geometry', async ({ page }) => {
		await gotoApp(page, `${APP}/dashboard`);
		// The geometry contract must not depend on a pristine instance (a shared
		// seeded dev instance usually already has customers/projects). Inject the
		// same two-card setup component into the live app shell so the CSS is
		// measured under the real Nextcloud cascade instead of silently skipping.
		await page.evaluate(() => {
			const target = document.querySelector('#tc-main-content') || document.querySelector('#app-content');
			target.insertAdjacentHTML('afterbegin', `
				<details class="tc-quick-start helpdesk-card helpdesk-card--highlighted helpdesk-dashboard-setup helpdesk-mb-md" open>
					<summary class="tc-quick-start__summary"><span class="tc-quick-start__title">Setup fixture</span></summary>
					<div class="helpdesk-card__body tc-quick-start__body">
						<p class="helpdesk-text-muted helpdesk-dashboard-setup__intro">Create the prerequisite records first.</p>
						<div class="helpdesk-dashboard-setup__actions tc-quick-start__steps" data-atlas-setup-grid-fixture>
							<a href="#" class="helpdesk-card helpdesk-card--interactive helpdesk-quick-action-card helpdesk-dashboard-setup__action">
								<div class="helpdesk-card__body"><div class="helpdesk-dashboard-metric-row">
									<span class="helpdesk-dashboard-metric-icon helpdesk-dashboard-metric-icon--neutral helpdesk-dashboard-metric-icon--accent" aria-hidden="true"><svg width="20" height="20"></svg></span>
									<div class="helpdesk-dashboard-metric-content"><div class="helpdesk-dashboard-metric-label">Create first customer</div><div class="helpdesk-dashboard-metric-meta">Step 1: Add a customer organization or contact person.</div></div>
								</div></div>
							</a>
							<a href="#" class="helpdesk-card helpdesk-card--interactive helpdesk-quick-action-card helpdesk-dashboard-setup__action">
								<div class="helpdesk-card__body"><div class="helpdesk-dashboard-metric-row">
									<span class="helpdesk-dashboard-metric-icon helpdesk-dashboard-metric-icon--neutral helpdesk-dashboard-metric-icon--accent" aria-hidden="true"><svg width="20" height="20"></svg></span>
									<div class="helpdesk-dashboard-metric-content"><div class="helpdesk-dashboard-metric-label">Create first project</div><div class="helpdesk-dashboard-metric-meta">Step 2: Add a project that tickets can belong to.</div></div>
								</div></div>
							</a>
						</div>
					</div>
				</details>`);
		});

		const geometry = await page.locator('[data-atlas-setup-grid-fixture]').evaluate((grid) => {
			const gcs = getComputedStyle(grid);
			const section = grid.closest('.helpdesk-dashboard-setup');
			const gr = grid.getBoundingClientRect();
			const sr = section ? section.getBoundingClientRect() : gr;
			return {
				columns: gcs.gridTemplateColumns,
				rowGap: parseFloat(gcs.rowGap || '0'),
				grid: { left: gr.left, right: gr.right, top: gr.top, bottom: gr.bottom },
				section: { left: sr.left, right: sr.right, top: sr.top, bottom: sr.bottom },
				cards: [...grid.children].map((el) => {
					const r = el.getBoundingClientRect();
					const cs = getComputedStyle(el);
					return {
						left: r.left,
						right: r.right,
						top: r.top,
						bottom: r.bottom,
						width: r.width,
						height: r.height,
						marginTop: parseFloat(cs.marginTop || '0'),
					};
				}),
			};
		});
		expect(geometry.cards.length, 'setup fixture did not render both action cards').toBe(2);
		const [first, second] = geometry.cards;
		for (const card of geometry.cards) {
			expect(card.marginTop, `grid item margin must not add a second spacing owner: ${JSON.stringify(geometry)}`).toBeLessThanOrEqual(1);
			expect(card.right, `card escapes its grid/section horizontally: ${JSON.stringify(geometry)}`).toBeLessThanOrEqual(Math.min(geometry.grid.right, geometry.section.right) + 1);
			expect(card.bottom, `card escapes its setup section vertically: ${JSON.stringify(geometry)}`).toBeLessThanOrEqual(geometry.section.bottom + 1);
		}

		const columnCount = geometry.columns.split(/\s+/).filter(Boolean).length;
		if (columnCount > 1) {
			expect(Math.abs(first.top - second.top), `same-row setup cards are vertically staggered: ${JSON.stringify(geometry)}`).toBeLessThanOrEqual(2);
			expect(Math.abs(first.bottom - second.bottom), `same-row setup cards do not share their bottom edge: ${JSON.stringify(geometry)}`).toBeLessThanOrEqual(2);
		} else {
			expect(Math.abs(first.left - second.left), `stacked setup cards do not share their left edge: ${JSON.stringify(geometry)}`).toBeLessThanOrEqual(1);
			const actualGap = second.top - first.bottom;
			expect(Math.abs(actualGap - geometry.rowGap), `stacked setup cards use margin + gap double spacing (actual ${actualGap}px, grid gap ${geometry.rowGap}px): ${JSON.stringify(geometry)}`).toBeLessThanOrEqual(2);
		}
	});

	test('form survives server 5xx: values retained + error rendered', async ({ page }) => {
		await gotoApp(page, `${APP}/tickets/create`);
		await assertFormSurvivesFailure(page, {
			failUrl: /\/apps\/ticketcheck\/tickets$/,
			method: 'POST',
			fields: {
				'#title': `${RUNID} survives`,
				'#description': `${RUNID} keep me on failure`,
			},
			submit: async () => {
				await page.$eval('#project_id', (el) => {
					const opt = Array.from(/** @type {HTMLSelectElement} */ (el).options).find((o) => o.value !== '');
					if (opt) {
						/** @type {HTMLSelectElement} */ (el).value = opt.value;
						el.dispatchEvent(new Event('change', { bubbles: true }));
					}
				});
				await page.locator('#ticket-form-submit').click();
			},
			// app toast container (.tc-toast--error, role=alert) or the form
			// error summary — either is a rendered, announced error.
			errorSel: '.tc-toast--error, .oc-notification, .toastify, #ticket-form-errors:not([hidden])',
		});
	});
});

test.describe('ticketcheck UI invariants — guest portal', () => {
	test.use({ storageState: resolveGuestStorageState() });

	test.beforeEach(async () => {
		requireCreds('E2E_GUEST_USER', 'E2E_GUEST_USER + E2E_GUEST_PASSWORD in e2e/.env');
	});

	test('a11y-dom sweep /portal', async ({ page }) => {
		await gotoApp(page, `${APP}/portal`);
		const findings = await assertA11yDom(page, { content: CONTENT, sizeAllow: LABEL_WRAPPED_INPUTS });
		expect(findings, `a11y-dom findings on /portal:\n${findings.join('\n')}`).toEqual([]);
	});

	test('console errors + raw i18n keys /portal', async ({ page }) => {
		const errs = trackConsoleErrors(page);
		await gotoApp(page, `${APP}/portal`);
		assertNoConsoleErrors(errs, { allow: [/favicon/] });
		await assertNoRawI18nKeys(page, { content: CONTENT });
	});
});
