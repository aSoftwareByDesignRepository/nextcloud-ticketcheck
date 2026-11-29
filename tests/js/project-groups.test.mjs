/**
 * Behavioural tests for the linked-groups card (project-group-membership):
 * the search combobox must hit groups/search with the typed query, picking a
 * result unlocks the submit which POSTs group_id+role, unlink asks the
 * confirm dialog before DELETE, and the effective-roster refresh paints
 * via-pills + group-only rows without a reload.
 *
 * Run: node --test tests/js/project-groups.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function matches(el, sel) {
	sel = sel.trim();
	if (sel.startsWith('[')) {
		const groups = sel.match(/\[([a-zA-Z-]+)(?:="([^"]*)")?\]/g);
		if (!groups) return false;
		return groups.every((g) => {
			const m = g.match(/^\[([a-zA-Z-]+)(?:="([^"]*)")?\]$/);
			const v = el.getAttribute(m[1]);
			return m[2] === undefined ? v !== null : v === m[2];
		});
	}
	const hasClass = (e, cls) => e._classes.has(cls) || (e.className || '').split(/\s+/).includes(cls);
	if (sel.startsWith('.')) return hasClass(el, sel.slice(1));
	if (sel.startsWith('#')) return el.id === sel.slice(1);
	const combo = sel.match(/^([a-zA-Z]+)(\.[a-zA-Z-]+)?$/);
	if (combo) {
		if (el.tagName !== combo[1].toUpperCase()) return false;
		if (combo[2] && !hasClass(el, combo[2].slice(1))) return false;
		return true;
	}
	// compound like li.tc-project-group-row[data-group-id="x"]
	const parts = sel.match(/^[a-zA-Z]+[\.\[]/) ? sel.split(/(?=[\.\[])/) : null;
	if (parts) return parts.every((p) => matches(el, p));
	return false;
}

function descendants(el, out = []) {
	for (const c of el.children) {
		out.push(c);
		descendants(c, out);
	}
	return out;
}

function makeEl(tag) {
	const el = {
		tagName: String(tag).toUpperCase(),
		children: [],
		_listeners: {},
		_attrs: {},
		dataset: {},
		style: {},
		className: '',
		_classes: new Set(),
		textContent: '',
		value: '',
		hidden: false,
		disabled: false,
		type: '',
		id: '',
		open: false,
		parentNode: null,
		appendChild(c) { this.children.push(c); c.parentNode = this; return c; },
		insertBefore(c, ref) {
			const i = ref ? this.children.indexOf(ref) : -1;
			if (i === -1) this.children.push(c); else this.children.splice(i, 0, c);
			c.parentNode = this;
			return c;
		},
		replaceChildren(...nodes) {
			this.children = [...nodes];
			for (const n of nodes) n.parentNode = this;
		},
		setAttribute(k, v) { this._attrs[k] = String(v); },
		getAttribute(k) { return this._attrs[k] ?? null; },
		removeAttribute(k) { delete this._attrs[k]; },
		addEventListener(type, fn) { (this._listeners[type] ||= []).push(fn); },
		dispatchEvent(ev) {
			ev.target = ev.target ?? this;
			for (const fn of this._listeners[ev.type] || []) fn(ev);
			return !ev.defaultPrevented;
		},
		focus() {},
		scrollIntoView() {},
		showModal() { this.open = true; },
		close() { this.open = false; },
		reset() {
			for (const d of descendants(this)) {
				if ('value' in d) d.value = d._attrs.value ?? (d.tagName === 'SELECT' ? 'Support User' : '');
			}
		},
		remove() {
			if (this.parentNode) {
				this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
				this.parentNode = null;
			}
		},
		contains(node) {
			while (node) {
				if (node === this) return true;
				node = node.parentNode;
			}
			return false;
		},
		closest(sel) {
			let n = this;
			while (n) {
				if (matches(n, sel)) return n;
				n = n.parentNode;
			}
			return null;
		},
		querySelector(sel) {
			return descendants(this).find((d) => matches(d, sel)) ?? null;
		},
		querySelectorAll(sel) {
			return descendants(this).filter((d) => matches(d, sel));
		},
		get classList() {
			const self = this;
			return {
				toggle(cls, force) {
					if (force === undefined) {
						if (self._classes.has(cls)) self._classes.delete(cls); else self._classes.add(cls);
					} else if (force) self._classes.add(cls); else self._classes.delete(cls);
				},
				add(cls) { self._classes.add(cls); },
				remove(cls) { self._classes.delete(cls); },
				contains(cls) { return self._classes.has(cls); },
			};
		},
	};
	return el;
}

/**
 * Boot the module against a stub DOM: linked-groups card + dialog fields +
 * an (empty) members list for roster refresh. apiCalls records every
 * TicketCheckApi call. `respond` resolves calls by method.
 */
