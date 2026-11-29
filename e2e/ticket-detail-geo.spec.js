// @ts-check
/**
 * TICKET_DETAIL_GEO_CONTRACT — geo-maps spec §10 ticketcheck leg:
 * a ticket carrying geo_lat/geo_lng + source_ref (as the DefectCheck
 * facade writes them) renders the geo block (Leaflet viewer + OSM link)
 * and the "Source: defect report" backlink into defectcheck's ?ref=
 * deep link. The description renderer linkifies URLs.
 *
 * Seed is a direct row insert — the defectcheck→ticketcheck write path
 * is covered by the defectcheck e2e + facade unit tests; this leg pins
 * the render surface.
 */
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const { resolve } = require('path');
const { skipIfLoginPage } = require('./helpers/auth-guard');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://127.0.0.1:8081').replace(/\/$/, '');
const nextcloudRoot = resolve(__dirname, '../..');
const SOURCE_REF = 'DFC-E2E-' + Math.random().toString(36).slice(2, 8).toUpperCase();

function sql(stmt) {
	execFileSync(
		'docker',
		['compose', 'exec', '-T', 'mariadb', 'bash', '-lc',
			'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" nextcloud'],
		{ cwd: nextcloudRoot, input: stmt, encoding: 'utf8', timeout: 60_000 },
	);
}

test.describe('TICKET_DETAIL_GEO_CONTRACT', () => {
	let ticketId = 0;

	test('geo block + defect-report backlink + linkified description', async ({ page }, testInfo) => {
		// Same-millisecond Date.now() collides across parallel projects —
		// workerIndex makes the seeded ticket_number unique per worker.
		const number = 'HD-E2E-' + Date.now().toString().slice(-6) + testInfo.workerIndex;
		sql(
			`INSERT INTO oc_helpdesk_tickets` +
			` (ticket_number, title, description, customer_email, customer_name, category, priority, status,` +
			` created_at, updated_at, created_by, geo_lat, geo_lng, source_ref)` +
			` VALUES ('${number}', 'E2E geo ticket',` +
			` 'See https://example.org/plan for the survey.',` +
			` 'e2e@example.org', 'E2E Reporter', 'general', 'normal', 'new',` +
			` NOW(), NOW(), 'atlas_e2e_admin', 52.3935210, 13.0566070, '${SOURCE_REF}')`,
		);
		ticketId = Number(
			execFileSync(
				'docker',
				['compose', 'exec', '-T', 'mariadb', 'bash', '-lc',
					`mariadb -u root -p"$MYSQL_ROOT_PASSWORD" nextcloud -N -e "SELECT id FROM oc_helpdesk_tickets WHERE ticket_number='${number}'"`],
				{ cwd: nextcloudRoot, encoding: 'utf8', timeout: 60_000 },
			).trim(),
		);
		expect(ticketId).toBeGreaterThan(0);

		await page.goto(`${BASE}/apps/ticketcheck/tickets/${ticketId}`, { waitUntil: 'domcontentloaded' });
		await skipIfLoginPage(page);

		// Geo block: Leaflet mounts into the viewer host; coords + OSM link present.
		const geoBlock = page.locator('.tc-geo-block');
		await expect(geoBlock).toBeVisible();
		await expect(geoBlock.locator('.leaflet-container')).toBeVisible({ timeout: 20_000 });
		const osmLink = geoBlock.locator('a[href*="openstreetmap.org/?mlat="]');
		await expect(osmLink).toBeVisible();
		await expect(osmLink).toHaveAttribute('href', /mlat=52\.393521.*mlon=13\.056607/);

		// Backlink → defectcheck deep link carrying the source ref.
		const backlink = page.locator('a[href*="/apps/defectcheck/reports?ref="]');
		await expect(backlink).toBeVisible();
		await expect(backlink).toHaveAttribute('href', new RegExp(`ref=${encodeURIComponent(SOURCE_REF)}`));

		// Linkify: the URL in the description is a real anchor, escaped elsewhere.
		const descLink = page.locator('.ticket-detail-description a[href="https://example.org/plan"], a[href="https://example.org/plan"]');
		await expect(descLink.first()).toBeVisible();
	});
});
