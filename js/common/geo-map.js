/**
 * TicketCheck geo map — read-only pin viewer on the ticket detail page.
 * Vendored Leaflet only (no CDN); tile URL is the fixed OSM template for
 * v1 (configurable tiles are a documented backlog item, spec NH-04).
 */
(function () {
	'use strict';

	// Single-host template keeps CSP img-src to one origin
	// (https://tile.openstreetmap.org) — no wildcard subdomain needed.
	var TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
	var TILE_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>';

	function t(key) {
		return typeof window.t === 'function' ? window.t('ticketcheck', key) : key;
	}

	var leafletPromise = null;

	/**
	 * Lazy-load vendored Leaflet (css + js) — the detail page only pulls
	 * the library when the ticket actually carries coordinates.
	 * @returns {Promise<boolean>} resolves true when window.L is usable
	 */
	function loadLeaflet() {
		if (leafletReady()) { return Promise.resolve(true); }
		if (leafletPromise) { return leafletPromise; }
		leafletPromise = new Promise(function (resolve) {
			if (!window.OC || typeof window.OC.filePath !== 'function') { resolve(false); return; }
			var done = function () { resolve(leafletReady()); };
			var link = document.createElement('link');
			link.rel = 'stylesheet';
			link.href = window.OC.filePath('ticketcheck', 'css', 'vendor/leaflet/leaflet.css');
			document.head.appendChild(link);
			var script = document.createElement('script');
			script.src = window.OC.filePath('ticketcheck', 'js', 'vendor/leaflet/leaflet.js');
			script.onload = done;
			script.onerror = function () { resolve(false); };
			document.head.appendChild(script);
		});
		return leafletPromise;
	}

	function leafletReady() {
		return typeof window.L !== 'undefined' && window.L && window.L.map;
	}

	function markerIconBase() {
		return (window.OC && typeof window.OC.filePath === 'function')
			? window.OC.filePath('ticketcheck', 'img', 'leaflet')
			: (((window.OC && typeof OC.getRootPath === 'function') ? OC.getRootPath() : '') + '/apps/ticketcheck/img/leaflet');
	}

	function ensureDefaultIcon() {
		if (!leafletReady()) { return; }
		try {
			// Leaflet resolves default icons as imagePath + 'marker-icon.png'
			// — passing absolute icon*Url options gets prefixed by the
			// detected imagePath anyway and 404s. Set the directory instead.
			window.L.Icon.Default.mergeOptions({
				imagePath: markerIconBase() + '/',
				iconSize: [25, 41],
				iconAnchor: [12, 41],
				popupAnchor: [1, -34],
				shadowSize: [41, 41],
			});
		} catch (_) { /* ignore */ }
	}

	/**
	 * Read-only pin viewer — shows the stored defect location; no click or
	 * drag interaction. Mounting inside a reveal panel requires
	 * invalidate() after the container becomes visible.
	 *
	 * @param {object} opts
	 * @param {HTMLElement} opts.host
	 * @param {number} opts.lat
	 * @param {number} opts.lng
	 * @param {string} [opts.ariaLabel]
	 * @returns {{ destroy: () => void, invalidate: () => void }}
	 */
	function mountPinViewer(opts) {
		var o = opts || {};
		var host = o.host;
		var lat = Number(o.lat);
		var lng = Number(o.lng);
		if (!host || !leafletReady() || !Number.isFinite(lat) || !Number.isFinite(lng)) {
			return { destroy() { if (host) { host.textContent = ''; } }, invalidate() {} };
		}
		ensureDefaultIcon();
		host.className = (host.className + ' tc-geo-map tc-geo-map--viewer').trim();
		if (typeof o.ariaLabel === 'string' && o.ariaLabel !== '') {
			host.setAttribute('role', 'region');
			host.setAttribute('aria-label', o.ariaLabel);
		}
		var map = window.L.map(host, {
			zoomControl: true,
			attributionControl: true,
			dragging: false,
			scrollWheelZoom: false,
			doubleClickZoom: false,
			boxZoom: false,
			keyboard: false,
			tap: false,
			touchZoom: false,
		}).setView([lat, lng], 16);
		window.L.tileLayer(TILE_URL, {
			maxZoom: 19,
			attribution: TILE_ATTRIBUTION,
		}).addTo(map);
		window.L.marker([lat, lng], { keyboard: false }).addTo(map);
		var invalidate = function () {
			try { map.invalidateSize(true); } catch (_) { /* ignore */ }
		};
		requestAnimationFrame(function () { invalidate(); setTimeout(invalidate, 50); });
		return {
			destroy() { try { map.remove(); } catch (_) { /* ignore */ } host.textContent = ''; },
			invalidate,
		};
	}

	/**
	 * Boot helper for templates carrying a data-geo host div.
	 * Reads data-lat / data-lng / data-aria-label; degrades to text when
	 * the tile library cannot load (NN-availability: never a dead gray box).
	 */
	function mountFromHost(host) {
		if (!host) { return { destroy() {}, invalidate() {} }; }
		var lat = Number(host.getAttribute('data-lat'));
		var lng = Number(host.getAttribute('data-lng'));
		if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
			return { destroy() {}, invalidate() {} };
		}
		if (leafletReady()) {
			return mountPinViewer({
				host: host,
				lat: lat,
				lng: lng,
				ariaLabel: host.getAttribute('data-aria-label') || '',
			});
		}
		var viewer = null;
		var destroyed = false;
		loadLeaflet().then(function (ok) {
			if (destroyed || !ok || !document.contains(host)) {
				if (!destroyed && document.contains(host)) {
					host.className = (host.className + ' tc-geo-map tc-geo-map--unavailable').trim();
					host.setAttribute('role', 'status');
					host.textContent = t('map_unavailable');
				}
				return;
			}
			viewer = mountPinViewer({
				host: host,
				lat: lat,
				lng: lng,
				ariaLabel: host.getAttribute('data-aria-label') || '',
			});
		});
		return {
			// The async mount must not be a fire-and-forget orphan — the
			// caller's destroy/invalidate forward to the real viewer once
			// Leaflet has landed.
			destroy() {
				destroyed = true;
				if (viewer) { viewer.destroy(); viewer = null; }
			},
			invalidate() { if (viewer) { viewer.invalidate(); } },
		};
	}

	window.TCGeoMap = {
		loadLeaflet: loadLeaflet,
		mountPinViewer: mountPinViewer,
		mountFromHost: mountFromHost,
		leafletReady: leafletReady,
	};
})();
