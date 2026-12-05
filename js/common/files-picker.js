/**
 * Shared Nextcloud Files picker helper.
 *
 * Thin compatibility layer over @nextcloud/dialogs and the legacy
 * OC.dialogs.filepicker. It always resolves numeric Files node ids so callers
 * never need to trust or parse user-visible paths as identity.
 *
 * Canonical source: nextcloud/apps/_shared/files-picker/files-picker.js
 * Synced verbatim into consuming apps; do not edit app-local copies.
 *
 * @copyright Copyright (c) 2026 Alexander Mäule <info@software-by-design.de>
 * @license AGPL-3.0-or-later
 */
(function () {
  'use strict';

  var CANCEL_RE = /FilePicker:\s*No nodes selected/i;
  var PICKER_SAFETY_MS = 10 * 60 * 1000;

  function tr(appId, key, fallback) {
    if (window.t) {
      var out = window.t(appId || 'customercheck', key);
      if (out && out !== key) return out;
    }
    return fallback || key;
  }

  function isPickerCancelled(reason) {
    if (!reason) return false;
    if (typeof reason === 'string') return CANCEL_RE.test(reason);
    return CANCEL_RE.test((reason && reason.message) || '');
  }

  function isDirectoryInfo(info) {
    if (!info) return false;
    if (typeof info.isDirectory === 'function') {
      try {
        if (info.isDirectory()) return true;
      } catch (_) { /* ignore */ }
    }
    if (info.type === 'directory' || info.type === 'dir') return true;
    var mime = String(info.mimetype || info.mime || '').toLowerCase();
    return mime === 'httpd/unix-directory';
  }

  function fileIdFromInfo(info) {
    if (!info) return null;
    var attrs = (info.attributes && typeof info.attributes === 'object') ? info.attributes : null;
    var raw = info.id
      ?? info.fileid
      ?? info.fileId
      ?? (attrs ? (attrs.fileid ?? attrs.fileId ?? attrs.id) : null);
    var id = parseInt(String(raw ?? ''), 10);
    return Number.isFinite(id) && id > 0 ? id : null;
  }

  function extractPickerPickResult(raw) {
    if (raw == null || raw === false || raw === '') return null;
    var item = raw;
    if (Array.isArray(raw)) {
      if (!raw.length) return null;
      item = raw[0];
    }
    if (typeof item === 'string' || typeof item === 'number') {
      var stringPath = String(item).trim();
      if (!stringPath) return null;
      var stringParts = stringPath.split('/').filter(Boolean);
      return {
        path: stringPath,
        fileId: null,
        name: stringParts.length ? stringParts[stringParts.length - 1] : stringPath,
        size: null,
      };
    }
    if (typeof item !== 'object') return null;
    var fileId = fileIdFromInfo(item);
    var path = '';
    if (typeof item.path === 'string' && item.path.trim() !== '') {
      path = String(item.path).trim();
    } else if (typeof item.dirname === 'string' && typeof item.basename === 'string') {
      var dir = String(item.dirname).replace(/\/+$/, '');
      var base = String(item.basename).replace(/^\/+/, '');
      path = (dir === '/' || dir === '' ? '' : dir) + '/' + base;
    } else if (typeof item.source === 'string' && item.source.trim() !== '') {
      path = String(item.source).trim();
    } else if (typeof item.href === 'string' && item.href.trim() !== '') {
      path = String(item.href).trim();
    }
    var itemAttrs = (item.attributes && typeof item.attributes === 'object') ? item.attributes : null;
    var name = String(
      item.basename || item.displayname || item.name || item.filename
        || (itemAttrs && (itemAttrs.displayname || itemAttrs.displayName)) || '',
    ).trim()
      || (path ? path.split('/').filter(Boolean).pop() : '')
      || (fileId ? ('file ' + fileId) : '');
    if (!path && !(fileId && fileId > 0)) return null;
    var sizeRaw = item.size ?? (itemAttrs ? (itemAttrs.size ?? itemAttrs.filesize) : null);
    var size = parseInt(String(sizeRaw ?? ''), 10);
    return { path: path, fileId: fileId, name: name, size: Number.isFinite(size) && size >= 0 ? size : null };
  }

  function currentUserId() {
    try {
      if (window.OC && typeof OC.getCurrentUser === 'function') {
        var user = OC.getCurrentUser();
        if (user && user.uid) return String(user.uid);
      }
    } catch (_) { /* ignore */ }
    return '';
  }

  function normalizePickerPath(rawPath) {
    var path = String(rawPath || '').trim();
    if (!path) return '';
    try {
      if (/^https?:\/\//i.test(path)) {
        path = new URL(path, window.location.origin).pathname;
      }
    } catch (_) { /* keep original */ }
    var uid = currentUserId();
    if (uid) {
      ['/remote.php/dav/files/' + uid, '/' + uid + '/files'].forEach(function (prefix) {
        if (path.toLowerCase().indexOf(prefix.toLowerCase()) === 0) {
          path = path.slice(prefix.length);
        }
      });
    }
    path = path.replace(/^\/+/, '').replace(/\/+$/, '');
    return path ? '/' + path : '/';
  }

  function resolveFileIdViaDav(normalizedPath) {
    var uid = currentUserId();
    var path = String(normalizedPath || '').trim();
    if (!uid || !path || path === '/') return Promise.resolve(null);
    var base = '';
    try {
      if (window.OC && typeof OC.linkToRemoteBase === 'function') {
        base = String(OC.linkToRemoteBase('dav') || '');
      }
    } catch (_) { /* ignore */ }
    if (!base && window.OC && typeof OC.generateUrl === 'function') {
      base = String(OC.generateUrl('/remote.php/dav') || '');
    }
    if (!base) base = '/remote.php/dav';
    var rel = path.replace(/^\/+/, '');
    var url = base.replace(/\/+$/, '') + '/files/' + encodeURIComponent(uid) + '/'
      + rel.split('/').map(encodeURIComponent).join('/');
    var token = (window.OC && OC.requestToken) ? String(OC.requestToken) : '';
    var body = '<?xml version="1.0"?>'
      + '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
      + '<d:prop><oc:fileid/><d:displayname/></d:prop></d:propfind>';
    return fetch(url, {
      method: 'PROPFIND',
      credentials: 'same-origin',
      headers: {
        Depth: '0',
        'Content-Type': 'application/xml; charset=utf-8',
        ...(token ? { requesttoken: token } : {}),
      },
      body: body,
    }).then(function (res) {
      if (!res || !res.ok) return null;
      return res.text();
    }).then(function (xml) {
      if (!xml) return null;
      var m = String(xml).match(/<(?:[\w-]+:)?fileid[^>]*>\s*(\d+)\s*<\/(?:[\w-]+:)?fileid>/i);
      if (!m) return null;
      var id = parseInt(m[1], 10);
      return Number.isFinite(id) && id > 0 ? id : null;
    }).catch(function () { return null; });
  }

  function resolveFileSelection(pickedRaw) {
    var extracted = extractPickerPickResult(pickedRaw);
    if (!extracted) return Promise.resolve(null);
    if (extracted.fileId && extracted.fileId > 0) {
      return Promise.resolve({
        fileId: extracted.fileId,
        path: extracted.path || '/',
        name: extracted.name || ('file ' + extracted.fileId),
        size: extracted.size ?? null,
      });
    }
    var normalized = normalizePickerPath(extracted.path);
    if (!normalized || normalized === '/') return Promise.resolve(null);
    return resolveFileIdViaDav(normalized).then(function (id) {
      if (!(id > 0)) return null;
      return {
        fileId: id,
        path: normalized,
        name: extracted.name || ('file ' + id),
        size: extracted.size ?? null,
      };
    });
  }

  function normalizeMimeTypeFilter(mimeFilter) {
    if (!Array.isArray(mimeFilter) || !mimeFilter.length) return [];
    var out = [];
    var seen = Object.create(null);
    mimeFilter.forEach(function (raw) {
      var m = String(raw || '').trim().toLowerCase();
      if (!m || m === '*') return;
      if (m === 'image/jpg') m = 'image/jpeg';
      if (!seen[m]) {
        seen[m] = true;
        out.push(m);
      }
    });
    return out;
  }

  function openModernFilePicker(options) {
    return import('@nextcloud/dialogs').then(function (dialogs) {
      if (!dialogs || typeof dialogs.getFilePickerBuilder !== 'function') {
        return { __modernUnavailable: true };
      }
      var typeChoose = (dialogs.FilePickerType && dialogs.FilePickerType.Choose) || 1;
      var filter = normalizeMimeTypeFilter(options.mimeTypes);
      var picker = dialogs.getFilePickerBuilder(options.title)
        .setMultiSelect(options.multiSelect === true)
        .setMimeTypeFilter(filter)
        .allowDirectories(false)
        .setType(typeChoose)
        .build();
      var run = (typeof picker.pickNodes === 'function')
        ? picker.pickNodes().then(function (nodes) {
          if (!Array.isArray(nodes) || !nodes.length) return [];
          return Promise.all(nodes.map(resolveFileSelection));
        })
        : picker.pick().then(function (picked) {
          var rows = Array.isArray(picked) ? picked : [picked];
          return Promise.all(rows.map(resolveFileSelection));
        });
      return run.then(function (rows) {
        return rows.filter(function (row) { return row && row.fileId > 0; });
      }).catch(function (err) {
        if (isPickerCancelled(err)) return [];
        return [];
      });
    }).catch(function () { return { __modernUnavailable: true }; });
  }

  function openLegacyFilePicker(options) {
    return new Promise(function (resolve) {
      if (!window.OC || !OC.dialogs || typeof OC.dialogs.filepicker !== 'function') {
        resolve([]);
        return;
      }
      var settled = false;
      var finish = function (rows) {
        if (settled) return;
        settled = true;
        window.removeEventListener('unhandledrejection', onPickerDismiss);
        clearTimeout(safetyTimer);
        resolve(rows);
      };
      var onPickerDismiss = function (event) {
        if (!isPickerCancelled(event.reason)) return;
        event.preventDefault();
        finish([]);
      };
      window.addEventListener('unhandledrejection', onPickerDismiss);
      var safetyTimer = window.setTimeout(function () { finish([]); }, PICKER_SAFETY_MS);
      var typeChoose = OC.dialogs.FILEPICKER_TYPE_CHOOSE || 1;
      var filter = normalizeMimeTypeFilter(options.mimeTypes);
      try {
        OC.dialogs.filepicker(
          options.title,
          function (picked) {
            var rows = Array.isArray(picked) ? picked : [picked];
            Promise.all(rows.map(resolveFileSelection)).then(function (resolved) {
              finish(resolved.filter(function (row) { return row && row.fileId > 0; }));
            });
          },
          false,
          filter.length ? filter : null,
          options.multiSelect === true,
          typeChoose
        );
      } catch (err) {
        finish([]);
      }
    });
  }

  /**
   * Pick files and resolve numeric file ids.
   *
   * @param {{appId?: string, title?: string, mimeTypes?: string[], multiSelect?: boolean}} [options]
   * @returns {Promise<Array<{fileId:number,path:string,name:string,size:number|null}>>}
   */
  function pickFiles(options) {
    var opts = options || {};
    var appId = opts.appId || 'customercheck';
    var normalized = {
      title: opts.title || tr(appId, 'select_file', 'Select a file'),
      mimeTypes: Array.isArray(opts.mimeTypes) ? opts.mimeTypes : [],
      multiSelect: opts.multiSelect === true,
    };
    return openModernFilePicker(normalized).then(function (modernResult) {
      if (modernResult && modernResult.__modernUnavailable) {
        if (!(window.OC && OC.dialogs && typeof OC.dialogs.filepicker === 'function')) return [];
        return openLegacyFilePicker(normalized);
      }
      return Array.isArray(modernResult) ? modernResult : [];
    });
  }

  function pickFile(options) {
    var single = Object.assign({}, options || {}, { multiSelect: false });
    return pickFiles(single).then(function (rows) {
      return rows.length ? rows[0] : null;
    });
  }

  window.CheckFilesPicker = {
    pickFile: pickFile,
    pickFiles: pickFiles,
    extractPickerPickResult: extractPickerPickResult,
    fileIdFromInfo: fileIdFromInfo,
    normalizeMimeTypeFilter: normalizeMimeTypeFilter,
    normalizePickerPath: normalizePickerPath,
    isPickerCancelled: isPickerCancelled,
    isDirectoryInfo: isDirectoryInfo,
  };
}());
