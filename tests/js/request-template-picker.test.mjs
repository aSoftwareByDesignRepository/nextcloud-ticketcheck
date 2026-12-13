/**
 * Behavioural tests for the portal request-template picker
 * (spec request-templates-2026-12-12 FM-06/NN-03/NN-05): prefill by
 * value assignment, dirty-field clobber guard, General semantics,
 * fail-soft missing category, and literal (non-HTML) rendering.
 *
 * Run: node --test tests/js/request-template-picker.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

// ── minimal fake DOM (subset the picker uses) ──────────────────────────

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
				(eq[1] === 'type' ? el.type : undefined);
			if (eq[2] === undefined ? val === null || val === undefined : String(val) !== eq[2]) return false;
		}
	}
	return true;
}

function descendants(el) {
	const out = [];
	for (const c of el.children || []) {
		out.push(c);
		out.push(...descendants(c));
	}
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
		this.parentNode = null;
	}
	get firstChild() { return this.children[0] ?? null; }
	get options() { return this.children.filter((c) => c.tagName === 'OPTION'); }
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
		};
	}
	appendChild(c) { c.parentNode = this; const i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); this.children.push(c); return c; }
	removeChild(c) {
		this.children = this.children.filter((x) => x !== c);
		c.parentNode = null;
		return c;
	}
	setAttribute(k, v) {
		this._attrs[k] = String(v);
		if (k === 'id') this.id = String(v);
		if (k === 'name') { this._name = String(v); this.name = String(v); }
		if (k === 'value') this.value = String(v);
	}
	getAttribute(k) {
		if (k === 'id' && this.id) return this.id;
		return this._attrs[k] ?? null;
	}
	hasAttribute(k) {
		if (k === 'id') return this.id !== '';
		if (k === 'name') return this.name !== '';
		return k in this._attrs;
	}
	removeAttribute(k) { delete this._attrs[k]; }
	addEventListener(type, fn) { (this._listeners[type] ||= []).push(fn); }
	dispatchEvent(ev) {
		ev.target = ev.target ?? this;
		for (const fn of this._listeners[ev.type] || []) fn(ev);
		return true;
	}
	fire(type) { this.dispatchEvent({ type }); }
	querySelector(sel) { return descendants(this).find((d) => matches(d, sel)) ?? null; }
	querySelectorAll(sel) { return descendants(this).filter((d) => matches(d, sel)); }
	focus() {}
}

/** Minimal FormData over successful controls (named, checked radios). */
class FakeFormData {
	constructor(form) {
		this._entries = [];
		for (const el of descendants(form)) {
			if (!el.name || el.disabled) continue;
			if (!['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName)) continue;
			if ((el.type === 'radio' || el.type === 'checkbox') && !el.checked) continue;
			this._entries.push([el.name, el.value ?? '']);
		}
		this.initialKeys = this._entries.map(([k]) => k);
	}
	append(k, v) { this._entries.push([k, v]); }
	delete(k) { this._entries = this._entries.filter(([key]) => key !== k); }
	get(k) { return this._entries.find(([key]) => key === k)?.[1] ?? null; }
	has(k) { return this._entries.some(([key]) => key === k); }
	keys() { return this._entries.map(([k]) => k); }
}

function buildPage(templateData) {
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

	const form = new FakeEl('form');
	form.id = 'create-ticket-form';
	form.dataset = {
		i18nRequestType: 'Request type',
		i18nTemplateGeneral: 'General request',
		i18nTemplateApplied: 'Form fields filled from template {name}',
	};
	documentRoot.appendChild(form);

	const mk = (tag, id) => { const n = new FakeEl(tag); n.id = id; form.appendChild(n); return n; };
	const title = mk('input', 'title');
	const description = mk('textarea', 'description');
	const category = mk('select', 'category');
	for (const v of ['general', 'support']) {
		const o = new FakeEl('option'); o.value = v; o.textContent = v; category.appendChild(o);
	}
	category.value = 'general';
	const priority = mk('select', 'priority');
	for (const v of ['low', 'normal', 'high', 'urgent']) {
		const o = new FakeEl('option'); o.value = v; o.textContent = v; priority.appendChild(o);
	}
	priority.value = 'normal';

	// project radios: general (value '') + project 7
	const mkRadio = (value, checked) => {
		const r = new FakeEl('input');
		r.type = 'radio'; r.setAttribute('name', 'project_id'); r.value = value; r.checked = checked;
		form.appendChild(r);
		return r;
	};
	const generalRadio = mkRadio('', true);
	const projectRadio = mkRadio('7', false);

	const container = mk('div', 'tc-request-template-picker');
	const live = mk('p', 'tc-request-template-live');
	const dataEl = mk('script', 'tc-request-templates-data');
	dataEl.textContent = typeof templateData === 'string' ? templateData : JSON.stringify(templateData);

	const sandbox = { document: doc, console, window: {} };
	sandbox.window = sandbox;
	vm.createContext(sandbox);
	vm.runInContext(read('js/request-template-picker.js'), sandbox, { filename: 'request-template-picker.js' });

	return { doc, form, title, description, category, priority, generalRadio, projectRadio, container, live, sandbox };
}

const TEMPLATES = {
	7: [
		{ id: 1, name: 'Equipment', hint: 'New hardware', subject: 'New equipment request', body: 'Please provide…', category_key: 'support', priority: 'high' },
		{ id: 2, name: 'Old category', hint: '', subject: 'Legacy', body: 'Legacy body', category_key: 'gone', priority: 'low' },
	],
};

function pickProject(page) {
	page.projectRadio.checked = true;
	page.generalRadio.checked = false;
	page.projectRadio.fire('change');
}

function templateRadios(page) {
	return page.container.querySelectorAll('input[name="request_template"]');
}

test('no project selected → no template UI', () => {
	const page = buildPage(TEMPLATES);
	assert.equal(page.container.hidden, true);
});

test('picking a template prefills fields and announces', () => {
	const page = buildPage(TEMPLATES);
	pickProject(page);
	const radios = templateRadios(page);
	assert.equal(radios.length, 3); // General + 2 templates (≤6 → radios)
	radios[1].checked = true;
	radios[1].fire('change');
	assert.equal(page.title.value, 'New equipment request');
	assert.equal(page.description.value, 'Please provide…');
	assert.equal(page.category.value, 'support');
	assert.equal(page.priority.value, 'high');
	assert.equal(page.live.textContent, 'Form fields filled from template Equipment');
});

test('user-typed subject is never clobbered (NN-05)', () => {
	const page = buildPage(TEMPLATES);
	page.title.value = 'My own subject';
	page.title.fire('input');
	pickProject(page);
	const radios = templateRadios(page);
	radios[1].checked = true;
	radios[1].fire('change');
	assert.equal(page.title.value, 'My own subject');
	assert.equal(page.description.value, 'Please provide…');
});

test('draft-restored value counts as user text (baseline compare)', () => {
	const page = buildPage(TEMPLATES);
	page.title.value = 'Restored draft subject'; // programmatic, no input event
	pickProject(page);
	const radios = templateRadios(page);
	radios[0].checked = false;
	radios[1].checked = true;
	radios[1].fire('change');
	assert.equal(page.title.value, 'Restored draft subject'); // baseline ≠ template → dirty
	assert.equal(page.description.value, 'Please provide…'); // clean field DID prefill (handler live)
});

test('missing category option fails soft, other fields prefill', () => {
	const page = buildPage(TEMPLATES);
	pickProject(page);
	const radios = templateRadios(page);
	radios[2].checked = true;
	radios[2].fire('change');
	assert.equal(page.category.value, 'general'); // untouched
	assert.equal(page.title.value, 'Legacy');
	assert.equal(page.priority.value, 'low');
});

test('General pick never clears user text', () => {
	const page = buildPage(TEMPLATES);
	pickProject(page);
	page.title.value = 'typed';
	const radios = templateRadios(page);
	radios[1].checked = false;
	radios[0].checked = true;
	radios[0].fire('change');
	assert.equal(page.title.value, 'typed');
});

test('re-pick overwrites template-applied values but not user edits', () => {
	const page = buildPage(TEMPLATES);
	pickProject(page);
	let radios = templateRadios(page);
	radios[1].checked = true;
	radios[1].fire('change');
	assert.equal(page.title.value, 'New equipment request');
	// copy-edit after apply → sticky dirty
	page.description.fire('input');
	page.description.value = 'my edited body';
	page.description.fire('input');
	radios = templateRadios(page);
	radios[2].checked = true;
	radios[2].fire('change');
	assert.equal(page.description.value, 'my edited body'); // preserved
	assert.equal(page.title.value, 'Legacy'); // untouched-by-user follows new template
});

test('deselecting the project hides the picker', () => {
	const page = buildPage(TEMPLATES);
	pickProject(page);
	assert.equal(page.container.hidden, false);
	page.projectRadio.checked = false;
	page.generalRadio.checked = true;
	page.generalRadio.fire('change');
	assert.equal(page.container.hidden, true);
});

test('template names render literally, never as HTML (NN-03)', () => {
	const evil = '"><img src=x onerror=alert(1)>';
	const page = buildPage({ 7: [{ id: 9, name: evil, hint: '<b>x</b>', subject: 's', body: 'b', category_key: null, priority: null }] });
	pickProject(page);
	const names = page.container.querySelectorAll('span.portal-project-picker__name');
	assert.ok(names.some((n) => n.textContent === evil));
	const src = read('js/request-template-picker.js');
	assert.ok(!src.includes('innerHTML'), 'picker must not contain innerHTML');
});

test('malformed payload falls back to General-only without breaking (behavioral)', () => {
	const page = buildPage('{broken'); // invalid JSON present BEFORE init runs
	pickProject(page);
	const radios = templateRadios(page);
	assert.equal(radios.length, 1); // only General request
	assert.equal(radios[0].checked, true);
	page.title.value = 'still editable';
	page.title.fire('input');
	assert.equal(page.title.value, 'still editable');
});

test('more than 6 options uses the select branch', () => {
	const many = { 7: Array.from({ length: 6 }, (_, i) => ({ id: i + 1, name: 'T' + i, hint: '', subject: 'Subject ' + i, body: 'Body ' + i, category_key: null, priority: null })) };
	const page = buildPage(many);
	pickProject(page);
	const selects = page.container.querySelectorAll('select');
	assert.equal(selects.length, 1);
	assert.equal(selects[0].options.length, 7); // General + 6 templates
	selects[0].value = '0';
	selects[0].fire('change');
	assert.equal(page.title.value, 'Subject 0');
});

test('selected project with zero templates offers only General (AC-4)', () => {
	const page = buildPage({ 7: [] });
	pickProject(page);
	assert.equal(page.container.hidden, false);
	const radios = templateRadios(page);
	assert.equal(radios.length, 1);
	assert.equal(radios[0].checked, true);
});

test('dirty-everything pick announces not-applied and clobbers nothing (incl. priority/category)', () => {
	const page = buildPage(TEMPLATES);
	page.title.value = 'Mine';
	page.title.fire('input');
	page.description.value = 'My body';
	page.description.fire('input');
	page.category.value = 'support';
	page.priority.value = 'low';
	page.priority.fire('change');
	pickProject(page);
	const radios = templateRadios(page);
	radios[1].checked = true;
	radios[1].fire('change');
	// Template wants category 'support' (same value, coincidentally) and
	// priority 'high' — dirty priority must survive untouched.
	assert.equal(page.live.textContent, 'Template Equipment not applied - your entries were kept');
	assert.equal(page.title.value, 'Mine');
	assert.equal(page.description.value, 'My body');
	assert.equal(page.priority.value, 'low', 'dirty priority must never be clobbered by a pick');
	assert.equal(page.category.value, 'support');
});

test('General pick clears a stale applied announcement', () => {
	const page = buildPage(TEMPLATES);
	pickProject(page);
	let radios = templateRadios(page);
	radios[1].checked = true;
	radios[1].fire('change');
	assert.notEqual(page.live.textContent, '');
	radios = templateRadios(page);
	radios[0].checked = true;
	radios[0].fire('change');
	assert.equal(page.live.textContent, '');
});

test('touch-and-revert to the initial value is clean again', () => {
	const page = buildPage(TEMPLATES);
	page.title.value = 'x';
	page.title.fire('input');
	page.title.value = '';
	page.title.fire('input');
	pickProject(page);
	const radios = templateRadios(page);
	radios[1].checked = true;
	radios[1].fire('change');
	assert.equal(page.title.value, 'New equipment request');
});

test('portal submit posts form fields but never request_template (NN-04 behavioral)', async () => {
	const page = buildPage(TEMPLATES);
	pickProject(page);
	const radios = templateRadios(page);
	radios[0].checked = false;
	radios[1].checked = true;
	radios[1].fire('change');
	assert.equal(page.title.value, 'New equipment request');

	// Wire the real guest form handler into the same page: named fields,
	// the form attrs its init gates on, status nodes, fake FormData/API.
	page.form.setAttribute('data-guest-portal-form', 'true');
	page.form.setAttribute('data-portal-project-mode', 'radio');
	page.form.setAttribute('data-actor-is-guest', '0');
	page.form.setAttribute('data-submit-url', '/apps/ticketcheck/portal/tickets');
	page.title.setAttribute('name', 'title');
	page.description.setAttribute('name', 'description');
	page.category.setAttribute('name', 'category');
	page.priority.setAttribute('name', 'priority');
	const root = page.form.parentNode;
	for (const [tag, id] of [['div', 'ticket-form-errors'], ['ul', 'ticket-form-errors-list'], ['div', 'portal-create-submit-status']]) {
		const el = new FakeEl(tag);
		el.id = id;
		root.appendChild(el);
	}
	const submitBtn = new FakeEl('button');
	submitBtn.id = 'portal-create-submit';
	submitBtn.textContent = 'Create ticket';
	root.appendChild(submitBtn);

	let captured = null;
	let snapshotAtCall = null;
	page.sandbox.FormData = FakeFormData;
	page.sandbox.localStorage = { getItem: () => null, setItem() {}, removeItem() {} };
	page.sandbox.setTimeout = () => 0;
	page.sandbox.queueMicrotask = queueMicrotask;
	page.sandbox.TicketCheckApi = {
		postFormUrl: async (url, data) => {
			// Snapshot SYNCHRONOUSLY at call time: capturing the live
			// FakeFormData reference would let a post-call delete()
			// (moved after postFormUrl in guest-ticket-form.js) falsely
			// pass — the mutation must fail this test (audit (b)).
			snapshotAtCall = {
				hasRequestTemplate: data.has('request_template'),
				title: data.get('title'),
				description: data.get('description'),
				projectId: data.get('project_id'),
			};
			captured = { url, data };
			return { success: true, redirect: '/done' };
		},
	};
	vm.runInContext(read('js/guest-ticket-form.js'), page.sandbox, { filename: 'guest-ticket-form.js' });

	page.form.dispatchEvent({ type: 'submit', preventDefault() {}, stopImmediatePropagation() {} });
	await Promise.resolve();

	assert.ok(captured, 'guest form must post via TicketCheckApi.postFormUrl');
	assert.equal(captured.url, '/apps/ticketcheck/portal/tickets');
	assert.ok(captured.data.initialKeys.includes('request_template'), 'picker radio starts in the form data');
	assert.equal(snapshotAtCall.hasRequestTemplate, false, 'NN-04: stripped BEFORE postFormUrl is invoked (call-time snapshot)');
	assert.equal(snapshotAtCall.title, 'New equipment request');
	assert.equal(snapshotAtCall.description, 'Please provide…');
	assert.equal(snapshotAtCall.projectId, '7');
});
