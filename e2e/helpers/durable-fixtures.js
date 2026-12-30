'use strict';

const crypto = require('crypto');
const { expect } = require('@playwright/test');

/**
 * Disposable, self-provisioned fixture rows for durable-mutation proofs.
 * Fixture rows are created through the product API with unique names, used
 * immediately, and deleted in `finally`; no semantic dependency on mutable
 * low-id rows that may not exist on a lived-in shared instance.
 */

// Run api calls through the app's real client (CSRF handled, same code path
// the UI uses). Returns {ok, data|status,message} — never throws.
const apiCall = (page, method, path, body, options) => page.evaluate(
	async ([m, p, b, o]) => {
		try {
			return { ok: true, data: await window.TicketCheckApi[m](p, b, o) };
		} catch (e) {
			return { ok: false, status: e.status, message: e.message, payload: e.payload };
		}
	},
	[method, path, body, options],
);

function uniqueFixtureToken(testInfo) {
	const project = testInfo && testInfo.project ? testInfo.project.name.replace(/[^a-z0-9]+/gi, '') : 'e2e';
	const worker = testInfo ? String(testInfo.workerIndex) : 'w';
	return `${project}-${worker}-${Date.now().toString(36)}-${crypto.randomBytes(4).toString('hex')}`;
}

async function createProjectFixture(page, label, testInfo) {
	const token = uniqueFixtureToken(testInfo);
	const name = `Atlas fixture ${label} ${token}`;
	const created = await apiCall(page, 'post', '/apps/ticketcheck/api/projects', {
		name,
		description: `Disposable Atlas e2e fixture ${token}`,
		active: true,
	});
	expect(created.ok, `fixture project create failed: ${created.message}`).toBeTruthy();
	const id = Number(created.data.project_id || 0);
	expect(id, 'fixture project id missing from create response').toBeGreaterThan(0);
	return { id, name };
}

async function deleteProjectFixture(page, projectId) {
	let last = null;
	for (let attempt = 0; attempt < 5; attempt++) {
		last = await apiCall(
			page,
			'del',
			`/apps/ticketcheck/api/projects/${projectId}`,
			undefined,
			{ params: { cascade: 'true' } },
		);
		if (last.ok) {
			return;
		}
		if (last.status !== 409) {
			break;
		}
		await page.waitForTimeout(250 * (attempt + 1));
	}
	expect(last && last.ok, `fixture project cleanup failed for ${projectId}: ${last && last.message}`).toBeTruthy();
}

async function createKbArticleFixture(page, label, testInfo) {
	const token = uniqueFixtureToken(testInfo);
	const created = await apiCall(page, 'post', '/apps/ticketcheck/kb/articles', {
		title: `Atlas fixture ${label} ${token}`,
		content: `<p>Disposable Atlas e2e fixture ${token}</p>`,
		published: true,
		allow_comments: true,
	});
	expect(created.ok, `fixture KB article create failed: ${created.message}`).toBeTruthy();
	const id = Number((created.data.article && created.data.article.id) || 0);
	expect(id, 'fixture KB article id missing from create response').toBeGreaterThan(0);
	return { id };
}

async function deleteKbArticleFixture(page, articleId) {
	const del = await apiCall(page, 'del', `/apps/ticketcheck/kb/articles/${articleId}`);
	expect(del.ok, `fixture KB article cleanup failed for ${articleId}: ${del.message}`).toBeTruthy();
}

module.exports = {
	apiCall,
	createProjectFixture,
	deleteProjectFixture,
	createKbArticleFixture,
	deleteKbArticleFixture,
	uniqueFixtureToken,
};
