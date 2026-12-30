#!/usr/bin/env node
'use strict';

/**
 * Optional: log in once and write Playwright storage state when credentials are set.
 * - E2E_USER + E2E_PASSWORD → .auth/storage-state.json (agent / staff)
 * - E2E_GUEST_USER + E2E_GUEST_PASSWORD → .auth/guest-storage-state.json (portal)
 * - E2E_PROJECTMEMBER_USER + E2E_PROJECTMEMBER_PASSWORD → .auth/projectmember-storage-state.json
 *   (project-only staff, #18 persona gate — see persona-scope-gates.contract.spec.js)
 * Enables CI/local runs without manual npm run e2e:auth.
 */
const fs = require('fs');
const path = require('path');
const { chromium } = require('@playwright/test');

async function loginAndSave({ user, pass, loginUrl, outputPath, label }) {
	fs.mkdirSync(path.dirname(outputPath), { recursive: true });

	const executablePath = process.env.E2E_CHROMIUM_EXECUTABLE || undefined;
	const browser = await chromium.launch({ headless: true, executablePath });
	const context = await browser.newContext();
	const page = await context.newPage();

	await page.goto(loginUrl, { waitUntil: 'domcontentloaded' });

	// NC 34+ mounts a Vue login form into #login — wait for hydration.
	const accountField = page.locator('input#user, input[name="user"]').first();
	const passwordField = page.locator('input#password, input[name="password"]').first();
	try {
		await accountField.waitFor({ state: 'visible', timeout: 30_000 });
	} catch {
		await browser.close();
		console.warn(
			`[ticketcheck:e2e] global-setup: ${label} login form not ready (Vue #login). Related tests will skip.`,
		);
		return false;
	}
	await accountField.fill(user);
	await passwordField.fill(pass);
	const submit = page.locator('button[type="submit"], input[type="submit"]').first();
	await submit.click();

	try {
		await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
	} catch {
		await browser.close();
		console.warn(
			`[ticketcheck:e2e] global-setup: ${label} login failed (check credentials). Related tests will skip.`,
		);
		return false;
	}

	await context.storageState({ path: outputPath });
	await browser.close();
	console.log(`[ticketcheck:e2e] ${label} storage state written: ${outputPath}`);
	return true;
}

module.exports = async function globalSetup() {
	const { acquireSharedInstanceLock } = await import('./shared-instance-lock.mjs')
	await acquireSharedInstanceLock('ticketcheck')
	const { resetE2eUserState } = await import('../../_shared/e2e/reset-e2e-user-state.mjs')
	resetE2eUserState()
	const base = (process.env.E2E_BASE || 'http://127.0.0.1:8081').replace(/\/$/, '');
	const loginUrl = process.env.E2E_LOGIN_URL || `${base}/index.php/login`;
	const authDir = path.resolve(__dirname, '..', '.auth');
	const requireAuth = /^(1|true|yes)$/i.test(process.env.E2E_REQUIRE_AUTH || '');
	const failedLogins = [];
	const noteLogin = (label, ok) => {
		if (!ok) {
			failedLogins.push(label);
		}
	};

	const agentUser = process.env.E2E_USER;
	const agentPass = process.env.E2E_PASSWORD || process.env.E2E_PASS;
	if (agentUser && agentPass) {
		const outputPath = process.env.E2E_STORAGE_STATE
			? path.resolve(process.env.E2E_STORAGE_STATE)
			: path.join(authDir, 'storage-state.json');
		const ok = await loginAndSave({
			user: agentUser,
			pass: agentPass,
			loginUrl,
			outputPath,
			label: 'agent',
		});
		if (ok) {
			process.env.E2E_STORAGE_STATE = outputPath;
		}
		noteLogin('agent', ok);
	}

	const guestUser = process.env.E2E_GUEST_USER;
	const guestPass = process.env.E2E_GUEST_PASSWORD;
	if (guestUser && guestPass) {
		const outputPath = process.env.E2E_GUEST_STORAGE_STATE
			? path.resolve(process.env.E2E_GUEST_STORAGE_STATE)
			: path.join(authDir, 'guest-storage-state.json');
		const ok = await loginAndSave({
			user: guestUser,
			pass: guestPass,
			loginUrl,
			outputPath,
			label: 'guest',
		});
		if (ok) {
			process.env.E2E_GUEST_STORAGE_STATE = outputPath;
		}
		noteLogin('guest', ok);
	}

	const requesterUser = process.env.E2E_REQUESTER_USER;
	const requesterPass = process.env.E2E_REQUESTER_PASSWORD;
	if (requesterUser && requesterPass) {
		const outputPath = process.env.E2E_REQUESTER_STORAGE_STATE
			? path.resolve(process.env.E2E_REQUESTER_STORAGE_STATE)
			: path.join(authDir, 'requester-storage-state.json');
		const ok = await loginAndSave({
			user: requesterUser,
			pass: requesterPass,
			loginUrl,
			outputPath,
			label: 'requester',
		});
		if (ok) {
			process.env.E2E_REQUESTER_STORAGE_STATE = outputPath;
		}
		noteLogin('requester', ok);
	}

	const extraFixtures = [
		['REQUESTER2', 'requester2'],
		['REQUESTEREMPTY', 'requesterempty'],
		['DUALROLE', 'dualrole'],
		['PROJECTMEMBER', 'projectmember'],
		// Unaliased NC guest for the portal password-mutation proof. Do not
		// reuse E2E_GUEST_* here: migration-aliased guests are refused by design.
		['NCGUEST', 'ncguest'],
	];
	for (const [envLabel, label] of extraFixtures) {
		const user = process.env[`E2E_${envLabel}_USER`];
		const pass = process.env[`E2E_${envLabel}_PASSWORD`];
		if (!user || !pass) {
			continue;
		}
		const outputPath = process.env[`E2E_${envLabel}_STORAGE_STATE`]
			? path.resolve(process.env[`E2E_${envLabel}_STORAGE_STATE`])
			: path.join(authDir, `${label}-storage-state.json`);
		const ok = await loginAndSave({ user, pass, loginUrl, outputPath, label });
		if (ok) {
			process.env[`E2E_${envLabel}_STORAGE_STATE`] = outputPath;
		}
		noteLogin(label, ok);
	}
	if (requireAuth && failedLogins.length > 0) {
		throw new Error(`E2E_REQUIRE_AUTH=1: fixture login failed for ${failedLogins.join(', ')} — reseed/reset the documented e2e users instead of running on stale storage states`);
	}
};
