/**
 * Behavioural test for remove-member confirm copy (project-group-membership
 * §7.2 "Honesty"): removing a direct member who ALSO holds group-derived
 * access must say so — the generic "will lose access" copy is a lie there.
 *
 * Run: node --test tests/js/project-detail-remove-confirm.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '../..');
const src = fs.readFileSync(path.join(root, 'js/project-detail.js'), 'utf8');

function makeBtn(attrs) {
	const listeners = {};
	return {
		_attrs: attrs,
		disabled: false,
		dataset: { projectId: attrs['data-project-id'], userId: attrs['data-user-id'] },
		getAttribute(k) { return k in this._attrs ? this._attrs[k] : null; },
		setAttribute(k, v) { this._attrs[k] = v; },
		addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
		dispatch(type, ev) {
			(listeners[type] || []).forEach((fn) => fn.call(this, ev));
		},
	};
}

function makeEnv({ viaBadges = [] } = {}) {
	const removeBtn = makeBtn({ 'data-project-id': '3', 'data-user-id': 'alice' });
	const viaPills = viaBadges.map((uid) => ({ getAttribute: (k) => (k === 'data-user-id' ? uid : null) }));
	const confirmCalls = [];
	const domReady = [];

	const document = {
		_ready: null,
		addEventListener(type, fn) { if (type === 'DOMContentLoaded') domReady.push(fn); },
		querySelector(sel) { return null; },
		querySelectorAll(sel) {
			if (sel === '.remove-member-btn') return [removeBtn];
			if (sel === '[data-via-badge]') return viaPills;
			return [];
		},
		getElementById() { return null; },
		createElement() { return makeBtn({}); },
		body: { appendChild() {} },
	};
	const windowObj = {
		TicketCheckComponents: {
			confirmDialog: async (opts) => { confirmCalls.push(opts); return false; },
		},
	};
	const sandbox = {
		document,
		window: windowObj,
		sessionStorage: { getItem: () => null, removeItem() {} },
		OC: { Notification: { showTemporary() {} }, generateUrl: (u) => u },
		location: { reload() {} },
		t: (app, key, vars) => key,
		tSafe: (key, fallback) => fallback,
		tcApiDel: async () => ({ success: true }),
		tcApiPut: async () => ({ success: true }),
		setTimeout: (fn) => fn(),
		clearTimeout() {},
	};
	sandbox.globalThis = sandbox;
	vm.createContext(sandbox);
	vm.runInContext(src, sandbox);
	domReady.forEach((fn) => fn());
	return { removeBtn, confirmCalls };
}

test('remove confirm warns when member also holds group-derived access', async () => {
	const { removeBtn, confirmCalls } = makeEnv({ viaBadges: ['alice'] });
	removeBtn.dispatch('click', { preventDefault() {} });
	await new Promise((r) => setImmediate(r));
	assert.equal(confirmCalls.length, 1, 'one confirmDialog call');
	assert.match(confirmCalls[0].body, /keep access|linked group/i,
		'dual-provenance remove must warn that group access remains');
});

test('remove confirm uses plain copy for direct-only members', async () => {
	const { removeBtn, confirmCalls } = makeEnv({ viaBadges: [] });
	removeBtn.dispatch('click', { preventDefault() {} });
	await new Promise((r) => setImmediate(r));
	assert.equal(confirmCalls.length, 1);
	assert.match(confirmCalls[0].body, /lose access/i);
	assert.doesNotMatch(confirmCalls[0].body, /linked group/i);
});

test('via-badge for a different user does not trigger the group warning', async () => {
	const { removeBtn, confirmCalls } = makeEnv({ viaBadges: ['bob', 'carol'] });
	removeBtn.dispatch('click', { preventDefault() {} });
	await new Promise((r) => setImmediate(r));
	assert.match(confirmCalls[0].body, /lose access/i);
	assert.doesNotMatch(confirmCalls[0].body, /linked group/i);
});
