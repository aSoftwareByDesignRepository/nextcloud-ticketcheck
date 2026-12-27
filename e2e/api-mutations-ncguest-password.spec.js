const { test, expect, request } = require('@playwright/test');
const { ensureAuthenticated } = require('./helpers/auth-guard');
const { resolveStorageStateFor } = require('./helpers/guest-storage');
const { apiCall } = require('./helpers/durable-fixtures');

const BASE = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
const PORTAL_HOME = `${BASE}/index.php/apps/ticketcheck/portal`;

/**
 * Shared-account mutation proof, serialized in STATEFUL_SPECS. This uses the
 * unaliased NC-guest fixture (`tkcguest` by default): the change-password
 * endpoint deliberately refuses migration-aliased NC guests such as e2e_guest,
 * so reusing the OTP/alias guest persona here would be a false product failure.
 */
test.describe('Durable mutations — NC guest account context', () => {
	test.use({ storageState: resolveStorageStateFor('ncguest') });

	test.beforeEach(async ({ page }) => {
		await page.goto(PORTAL_HOME);
		await ensureAuthenticated(page);
	});

	test('NC guest password change → new creds authenticate → exact restore', async ({ page }) => {
		test.setTimeout(120_000);
		const user = process.env.E2E_NCGUEST_USER || 'tkcguest';
		const oldPw = process.env.E2E_NCGUEST_PASSWORD;
		if (!oldPw) {
			throw new Error('E2E_NCGUEST_PASSWORD is required for the serialized NC-guest password proof');
		}
		const newPw = `Atlas-${Math.random().toString(36).slice(2)}-${Date.now()}!aB`;

		const change = await apiCall(page, 'post', '/apps/ticketcheck/portal/change-password', {
			current_password: oldPw, new_password: newPw,
		});
		expect(change.ok, `change-password failed: ${change.message}`).toBeTruthy();
		expect(change.data.success).toBe(true);

		try {
			// Durable postcondition: the new password must authenticate via the
			// OCS API from a fresh context (no session cookies — pure credential
			// check, and avoids login-form brute-force throttle accumulating).
			const anon = await request.newContext();
			try {
				const verify = await anon.get(`${BASE}/ocs/v2.php/cloud/user`, {
					headers: {
						'OCS-APIRequest': 'true',
						Authorization: `Basic ${Buffer.from(`${user}:${newPw}`).toString('base64')}`,
					},
				});
				expect(verify.status(), 'new password must authenticate').toBe(200);
			} finally {
				await anon.dispose();
			}
		} finally {
			// Restore the fixture password no matter how verification went. The
			// seeded password is the only acceptable end state for sibling runs.
			const restore = await apiCall(page, 'post', '/apps/ticketcheck/portal/change-password', {
				current_password: newPw, new_password: oldPw,
			});
			expect(restore.ok, `restore failed: ${restore.message} — fixture holds a random password`).toBeTruthy();
			const restored = await request.newContext();
			try {
				const verifyRestore = await restored.get(`${BASE}/ocs/v2.php/cloud/user`, {
					headers: {
						'OCS-APIRequest': 'true',
						Authorization: `Basic ${Buffer.from(`${user}:${oldPw}`).toString('base64')}`,
					},
				});
				expect(verifyRestore.status(), 'restored fixture password must authenticate').toBe(200);
			} finally {
				await restored.dispose();
			}
		}
	});
});