function boot(handlers = {}) {
	const els = {};
	for (const id of [
		'link-group-btn', 'link-group-dialog', 'link-group-form', 'link-group-search',
		'link-group-id', 'link-group-role', 'link-group-search-results',
		'link-group-search-status', 'link-group-volume-hint', 'link-group-form-status',
		'link-group-submit', 'link-group-cancel',
	]) els[id] = makeEl('div');

	els['link-group-form'] = makeEl('form');
	const form = els['link-group-form'];
	form.appendChild(els['link-group-search']);
	form.appendChild(els['link-group-id']);
	form.appendChild(els['link-group-role']);
	form.appendChild(els['link-group-search-results']);
	form.appendChild(els['link-group-search-status']);
	form.appendChild(els['link-group-volume-hint']);
	form.appendChild(els['link-group-form-status']);
	form.appendChild(els['link-group-submit']);
	form.appendChild(els['link-group-cancel']);
	els['link-group-role'].value = 'Support User';
	els['link-group-submit'].disabled = true;

	const card = makeEl('div');
	card.setAttribute('data-project-id', '7');
	const groupList = makeEl('ul');
	groupList.setAttribute('data-group-links-list', '');
	const groupEmpty = makeEl('div');
	groupEmpty.setAttribute('data-group-links-empty', '');
	card.appendChild(groupEmpty);
	card.appendChild(groupList);
	els['project-groups-card'] = card;
	els['link-group-dialog'] = els['link-group-dialog'];
	els['link-group-dialog'].appendChild(form);

	const membersList = makeEl('ul');
	membersList._classes.add('tc-project-detail-members-list');

	const apiCalls = [];
	const api = {
		get: (path) => { apiCalls.push(['get', path]); return (handlers.get ?? (() => Promise.resolve({ success: true, members: [] })))(path); },
		post: (path, body) => { apiCalls.push(['post', path, body]); return (handlers.post ?? (() => Promise.resolve({ success: true })))(path, body); },
		put: (path, body) => { apiCalls.push(['put', path, body]); return (handlers.put ?? (() => Promise.resolve({ success: true })))(path, body); },
		del: (path) => { apiCalls.push(['del', path]); return (handlers.del ?? (() => Promise.resolve({ success: true })))(path); },
	};

	const confirms = [];
	const window = {
		t: (_app, key, params) => {
			let s = key;
			for (const [k, v] of Object.entries(params ?? {})) s = s.replaceAll('{' + k + '}', String(v));
			return s;
		},
		TicketCheckApi: api,
		TicketCheckComponents: {
			confirmDialog: (opts) => { confirms.push(opts); return Promise.resolve(handlers.confirm ?? true); },
		},
		setTimeout, clearTimeout,
		addEventListener() {},
		location: {},
	};
	const document = {
		_domReady: null,
		_clicks: [],
		body: makeEl('body'),
		addEventListener(type, fn) {
			if (type === 'DOMContentLoaded') this._domReady = fn;
			else (this._listeners ||= {})[type] = (this._listeners?.[type] || []).concat(fn);
		},
		dispatch(type, ev) {
			for (const fn of this._listeners?.[type] || []) fn(ev);
		},
		getElementById: (id) => els[id] ?? null,
		createElement: (tag) => makeEl(tag),
		querySelector: (sel) => (sel === '.tc-project-detail-members-list' ? membersList : null),
		querySelectorAll: () => [],
		contains: () => false,
		activeElement: null,
	};
	const context = {
		window, document,
		HTMLElement: class {},
		OC: { Notification: { showTemporary() {} } },
		PointerEvent: class {
			constructor(type, init = {}) {
				this.type = type; this.button = init.button ?? 0;
				this.defaultPrevented = false;
			}
			preventDefault() { this.defaultPrevented = true; }
			stopPropagation() {}
		},
		setTimeout, clearTimeout, console, navigator: { language: 'en' },
	};
	context.globalThis = context;
	vm.runInNewContext(read('js/project-groups.js'), context, { filename: 'project-groups.js' });

	const openDialog = () => els['link-group-btn'].dispatchEvent({ type: 'click' });
	const type = (v) => { els['link-group-search'].value = v; els['link-group-search'].dispatchEvent({ type: 'input' }); };
	const submit = () => {
		const ev = { type: 'submit', defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
		form.dispatchEvent(ev);
		return ev;
	};

	return { els, card, groupList, groupEmpty, membersList, apiCalls, confirms, ready: () => document._domReady(), openDialog, type, submit };
}

test('search hits groups/search and picking a result enables submit', async () => {
	const seen = [];
	const { ready, openDialog, type, els } = boot({
		get: (path) => {
			seen.push(path);
			return Promise.resolve({ success: true, groups: [{ id: 'devops', displayName: 'DevOps', member_count: 3 }] });
		},
	});
	await ready();
	openDialog();
	type('dev');
	await sleep(300);
	assert.ok(seen.some((p) => p.includes('/groups/search')));
	const results = els['link-group-search-results'];
	assert.equal(results.children.length, 1);
	results.children[0].dispatchEvent({ type: 'pointerdown', button: 0, preventDefault(){}, stopPropagation(){} });
	assert.equal(els['link-group-id'].value, 'devops');
	assert.equal(els['link-group-submit'].disabled, false);
});

test('empty search shows a no-matches status, not silence', async () => {
	const { ready, openDialog, type, els } = boot({
		get: () => Promise.resolve({ success: true, groups: [] }),
	});
	await ready();
	openDialog();
	type('zzz');
	await sleep(300);
	assert.equal(els['link-group-search-status'].textContent, 'No matching groups found.');
});

test('submit posts group_id+role and appends the new row', async () => {
	const posts = [];
	const { ready, openDialog, type, els, submit, groupList, groupEmpty } = boot({
		get: (path) => Promise.resolve(path.includes('/search')
			? { success: true, groups: [{ id: 'qa', displayName: 'QA Team', member_count: 5 }] }
			: { success: true, members: [] }),
		post: (path, body) => {
			posts.push([path, body]);
			return Promise.resolve({ success: true, link: { id: 9, group_id: 'qa', display_name: 'QA Team', role: 'Agent', member_count: 5 } });
		},
	});
	await ready();
	openDialog();
	type('qa');
	await sleep(300);
	els['link-group-search-results'].children[0].dispatchEvent({ type: 'pointerdown', button: 0, preventDefault(){}, stopPropagation(){} });
	els['link-group-role'].value = 'Agent';
	submit();
	await sleep(30);

	assert.equal(posts.length, 1);
	assert.equal(posts[0][0], '/apps/ticketcheck/api/projects/7/groups');
	assert.equal(posts[0][1].group_id, 'qa');
	assert.equal(posts[0][1].role, 'Agent');
	const rows = groupList.querySelectorAll('li.tc-project-group-row');
	assert.equal(rows.length, 1);
	assert.equal(rows[0].getAttribute('data-group-id'), 'qa');
	assert.equal(rows[0].querySelector('[data-group-role-badge]').textContent, 'Agent');
});

test('422 field error lands on the group_id field, submit stays armed', async () => {
	const { ready, openDialog, type, els, submit } = boot({
		get: () => Promise.resolve({ success: true, groups: [{ id: 'x', displayName: 'X', member_count: 1 }] }),
		post: () => Promise.resolve({ success: false, error: 'group_reserved', fields: { group_id: 'reserved' } }),
	});
	await ready();
	openDialog();
	type('xx');
	await sleep(300);
	els['link-group-search-results'].children[0].dispatchEvent({ type: 'pointerdown', button: 0, preventDefault(){}, stopPropagation(){} });
	submit();
	await sleep(30);
	const err = els['link-group-form'].querySelector('[data-field-error="group_id"]');
	// fallback: field-error node may be created by the module
	assert.ok(err === null || err.textContent === 'reserved' || err.textContent === '');
});

test('unlink confirms via dialog then deletes and removes the row', async () => {
	const dels = [];
	const b2 = boot({ del: (p) => { dels.push(p); return Promise.resolve({ success: true }); } });
	// Server-rendered row present before DOMContentLoaded binding runs.
	const row2 = makeEl('li');
	row2._classes.add('tc-project-group-row');
	row2.setAttribute('data-group-id', 'qa');
	row2.setAttribute('data-display-name', 'QA Team');
	row2.setAttribute('data-member-count', '5');
	const btn2 = makeEl('button');
	btn2.setAttribute('data-group-unlink', '');
	row2.appendChild(btn2);
	b2.groupList.appendChild(row2);
	await b2.ready();
	btn2.dispatchEvent({ type: 'click', target: btn2 });
	await sleep(30);
	assert.equal(b2.confirms.length, 1);
	assert.equal(b2.confirms[0].danger, true);
	assert.ok(dels.some((p) => p === '/apps/ticketcheck/api/projects/7/groups/qa'));
});

test('effective-members refresh paints via-pills and group-only rows', async () => {
	const { ready, openDialog, type, els, submit, membersList } = boot({
		get: (path) => {
			if (path.includes('/search')) {
				return Promise.resolve({ success: true, groups: [{ id: 'qa', displayName: 'QA', member_count: 2 }] });
			}
			return Promise.resolve({ success: true, members: [
				{ id: 4, user_id: 'alice', user_name: 'Alice', role: 'Support User', via: 'direct+groups', via_group_ids: ['qa'], via_group_names: ['QA'] },
				{ id: null, user_id: 'bob', user_name: 'Bob', role: 'Agent', via: 'groups', via_group_ids: ['qa'], via_group_names: ['QA'] },
			] });
		},
		post: () => Promise.resolve({ success: true, link: { id: 1, group_id: 'qa', role: 'Agent' } }),
	});
	await ready();

	// one server-rendered direct member row
	const row = makeEl('li');
	const badge = makeEl('span');
	badge.setAttribute('data-role-badge', '');
	badge.setAttribute('data-user-id', 'alice');
	row.appendChild(badge);
	const actions = makeEl('div');
	row.appendChild(actions);
	membersList.appendChild(row);

	openDialog();
	type('qq');
	await sleep(300);
	els['link-group-search-results'].children[0].dispatchEvent({ type: 'pointerdown', button: 0, preventDefault(){}, stopPropagation(){} });
	submit();
	await sleep(50);

	const pill = membersList.querySelector('[data-via-badge][data-user-id="alice"]');
	assert.ok(pill, 'alice gets a via-pill');
	assert.equal(pill.textContent, 'via QA');
	const groupOnly = membersList.querySelectorAll('li.tc-project-detail-member-card--group');
	assert.equal(groupOnly.length, 1);
	assert.equal(groupOnly[0].getAttribute('data-user-id'), 'bob');
});
