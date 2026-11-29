/**
 * Lifecycle contract for the ticket-detail geo viewer (audit F-07):
 * mountFromHost's async lazy-load must return a REAL controller — destroy
 * before Leaflet lands prevents the mount, destroy/invalidate after the
 * mount forward to the actual map. A fire-and-forget mount leaks a
 * Leaflet instance the caller can never reach.
 *
 * Run: node --test tests/js/geo-map.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

const flush = () => new Promise((r) => setTimeout(r, 0));

function boot({ contained = true } = {}) {
	const appended = [];
	const rafQueue = [];
	const maps = [];
	let leafletLib = null;

	const host = {
		className: '',
		textContent: '',
		_attrs: { 'data-lat': '52.393521', 'data-lng': '13.056607', 'data-aria-label': 'map' },
		getAttribute(k) { return this._attrs[k] ?? null; },
		setAttribute(k, v) { this._attrs[k] = v; },
	};

	const fakeLeaflet = () => ({
		map(hostEl, opts) {
			const m = {
				hostEl, opts, removed: 0, invalidated: 0,
				setView() { return this; },
				remove() { this.removed++; },
				invalidateSize() { this.invalidated++; },
			};
			maps.push(m);
			return m;
		},
		tileLayer() { return { addTo() {} }; },
		marker() { return { addTo() {} }; },
		Icon: { Default: { mergeOptions() {} } },
	});

	const window = {
		t: (_app, msgid) => msgid,
		OC: { filePath: (_app, _dir, file) => `/apps/ticketcheck/${file}` },
		get L() { return leafletLib; },
	};

	const document = {
		head: {
			appendChild(el) {
				appended.push(el);
				// Simulate the script fetch completing — the library becomes
				// available, then onload fires (resolves leafletReady()).
				if (el.src) {
					leafletLib = fakeLeaflet();
					if (typeof el.onload === 'function') { el.onload(); }
				}
				return el;
			},
		},
		createElement(tag) { return { tag, rel: '', href: '', src: '', onload: null, onerror: null }; },
		contains() { return contained; },
	};

	const context = {
		window,
		document,
		requestAnimationFrame: (fn) => { rafQueue.push(fn); return rafQueue.length; },
		setTimeout,
		clearTimeout,
		console,
	};
	context.globalThis = context;
	vm.runInNewContext(read('js/common/geo-map.js'), context, { filename: 'geo-map.js' });

	const flushRaf = () => { const q = rafQueue.splice(0); q.forEach((fn) => { try { fn(); } catch { /* ignore */ } }); };

	return { host, window, maps, appended, flushRaf, TCGeoMap: window.TCGeoMap };
}

test('destroy before lazy-load lands prevents the mount entirely', async () => {
	const { host, maps, TCGeoMap } = boot();
	const ctl = TCGeoMap.mountFromHost(host);
	// Leaflet is not ready at call time → async path armed.
	ctl.destroy();
	await flush();
	await flush();
	assert.equal(maps.length, 0, 'destroyed controller must not mount a map');
	assert.equal(host.textContent, '', 'destroyed host shows no fallback text');
});

test('invalidate/destroy after async mount forward to the real map', async () => {
	const { host, maps, flushRaf, TCGeoMap } = boot();
	const ctl = TCGeoMap.mountFromHost(host);
	await flush();
	await flush();
	assert.equal(maps.length, 1, 'one Leaflet map mounted after load');

	ctl.invalidate();
	flushRaf();
	// viewer.invalidate schedules rAF + a 50ms timeout — rAF ran at least once.
	assert.ok(maps[0].invalidated >= 1, 'invalidate must reach the mounted map');

	ctl.destroy();
	assert.equal(maps[0].removed, 1, 'destroy must remove the mounted map');
	assert.equal(host.textContent, '', 'destroy clears the host');
});

test('host without finite coords mounts nothing and degrades safely', async () => {
	const { host, maps, TCGeoMap } = boot();
	host._attrs['data-lat'] = 'north';
	const ctl = TCGeoMap.mountFromHost(host);
	await flush();
	assert.equal(maps.length, 0);
	assert.doesNotThrow(() => { ctl.invalidate(); ctl.destroy(); });
});
