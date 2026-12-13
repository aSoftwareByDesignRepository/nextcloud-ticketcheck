// @ts-check
/**
 * FOCUS_PRESERVATION_CONTRACT — ticketcheck permanent harness.
 *
 * Exercises the synced shared focus-rescue observer with DOM surgery on the
 * real app shell, independent of ticket fixtures. The observer reacts to
 * mutation records, so clone/wipe/re-add probes the same machinery a real
 * list re-render uses.
 */
const { test } = require('@playwright/test');
const {
	assertRebuildPreservesFocus,
	assertLeaveThenWipeDoesNotSteal,
	assertInterimDecoyDoesNotEndRescue,
	assertUniqueLandmarks,
} = require('../../_shared/e2e/focus-preservation-contract.js');
const { ensureAuthenticated } = require('./helpers/auth-guard');

const FOCUSABLE = ['button', 'summary', 'a[href]', 'input:not([type="hidden"])', 'select', 'textarea', '[tabindex]:not([tabindex="-1"])']
	.map((s) => `#tc-main-content ${s}`).join(', ');
const SURGERY_CONTAINER = `a.closest('ul, ol, tbody, [role="list"], [role="group"], .helpdesk-card, .tc-card, form') || a.parentElement`;
const REBUILD = `(() => {
	const a = document.activeElement;
	const container = ${SURGERY_CONTAINER};
	const clone = container.cloneNode(true);
	container.replaceWith(clone);
	return true;
})()`;

test.describe('FOCUS_PRESERVATION_CONTRACT', () => {
	test.beforeEach(async ({ page }) => {
		await page.setViewportSize({ width: 1280, height: 900 });
		await page.goto('/apps/ticketcheck/tickets', { waitUntil: 'domcontentloaded' });
		await ensureAuthenticated(page);
		await page.waitForSelector('#tc-main-content', { timeout: 30_000 });
		await page.waitForTimeout(500);
	});

	test('rebuild under focus rescues to rebuilt equivalent (never body)', async ({ page }) => {
		await assertRebuildPreservesFocus(page, {
			target: FOCUSABLE,
			rebuild: () => page.evaluate(REBUILD),
		});
	});

	test('genuine leave then wipe does not steal focus back', async ({ page }) => {
		await assertLeaveThenWipeDoesNotSteal(page, {
			target: FOCUSABLE,
			leave: async () => {
				await page.mouse.click(10, 8);
				await page.waitForTimeout(150);
			},
			rebuild: () => page.evaluate(REBUILD),
		});
	});

	test('interim decoy inside wiped hood does not end the rescue', async ({ page }) => {
		const sig = await page.evaluate(`(() => {
			const el = document.querySelector(${JSON.stringify(FOCUSABLE)});
			if (!el) return null;
			el.focus();
			return el.getAttribute('aria-label') || (el.textContent || '').trim().slice(0, 80);
		})()`);
		test.skip(!sig, 'no focusable target in main content');
		await assertInterimDecoyDoesNotEndRescue(page, {
			target: FOCUSABLE,
			wipe: () => page.evaluate(`(() => {
				const a = document.activeElement;
				const container = ${SURGERY_CONTAINER};
				window.__probeClone = container.cloneNode(true);
				window.__probeContainer = container;
				container.textContent = '';
				return true;
			})()`),
			paintInterim: () => page.evaluate(`(() => {
				const decoy = document.createElement('button');
				decoy.textContent = 'Loading…';
				decoy.setAttribute('aria-label', 'probe decoy');
				window.__probeContainer.appendChild(decoy);
				return true;
			})()`),
			rebuild: () => page.evaluate(`(() => {
				window.__probeContainer.replaceChildren(...Array.from(window.__probeClone.childNodes));
				return true;
			})()`),
			expectSignature: sig,
		});
	});

	test('landmark uniqueness: no in-app banner, no top-level footer', async ({ page }) => {
		await assertUniqueLandmarks(page);
	});
});
