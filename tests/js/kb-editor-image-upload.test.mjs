import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const appRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');

/**
 * Regression (customer report 2026-12-14, "TicketCheck: Fehlermeldung"):
 * inserting an image into a KB article via the IMG button failed AFTER a
 * successful upload (HTTP 200, `success: true`, `imageUrl` returned) with
 * "can't access property \"hideUploadProgress\", this is undefined".
 *
 * Root cause: `SimpleEditor.uploadImage()` chained
 * `.then(function (data) { this.hideUploadProgress(); ... })`. A regular
 * function callback does not inherit the class instance as `this` — under
 * the file's `'use strict'` it is `undefined` — so the success branch threw
 * before `insertImageIntoEditor()` ran and the image was never inserted.
 * The neighbouring `.catch(error => ...)` already used an arrow function,
 * which is why failures behaved correctly but successes crashed.
 *
 * Invariant guarded here: no `.then/.catch/.finally(function ...)` callback
 * in kb-editor.js may reference `this.`; promise callbacks that need the
 * editor instance must be arrow functions.
 */

const read = (rel) => readFileSync(path.join(appRoot, rel), 'utf8');

// Brace matcher that skips string literals, template literals and comments.
function matchBrace(src, openIdx) {
	let depth = 0;
	let i = openIdx;
	const n = src.length;
	let mode = null; // null | "'" | '"' | '`' | 'line' | 'block'
	while (i < n) {
		const c = src[i];
		const next = src[i + 1] || '';
		if (mode === 'line') {
			if (c === '\n') mode = null;
		} else if (mode === 'block') {
			if (c === '*' && next === '/') { mode = null; i++; }
		} else if (mode === "'" || mode === '"' || mode === '`') {
			if (c === '\\') i++;
			else if (c === mode) mode = null;
		} else if (c === '/' && next === '/') {
			mode = 'line'; i++;
		} else if (c === '/' && next === '*') {
			mode = 'block'; i++;
		} else if (c === "'" || c === '"' || c === '`') {
			mode = c;
		} else if (c === '{') {
			depth++;
		} else if (c === '}') {
			depth--;
			if (depth === 0) return i;
		}
		i++;
	}
	return -1;
}

test('KB image upload success handler is an arrow function keeping the editor `this`', () => {
	const src = read('js/kb-editor.js');
	assert.match(
		src,
		/api\.postForm\('\/apps\/ticketcheck\/kb\/images\/upload', formData\)\s*\n\s*\.then\(\(data\) => \{/,
		'uploadImage() must chain .then((data) => ...) — a regular function loses `this` under strict mode',
	);
});

test('KB image upload success branch hides progress and inserts the image', () => {
	const src = read('js/kb-editor.js');
	const def = src.match(/\n\s*uploadImage\(file\)\s*\{/);
	assert.ok(def, 'kb-editor.js must define the uploadImage(file) method');
	const openIdx = def.index + def[0].length - 1;
	const closeIdx = matchBrace(src, openIdx);
	assert.notEqual(closeIdx, -1, 'uploadImage() body must be brace-balanced');
	const body = src.slice(openIdx, closeIdx + 1);
	assert.match(body, /this\.hideUploadProgress\(\)/, 'uploadImage must hide the upload progress');
	assert.match(body, /this\.insertImageIntoEditor\(data\.imageUrl\)/, 'success branch must insert the uploaded image');
	assert.match(body, /\.then\(\(data\) => \{/, 'success handler must be an arrow function');
	assert.match(body, /\.catch\(error => \{/, 'failure handler must stay an arrow function');
	assert.doesNotMatch(body, /\.(then|catch|finally)\(\s*(async\s+)?function\b/, 'uploadImage must not chain regular-function promise callbacks');
});

test('no regular-function promise callback in kb-editor.js uses `this`', () => {
	const src = read('js/kb-editor.js');
	const re = /\.(then|catch|finally)\(\s*(async\s+)?function\s*\([^)]*\)\s*\{/g;
	const offenders = [];
	let m;
	while ((m = re.exec(src)) !== null) {
		const openIdx = m.index + m[0].length - 1;
		const closeIdx = matchBrace(src, openIdx);
		assert.notEqual(closeIdx, -1, `unbalanced braces after .${m[1]}(function at offset ${m.index}`);
		const body = src.slice(openIdx, closeIdx + 1);
		if (/\bthis\./.test(body)) {
			const line = src.slice(0, m.index).split('\n').length;
			offenders.push(`js/kb-editor.js:${line} .${m[1]}(function...) uses this.`);
		}
	}
	assert.deepEqual(offenders, [], `regular-function promise callbacks must not use this:\n${offenders.join('\n')}`);
});
