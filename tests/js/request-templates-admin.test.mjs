/**
 * Behavioural tests for the request-templates admin card
 * (spec request-templates-2026-12-12 FM-05): name-only create appears
 * active (AC-1), duplicate yields an inline field error with the
 * dialog staying open (AC-2), toggle + literal rendering (NN-03).
 *
 * Run: node --test tests/js/request-templates-admin.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const flush = async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r)); };

function matches(el, sel) {
	const m = sel.match(/^([a-zA-Z][\w-]*)?((?:\.[\w-]+|\[[^\]]+\])*)$/);
	if (!m) return false;
	const [, tag, rest] = m;
	if (tag && el.tagName !== tag.toUpperCase()) return false;
	const classes = (el.className || '').split(/\s+/).filter(Boolean);
	for (const part of rest.match(/\.[\w-]+|\[[^\]]+\]/g) || []) {
		if (part.startsWith('.')) {
			if (!classes.includes(part.slice(1))) return false;
		} else {
			const inner = part.slice(1, -1);
			const eq = inner.match(/^([\w-]+)(?:="([^"]*)")?$/);
			if (!eq) return false;
			const val = el.getAttribute(eq[1]) ??
				(eq[1] === 'name' ? (el.name || el._name) : undefined) ??
				(eq[1] === 'type' ? el.type : undefined) ??
				(eq[1] === 'id' ? el.id : undefined);
			if (eq[2] === undefined ? val === null || val === undefined || val === '' && !(eq[1] in el._attrs) : String(val) !== eq[2]) return false;
		}
	}
	return true;
}

function descendants(el) {
	const out = [];
	for (const c of el.children || []) { out.push(c); out.push(...descendants(c)); }
	return out;
}

class FakeEl {
	constructor(tag) {
		this.tagName = String(tag).toUpperCase();
		this.children = [];
		this._listeners = {};
		this._attrs = {};
		this.dataset = {};
		this.className = '';
		this.textContent = '';
		this.value = '';
		this.checked = false;
		this.hidden = false;
		this.disabled = false;
		this.type = '';
		this.id = '';
		this.name = '';
		this.open = false;
		this.parentNode = null;
	}
	get firstChild() { return this.children[0] ?? null; }
	get classList() {
		const self = this;
		const list = () => self.className.split(/\s+/).filter(Boolean);
		return {
			toggle(cls, force) {
				const has = list().includes(cls);
				const want = force === undefined ? !has : force;
				const next = list().filter((c) => c !== cls);
				if (want) next.push(cls);
				self.className = next.join(' ');
			},
			contains(cls) { return list().includes(cls); },
			add(cls) { if (!list().includes(cls)) self.className = [...list(), cls].join(' '); },
			remove(cls) { self.className = list().filter((c) => c !== cls).join(' '); },
		};
	}
	appendChild(c) { c.parentNode = this; const i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); this.children.push(c); return c; }
	removeChild(c) { this.children = this.children.filter((x) => x !== c); c.parentNode = null; return c; }
	setAttribute(k, v) {
		this._attrs[k] = String(v);
		if (k === 'id') this.id = String(v);
		if (k === 'name') { this._name = String(v); this.name = String(v); }
		if (k === 'value') this.value = String(v);
	}
	getAttribute(k) {
		if (k in this._attrs) return this._attrs[k];
		if (k === 'id' && this.id) return this.id;
		return null;
	}
	removeAttribute(k) { delete this._attrs[k]; }
	addEventListener(type, fn) { (this._listeners[type] ||= []).push(fn); }
	dispatchEvent(ev) {
		ev.target = ev.target ?? this;
		ev.preventDefault = ev.preventDefault || (() => {});
		for (const fn of this._listeners[ev.type] || []) fn(ev);
		return true;
	}
	fire(type) { this.dispatchEvent({ type }); }
	querySelector(sel) { return descendants(this).find((d) => matches(d, sel)) ?? null; }
	querySelectorAll(sel) { return descendants(this).filter((d) => matches(d, sel)); }
	replaceWith(node) {
		const parent = this.parentNode;
		if (!parent) return;
		const i = parent.children.indexOf(this);
		parent.children.splice(i, 1, node);
		node.parentNode = parent;
		this.parentNode = null;
	}
	remove() { if (this.parentNode) this.parentNode.removeChild(this); }
	focus() {}
	showModal() { this.open = true; }
	close() { this.open = false; }
}

function buildPage(apiImpl = {}) {
	const documentRoot = new FakeEl('body');
	const doc = {
		readyState: 'complete',
		_listeners: {},
		createElement: (tag) => new FakeEl(tag),
		addEventListener(type, fn) { (this._listeners[type] ||= []).push(fn); },
		getElementById(id) {
			return [documentRoot, ...descendants(documentRoot)].find((e) => e.id === id) ?? null;
		},
		querySelectorAll(sel) { return documentRoot.querySelectorAll(sel); },
		querySelector(sel) { return documentRoot.querySelector(sel); },
	};

	const calls = [];
	const invoke = (method, url, body) => {
		calls.push(method === 'get' || method === 'del' ? [method, url] : [method, url, body]);
		if (apiImpl[method]) return apiImpl[method](url, body);
		if (method === 'get') return Promise.resolve({ success: true, templates: [] });
		if (method === 'post') return Promise.resolve({ success: true, template: { id: 5, name: body.name, hint: null, is_active: true } });
		if (method === 'put') return Promise.resolve({ success: true, template: { id: 5, name: 'Equipment', is_active: body.is_active } });
		return Promise.resolve({ success: true });
	};
	const api = {
		get: (url) => invoke('get', url),
		post: (url, body) => invoke('post', url, body),
		put: (url, body) => invoke('put', url, body),
		del: (url) => invoke('del', url),
		requestUrl: (url, options = {}) => {
			const verb = String(options.method || 'GET').toUpperCase();
			const method = verb === 'DELETE' ? 'del' : verb.toLowerCase();
			return invoke(method, url, options.body);
		},
	};

	const mk = (tag, id, parent = documentRoot) => { const n = new FakeEl(tag); if (id) n.id = id; parent.appendChild(n); return n; };

	const card = mk('div', 'tc-request-templates-card');
	card.setAttribute('data-project-id', '7');
	card.setAttribute('data-can-manage', '1');
	const addBtn = new FakeEl('button');
	addBtn.setAttribute('data-tc-template-add', '');
	card.appendChild(addBtn);
	const emptyEl = new FakeEl('div');
	emptyEl.setAttribute('data-tc-templates-empty', '');
	card.appendChild(emptyEl);
	const listEl = new FakeEl('ul');
	listEl.setAttribute('data-tc-templates-list', '');
	listEl.hidden = true;
	card.appendChild(listEl);

	const dialog = mk('dialog', 'tc-request-template-dialog');
	const titleEl = mk('h2', 'tc-request-template-dialog-title', dialog);
	const form = mk('form', 'tc-request-template-form', dialog);
	const inputs = {};
	for (const id of ['tc-template-id', 'tc-template-name', 'tc-template-hint', 'tc-template-subject', 'tc-template-body', 'tc-template-category', 'tc-template-priority', 'tc-template-sort-order', 'tc-template-is-active']) {
		inputs[id] = mk('input', id, form);
	}
	inputs['tc-template-is-active'].checked = true;
	const fieldErrors = {};
	for (const f of ['name', 'hint', 'subject', 'body', 'category_key', 'priority', 'sort_order', 'is_active']) {
		const n = new FakeEl('div');
		n.setAttribute('data-tc-template-error', f);
		n.hidden = true;
		form.appendChild(n);
		fieldErrors[f] = n;
	}
	const submitBtn = mk('button', 'tc-template-submit', form);
	const cancelBtn = mk('button', 'tc-template-cancel', form);
	const status = mk('div', 'tc-template-form-status', form);
	status.hidden = true;

	const deleteDialog = mk('dialog', 'tc-request-template-delete-dialog');
	const deleteDesc = mk('p', 'tc-request-template-delete-desc', deleteDialog);
	const deleteCancel = mk('button', 'tc-template-delete-cancel', deleteDialog);
	const deleteConfirm = mk('button', 'tc-template-delete-confirm', deleteDialog);

	const sandbox = { document: doc, console };
	sandbox.window = sandbox;
	sandbox.window.TicketCheckApi = api;
	sandbox.window.OC = { generateUrl: (u) => '/nc/index.php' + u, requestToken: 'test-token' };
	sandbox.window.t = (_app, key) => key;
	sandbox.window.TicketCheckMessaging = { announce: () => {} };
	vm.createContext(sandbox);
	vm.runInContext(read('js/request-templates.js'), sandbox, { filename: 'request-templates.js' });
	for (const fn of doc._listeners.DOMContentLoaded || []) fn();

	return { doc, card, addBtn, emptyEl, listEl, dialog, titleEl, form, inputs, fieldErrors, submitBtn, cancelBtn, status, deleteDialog, deleteDesc, deleteCancel, deleteConfirm, calls, api };
}

function rows(page) { return page.listEl.querySelectorAll('li.tc-request-template-row'); }
function rowText(row) { return descendants(row).map((d) => d.textContent || '').join(' '); }

test('name-only create appears active (AC FM-05.1)', async () => {
	const page = buildPage();
	page.addBtn.fire('click');
	assert.equal(page.dialog.open, true);
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	const post = page.calls.find((c) => c[0] === 'post');
	assert.ok(post, 'POST issued');
	assert.equal(post[1], '/nc/index.php/apps/ticketcheck/api/projects/7/request-templates');
	assert.equal(post[2].name, 'Equipment');
	assert.equal(rows(page).length, 1);
	const row = rows(page)[0];
	assert.ok(rowText(row).includes('Equipment'));
	const toggle = row.querySelector('[data-tc-template-active-toggle]');
	assert.equal(toggle.checked, true);
	assert.ok(!rowText(row).includes('Inactive'));
	assert.equal(page.dialog.open, false);
	assert.equal(page.listEl.hidden, false);
	assert.equal(page.emptyEl.hidden, true);
});

test('error slots do not collide with the shared field-errors pack marker', () => {
	// Regression (browser-proven 2026-12-13): CheckFieldErrors.clearFieldMarks
	// deletes .tc-field-error[data-tc-field-error] nodes on every validation
	// response. Our server-rendered slots must use a distinct marker attr.
	const tpl = read('templates/projects/detail.php');
	assert.ok(!tpl.includes('data-tc-field-error='));
	assert.ok(tpl.includes('data-tc-template-error="name"'));
	const src = read('js/request-templates.js');
	assert.ok(!src.includes('[data-tc-field-error='));
	assert.ok(src.includes('[data-tc-template-error="'));
});

test('duplicate name shows inline field error and dialog stays open (AC FM-05.2)', async () => {
	const err = { message: 'A template with this name already exists in this project.', payload: { fields: { name: 'A template with this name already exists in this project.' } } };
	const page = buildPage({
		post: () => Promise.reject(err),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(page.dialog.open, true, 'dialog must stay open on field error');
	assert.equal(page.fieldErrors.name.hidden, false);
	assert.equal(page.fieldErrors.name.textContent, 'A template with this name already exists in this project.');
	assert.equal(page.inputs['tc-template-name'].getAttribute('aria-invalid'), 'true');
	assert.equal(page.inputs['tc-template-name'].getAttribute('aria-describedby'), 'tc-template-name-error');
	assert.equal(rows(page).length, 0);
});

test('duplicate name via RESOLVED failure body also shows inline field error (audit (c))', async () => {
	// Some API layers resolve {success:false, fields} instead of rejecting.
	// Removing field handling from the resolved branch must fail here.
	const msg = 'A template with this name already exists in this project.';
	const page = buildPage({
		post: () => Promise.resolve({ success: false, error: msg, fields: { name: msg } }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(page.dialog.open, true, 'dialog must stay open on resolved field error');
	assert.equal(page.fieldErrors.name.hidden, false);
	assert.equal(page.fieldErrors.name.textContent, msg);
	assert.equal(page.inputs['tc-template-name'].getAttribute('aria-invalid'), 'true');
	assert.equal(rows(page).length, 0);
});

test('active toggle PUTs is_active and re-renders inactive badge', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({ success: true, template: { id: 5, name: body.name, is_active: true } }),
		put: () => Promise.resolve({ success: true, template: { id: 5, name: 'Equipment', is_active: false } }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	let toggle = rows(page)[0].querySelector('[data-tc-template-active-toggle]');
	toggle.checked = false;
	toggle.fire('change');
	await flush();
	const put = page.calls.find((c) => c[0] === 'put');
	assert.ok(put);
	assert.equal(put[2].is_active, false);
	toggle = rows(page)[0].querySelector('[data-tc-template-active-toggle]');
	assert.equal(toggle.checked, false);
	assert.ok(rowText(rows(page)[0]).includes('Inactive'));
});

test('template names render literally, never as HTML (NN-03)', async () => {
	const evil = '"><img src=x onerror=alert(1)>';
	const page = buildPage({
		post: () => Promise.resolve({ success: true, template: { id: 9, name: evil, hint: '<b>x</b>', is_active: true } }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = evil;
	page.form.fire('submit');
	await flush();
	assert.ok(rowText(rows(page)[0]).includes(evil));
	const src = read('js/request-templates.js');
	assert.ok(!src.includes('innerHTML'), 'admin JS must not contain innerHTML');
});

test('delete flow requires confirm then removes the row', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({ success: true, template: { id: 5, name: body.name, is_active: true } }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(rows(page).length, 1);
	rows(page)[0].querySelector('[data-tc-template-delete]').fire('click');
	assert.equal(page.deleteDialog.open, true);
	assert.ok(page.deleteDesc.textContent.includes('Equipment'));
	page.deleteConfirm.fire('click');
	await flush();
	assert.equal(rows(page).length, 0);
	assert.equal(page.listEl.hidden, true);
	assert.equal(page.emptyEl.hidden, false);
});

test('edit fetch miss announces and refreshes instead of opening a blank dialog', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({ success: true, template: { id: 5, name: body.name, is_active: true } }),
		get: () => Promise.resolve({ success: true, templates: [] }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(rows(page).length, 1);
	rows(page)[0].querySelector('[data-tc-template-edit]').fire('click');
	await flush();
	assert.equal(page.dialog.open, false);
	assert.equal(rows(page).length, 0); // refreshed from server truth
});

test('toggle disables controls in flight and updates the row in place', async () => {
	let resolvePut;
	const page = buildPage({
		post: (_url, body) => Promise.resolve({ success: true, template: { id: 5, name: body.name, is_active: true } }),
		put: () => new Promise((resolve) => { resolvePut = resolve; }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	const rowBefore = rows(page)[0];
	const toggle = rowBefore.querySelector('[data-tc-template-active-toggle]');
	toggle.checked = false;
	toggle.fire('change');
	assert.equal(toggle.disabled, true);
	toggle.fire('change'); // ignored while in flight
	assert.equal(page.calls.filter((c) => c[0] === 'put').length, 1);
	resolvePut({ success: true, template: { id: 5, name: 'Equipment', is_active: false } });
	await flush();
	assert.equal(toggle.disabled, false);
	assert.equal(rows(page)[0], rowBefore); // same node — focus survives
	assert.equal(toggle.checked, false);
	assert.ok(rowText(rows(page)[0]).includes('Inactive'));
});

test('cancel is disabled while a submit is in flight', async () => {
	let resolvePost;
	const page = buildPage({
		post: () => new Promise((resolve) => { resolvePost = resolve; }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	assert.equal(page.cancelBtn.disabled, true);
	page.cancelBtn.fire('click');
	assert.equal(page.dialog.open, true);
	resolvePost({ success: true, template: { id: 5, name: 'Equipment', is_active: true } });
	await flush();
	assert.equal(page.dialog.open, false);
	assert.equal(page.cancelBtn.disabled, false);
});

test('unknown field-error keys are not counted as applied', async () => {
	const err = { message: 'No changes were submitted.', payload: { fields: { _: 'No changes were submitted.' } } };
	const page = buildPage({ post: () => Promise.reject(err) });
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(page.dialog.open, true);
	assert.equal(page.fieldErrors.name.hidden, true);
	assert.equal(page.status.textContent, 'No changes were submitted.');
});

test('list re-sorts by sort_order after create without reload', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({
			success: true,
			template: {
				id: body.name === 'Zeta' ? 1 : 2,
				name: body.name,
				sort_order: Number(body.sort_order || 0),
				is_active: true,
			},
		}),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Zeta';
	page.inputs['tc-template-sort-order'].value = '2';
	page.form.fire('submit');
	await flush();
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Alpha';
	page.inputs['tc-template-sort-order'].value = '1';
	page.form.fire('submit');
	await flush();
	const names = rows(page).map((r) => r.getAttribute('data-template-name'));
	assert.deepEqual(names, ['Alpha', 'Zeta']);
});

test('edit opens dialog filled from fetched template and PUTs full payload on save', async () => {
	// Initial rows are server-rendered (detail.php); request-templates.js
	// does not fetch on DOMContentLoaded, it only binds SSR rows and
	// fetches on edit click. So seed the full template via `get` (used
	// by the edit fetch) and create the row via POST so it can be edited.
	const seeded = {
		id: 5,
		name: 'Equipment',
		hint: 'H',
		subject: 'S',
		body: 'B',
		category_key: 'support',
		priority: 'high',
		sort_order: 3,
		is_active: true,
	};
	const page = buildPage({
		post: (_url, body) => Promise.resolve({
			success: true,
			template: { id: 5, name: body.name, is_active: true, sort_order: 0 },
		}),
		get: () => Promise.resolve({ success: true, templates: [seeded] }),
		put: (_url, body) => Promise.resolve({
			success: true,
			template: {
				id: 5,
				name: body.name,
				hint: body.hint,
				subject: body.subject,
				body: body.body,
				category_key: body.category_key,
				priority: body.priority,
				sort_order: Number(body.sort_order || 0),
				is_active: body.is_active,
			},
		}),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(rows(page).length, 1);
	assert.ok(rowText(rows(page)[0]).includes('Equipment'));

	rows(page)[0].querySelector('[data-tc-template-edit]').fire('click');
	await flush();
	assert.equal(page.dialog.open, true, 'edit dialog must open on fetch hit');
	assert.equal(page.inputs['tc-template-id'].value, '5');
	assert.equal(page.inputs['tc-template-name'].value, 'Equipment');
	assert.equal(page.inputs['tc-template-hint'].value, 'H');
	assert.equal(page.inputs['tc-template-subject'].value, 'S');
	assert.equal(page.inputs['tc-template-body'].value, 'B');
	assert.equal(page.inputs['tc-template-category'].value, 'support');
	assert.equal(page.inputs['tc-template-priority'].value, 'high');
	assert.equal(page.inputs['tc-template-sort-order'].value, '3');
	assert.equal(page.inputs['tc-template-is-active'].checked, true);

	page.inputs['tc-template-subject'].value = 'S2';
	page.form.fire('submit');
	await flush();
	const put = page.calls.find((c) => c[0] === 'put');
	assert.ok(put, 'PUT issued on edit save');
	assert.equal(put[1], '/nc/index.php/apps/ticketcheck/api/projects/7/request-templates/5');
	assert.equal(put[2].subject, 'S2');
	assert.equal(put[2].name, 'Equipment');
	assert.equal(put[2].is_active, true);
	// Spread into a host object: payload was built inside the vm context,
	// so its prototype differs and deepStrictEqual would fail on that alone.
	assert.deepEqual({ ...put[2] }, {
		name: 'Equipment',
		hint: 'H',
		subject: 'S2',
		body: 'B',
		category_key: 'support',
		priority: 'high',
		sort_order: '3',
		is_active: true,
	});
	assert.equal(page.dialog.open, false);
});

test('create submits complete collectPayload payload (all fields, unchecked is_active)', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({
			success: true,
			template: {
				id: 5,
				name: body.name,
				hint: body.hint,
				sort_order: Number(body.sort_order || 0),
				is_active: body.is_active,
			},
		}),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.inputs['tc-template-hint'].value = 'Hint text';
	page.inputs['tc-template-subject'].value = 'Subject text';
	page.inputs['tc-template-body'].value = 'Body text';
	page.inputs['tc-template-category'].value = 'support';
	page.inputs['tc-template-priority'].value = 'high';
	page.inputs['tc-template-sort-order'].value = '4';
	page.inputs['tc-template-is-active'].checked = false;
	page.form.fire('submit');
	await flush();
	const post = page.calls.find((c) => c[0] === 'post');
	assert.ok(post, 'POST issued');
	assert.equal(post[1], '/nc/index.php/apps/ticketcheck/api/projects/7/request-templates');
	assert.equal(post[2].hint, 'Hint text');
	assert.equal(post[2].subject, 'Subject text');
	assert.equal(post[2].body, 'Body text');
	assert.equal(post[2].category_key, 'support');
	assert.equal(post[2].priority, 'high');
	assert.equal(post[2].sort_order, '4');
	assert.equal(post[2].is_active, false);
	// Spread into a host object: payload was built inside the vm context,
	// so its prototype differs and deepStrictEqual would fail on that alone.
	assert.deepEqual({ ...post[2] }, {
		name: 'Equipment',
		hint: 'Hint text',
		subject: 'Subject text',
		body: 'Body text',
		category_key: 'support',
		priority: 'high',
		sort_order: '4',
		is_active: false,
	});
});

test('list re-sorts by sort_order over name and insertion order (de-confounded)', async () => {
	// Alpha is created first AND sorts first alphabetically, so only
	// sort_order (Beta=1 < Alpha=2) can explain ['Beta', 'Alpha'].
	const page = buildPage({
		post: (_url, body) => Promise.resolve({
			success: true,
			template: {
				id: body.name === 'Alpha' ? 1 : 2,
				name: body.name,
				sort_order: Number(body.sort_order || 0),
				is_active: true,
			},
		}),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Alpha';
	page.inputs['tc-template-sort-order'].value = '2';
	page.form.fire('submit');
	await flush();
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Beta';
	page.inputs['tc-template-sort-order'].value = '1';
	page.form.fire('submit');
	await flush();
	const names = rows(page).map((r) => r.getAttribute('data-template-name'));
	assert.deepEqual(names, ['Beta', 'Alpha']);
});

test('toggle failure rolls back checked state and keeps row active', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({ success: true, template: { id: 5, name: body.name, is_active: true } }),
		put: () => Promise.reject(new Error('toggle failed')),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(rows(page).length, 1);
	const toggle = rows(page)[0].querySelector('[data-tc-template-active-toggle]');
	assert.equal(toggle.checked, true);
	toggle.checked = false;
	toggle.fire('change');
	await flush();
	const put = page.calls.find((c) => c[0] === 'put');
	assert.ok(put, 'PUT issued on toggle');
	assert.equal(put[2].is_active, false);
	assert.equal(rows(page).length, 1);
	const after = rows(page)[0].querySelector('[data-tc-template-active-toggle]');
	assert.equal(after.checked, true, 'toggle must roll back to checked on failure');
	assert.equal(after.disabled, false);
	assert.ok(!rowText(rows(page)[0]).includes('Inactive'), 'row must still show active');
});

test('delete cancel closes dialog, keeps row, and issues no DELETE', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({ success: true, template: { id: 5, name: body.name, is_active: true } }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	assert.equal(rows(page).length, 1);
	rows(page)[0].querySelector('[data-tc-template-delete]').fire('click');
	assert.equal(page.deleteDialog.open, true);
	page.deleteCancel.fire('click');
	await flush();
	assert.equal(page.deleteDialog.open, false);
	assert.equal(rows(page).length, 1);
	assert.ok(rowText(rows(page)[0]).includes('Equipment'));
	assert.equal(page.calls.filter((c) => c[0] === 'del').length, 0, 'no del call on cancel');
});

test('Escape closes the edit dialog when idle but not while submit is in flight', async () => {
	let resolvePost;
	const page = buildPage({
		post: () => new Promise((resolve) => { resolvePost = resolve; }),
	});
	page.addBtn.fire('click');
	assert.equal(page.dialog.open, true);
	page.dialog.dispatchEvent({ type: 'keydown', key: 'Escape' });
	assert.equal(page.dialog.open, false, 'idle dialog closes on explicit Escape path');

	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	page.dialog.dispatchEvent({ type: 'keydown', key: 'Escape' });
	assert.equal(page.dialog.open, true, 'in-flight submit keeps the dialog open');
	resolvePost({ success: true, template: { id: 5, name: 'Equipment', is_active: true } });
	await flush();
	assert.equal(page.dialog.open, false);
});

test('Escape cancels the delete dialog without issuing DELETE', async () => {
	const page = buildPage({
		post: (_url, body) => Promise.resolve({ success: true, template: { id: 5, name: body.name, is_active: true } }),
	});
	page.addBtn.fire('click');
	page.inputs['tc-template-name'].value = 'Equipment';
	page.form.fire('submit');
	await flush();
	rows(page)[0].querySelector('[data-tc-template-delete]').fire('click');
	assert.equal(page.deleteDialog.open, true);
	page.deleteDialog.dispatchEvent({ type: 'keydown', key: 'Escape' });
	assert.equal(page.deleteDialog.open, false);
	assert.equal(rows(page).length, 1);
	assert.equal(page.calls.filter((c) => c[0] === 'del').length, 0, 'no del call on Escape cancel');
});
