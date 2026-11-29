import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * Kanban transition contract.
 *
 * js/kanban-dnd.js carries a client-side mirror of Ticket::TRANSITIONS
 * so drag-and-drop can reject illegal moves before the API call and so
 * each card's select keeps offering only legal targets after a move.
 * The server remains authoritative; this test pins the mirror so it can
 * never silently drift from the PHP single source of truth.
 */

const appRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const js = readFileSync(join(appRoot, 'js/kanban-dnd.js'), 'utf8')
const php = readFileSync(join(appRoot, 'lib/Db/Ticket.php'), 'utf8')
const template = readFileSync(join(appRoot, 'templates/tickets-kanban.php'), 'utf8')

function parseJsTransitions() {
	const m = js.match(/const STATUS_TRANSITIONS = \{([\s\S]*?)\};/)
	assert.ok(m, 'STATUS_TRANSITIONS map missing in kanban-dnd.js')
	const map = {}
	for (const line of m[1].split('\n')) {
		const e = line.match(/^\s*(\w+):\s*\[([^\]]*)\]/)
		if (e) {
			map[e[1]] = e[2].split(',').map((s) => s.trim().replace(/['"]/g, '')).filter(Boolean)
		}
	}
	return map
}

function parsePhpTransitions() {
	const m = php.match(/TRANSITIONS = \[([\s\S]*?)\];/)
	assert.ok(m, 'TRANSITIONS constant missing in Ticket.php')
	const map = {}
	const re = /self::STATUS_(\w+)\s*=>\s*\[([\s\S]*?)\]/g
	for (const e of php.matchAll(re)) {
		map[e[1].toLowerCase()] = [...e[2].matchAll(/self::STATUS_(\w+)/g)].map((s) => s[1].toLowerCase())
	}
	return map
}

test('JS transition mirror is identical to Ticket::TRANSITIONS', () => {
	const jsMap = parseJsTransitions()
	const phpMap = parsePhpTransitions()
	assert.deepEqual(Object.keys(phpMap).sort(), ['done', 'in_progress', 'new', 'waiting'])
	assert.deepEqual(jsMap, phpMap, 'JS mirror drifted from PHP SSoT')
})

test('done state only allows reopen to in_progress', () => {
	const phpMap = parsePhpTransitions()
	assert.deepEqual(phpMap.done, ['in_progress'], 'done must be terminal except reopen')
})

test('drag guard checks select options before the API call', () => {
	const guard = js.indexOf('legalTargets')
	const api = js.indexOf("api.put(")
	assert.ok(guard > -1, 'missing legal-targets pre-flight check')
	assert.ok(guard < api, 'illegal drags must be rejected before the API call')
})

test('card select re-renders legal options after a successful move', () => {
	assert.ok(js.includes('rebuildStatusOptions'), 'options must rebuild after move')
	const badge = js.indexOf('updateCardBadge(card, newStatus)')
	const rebuild = js.indexOf('rebuildStatusOptions(card, newStatus)')
	assert.ok(rebuild > badge, 'options rebuild must run with the new status')
})

test('server template renders allowedTransitionTargets per card', () => {
	assert.ok(
		template.includes('Ticket::allowedTransitionTargets'),
		'kanban card select must be built from allowedTransitionTargets',
	)
})
