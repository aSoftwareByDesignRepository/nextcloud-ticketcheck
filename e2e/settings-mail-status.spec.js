// @ts-check
/**
 * PM-08 mail-diagnostics events table: rendered regression proof for the
 * family mobile-card contract. The fixture row is unique per worker (never
 * Date.now alone) and is deleted in finally, so parallel viewport projects
 * may run this spec concurrently on the shared dev instance.
 */
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { test, expect } = require('@playwright/test');
const { ensureAuthenticated } = require('./helpers/auth-guard');
const { db, sqlString } = require('./helpers/db');

const MAIL_STATUS_URL = '/apps/ticketcheck/settings/mail-status';

function seedDiagnosticsEvent() {
	const run = `${Date.now().toString(36)}-${process.pid.toString(36)}-${crypto.randomBytes(5).toString('hex')}`;
	const hash = `atlas-ms-${run}`.slice(0, 64);
	const action = `atlas_ms_${crypto.randomBytes(8).toString('hex')}`; // 25 chars — fits the 32-char action column
	// A maximum-length unbroken machine code is deliberate: mobile cards must
	// wrap it inside the viewport instead of re-creating a horizontal scroll trap.
	const reason = `fixture_reason_${crypto.randomBytes(24).toString('hex')}`.padEnd(64, 'x').slice(0, 64);
	const messageId = `${hash}@example.invalid`;
	const from = `${hash}@example.invalid`;
	db(`INSERT INTO oc_helpdesk_inbound_msgs
		(mailbox_id, uid, uidvalidity, msg_hash, message_id, from_addr, customer_addr, subject,
		 channel, action, attempts, error, received_at, created_at, updated_at)
		VALUES
		('default', 0, 0, ${sqlString(hash)}, ${sqlString(messageId)}, ${sqlString(from)}, NULL,
		 'atlas mail-status geometry fixture', 'imap', ${sqlString(action)}, 0, ${sqlString(reason)},
		 NOW(), NOW(), NOW())`);
	return { hash, action };
}

function cleanupDiagnosticsEvent(hash) {
	db(`DELETE FROM oc_helpdesk_inbound_msgs WHERE msg_hash = ${sqlString(hash)}`);
}

async function proofShot(page, width, projectName) {
	const dir = process.env.TC_MAILSTATUS_PROOF_DIR;
	if (!dir) {
		return;
	}
	fs.mkdirSync(dir, { recursive: true });
	await page.screenshot({
		path: path.join(dir, `mail-status-events-${projectName}-${width}px.png`),
		fullPage: false,
	});
}

test.describe('/settings/mail-status events table', () => {
	test('uses desktop table semantics and labeled mobile cards without horizontal overflow', async ({ page }) => {
		const fixture = seedDiagnosticsEvent();
		try {
			await page.goto(MAIL_STATUS_URL, { waitUntil: 'domcontentloaded' });
			await ensureAuthenticated(page);
			await expect(page.locator('#settings-mail-status-heading')).toBeVisible();

			const table = page.locator('#mail-status-events');
			await expect(table).toBeVisible();
			const rowIndex = await table.locator('tbody tr').evaluateAll(
				(rows, marker) => rows.findIndex((row) => (row.textContent || '').includes(marker)),
				fixture.action,
			);
			expect(rowIndex, 'unique seeded diagnostics event rendered').toBeGreaterThanOrEqual(0);
			const row = table.locator('tbody tr').nth(rowIndex);
			await expect(row.locator('td[data-cell]')).toHaveCount(7);

			const reports = [];
			for (const width of [320, 375, 768, 1024, 1200, 1280, 1440]) {
				await page.setViewportSize({ width, height: 760 });
				await row.scrollIntoViewIfNeeded();
				await page.waitForTimeout(80);
				const report = await row.evaluate((tr) => {
					const tableEl = tr.closest('table');
					const doc = document.documentElement;
					const cells = Array.from(tr.querySelectorAll('td'));
					const trBox = tr.getBoundingClientRect();
					const tableBox = tableEl ? tableEl.getBoundingClientRect() : { right: 0, width: 0 };
					return {
						tableDisplay: tableEl ? getComputedStyle(tableEl).display : '',
						rowDisplay: getComputedStyle(tr).display,
						theadPosition: tableEl && tableEl.tHead ? getComputedStyle(tableEl.tHead).position : '',
						cellCount: cells.length,
						labeledCellCount: cells.filter((td) => (td.getAttribute('data-cell') || '').trim() !== '').length,
						beforeContents: cells.map((td) => getComputedStyle(td, '::before').content),
						docScrollWidth: doc.scrollWidth,
						docClientWidth: doc.clientWidth,
						rowScrollWidth: tr.scrollWidth,
						rowClientWidth: tr.clientWidth,
						tableScrollWidth: tableEl ? tableEl.scrollWidth : 0,
						tableClientWidth: tableEl ? tableEl.clientWidth : 0,
						rowRight: trBox.right,
						tableRight: tableBox.right,
						viewport: window.innerWidth,
					};
				});
				report.width = width;
				reports.push(report);

				expect(report.cellCount, `${width}px: seven rendered diagnostic cells`).toBe(7);
				expect(report.labeledCellCount, `${width}px: every cell carries a localized card label`).toBe(7);
				expect(report.docScrollWidth, `${width}px: no document horizontal scroll`).toBeLessThanOrEqual(width);
				// With the fixture admin navigation open, viewports through 1024px leave
				// less than 768px of table container width; 1200px and wider cross it.
				const expectCards = width <= 1024;
				if (expectCards) {
					expect(report.tableDisplay, `${width}px: table collapses off desktop table layout in a narrow container`).toBe('block');
					expect(report.rowDisplay, `${width}px: event row is a card grid`).toBe('grid');
					expect(report.theadPosition, `${width}px: native header is visually hidden`).toBe('absolute');
					for (const content of report.beforeContents) {
						expect(content, `${width}px: data-cell label is painted by the card recipe`).not.toBe('none');
						expect(content, `${width}px: data-cell label is non-empty`).not.toBe('""');
					}
					expect(report.rowScrollWidth, `${width}px: card row contents do not overflow`).toBeLessThanOrEqual(report.rowClientWidth + 1);
					expect(report.rowRight, `${width}px: card row stays inside the viewport`).toBeLessThanOrEqual(width + 1);
				} else {
					expect(report.tableDisplay, `${width}px: wide-container desktop table semantics preserved`).toBe('table');
					expect(report.rowDisplay, `${width}px: desktop row semantics preserved`).toBe('table-row');
					expect(report.theadPosition, `${width}px: desktop header remains in normal flow`).not.toBe('absolute');
					expect(report.tableScrollWidth, `${width}px: desktop table contents do not overflow`).toBeLessThanOrEqual(report.tableClientWidth + 1);
					expect(report.rowRight, `${width}px: desktop row stays inside the viewport`).toBeLessThanOrEqual(width + 1);
				}
				await proofShot(page, width, test.info().project.name);
			}
			console.log(`mailstatus-geometry ${JSON.stringify(reports)}`);
		} finally {
			cleanupDiagnosticsEvent(fixture.hash);
		}
	});
});
