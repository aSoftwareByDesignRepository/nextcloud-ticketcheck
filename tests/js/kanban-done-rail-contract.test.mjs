import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * Issue #42 — collapsed Done rail contract.
 *
 * When done tickets are hidden (hide_done=1, the controller default) the
 * empty closed/done column must render as a slim drop rail instead of a
 * full empty column. The rail is a presentation modifier on the REAL
 * column element: data-kanban-status, the h2 id, [data-kanban-count] and
 * [data-kanban-cards] all survive so kanban-dnd.js keeps working.
 *
 * These are source-contract assertions (the app templates need the NC
 * runtime and cannot be rendered in node); the rendered geometry and the
 * select-to-done flow are covered by e2e/kanban-done-rail.spec.js.
 */

const appRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const template = readFileSync(join(appRoot, 'templates/tickets-kanban.php'), 'utf8')
const viewToggle = readFileSync(join(appRoot, 'templates/common/tickets-view-toggle.php'), 'utf8')
const css = readFileSync(join(appRoot, 'css/app.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '')
const js = readFileSync(join(appRoot, 'js/kanban-dnd.js'), 'utf8')

function escapeRegExp(value) {
	return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

function ruleBodies(selector) {
	const re = new RegExp(escapeRegExp(selector) + '\\s*\\{([^}]*)\\}', 'g')
	return [...css.matchAll(re)].map((m) => m[1])
}

function ruleBody(selector) {
	const bodies = ruleBodies(selector)
	assert.ok(bodies.length > 0, `Missing CSS rule for ${selector}`)
	return bodies.join('\n')
}

test('template computes the rail only for empty closed columns while done is hidden', () => {
	assert.match(template, /\$kanbanHideDone\s*=.*currentFilters'\]\['hide_done'\].*!==\s*'0'/,
		'hide_done must be read from currentFilters with the same string convention as the filter checkbox')
	assert.match(template, /\$railStatus\s*===\s*'done'/, 'the built-in done key must qualify as closed')
	assert.match(template, /stateClass'\]\s*\?\?\s*''\)\s*===\s*'closed'/,
		'custom closed statuses must qualify via stateClass=closed')
	assert.match(template, /\$railItems\s*===\s*\[\]/, 'a non-empty closed column must never collapse (e.g. status=done filter)')
	assert.ok(template.includes('$kanbanRailColumns[$railStatus] = true'), 'rail status map must be populated')
})

test('board and column carry the rail modifier classes', () => {
	assert.ok(template.includes('tc-kanban--done-rail'), 'board modifier tc-kanban--done-rail missing')
	assert.ok(template.includes('tc-kanban__column--rail'), 'column modifier tc-kanban__column--rail missing')
	assert.match(template, /class="tc-kanban<\?php if \(\$kanbanHasRail\): \?> tc-kanban--done-rail/,
		'board modifier must be conditional on at least one rail')
	assert.match(template, /tc-kanban__column--rail<\?php endif; \?>"/,
		'column modifier must be conditional per column')
})

test('rail keeps the DnD/count/aria hooks of the original done column', () => {
	// The status attribute is emitted by the shared column loop for every
	// status, including the built-in done column (fallback statusOptions).
	assert.match(template, /data-kanban-status="<\?php p\(\$status\); \?>"/,
		'column loop must keep emitting data-kanban-status for done')
	assert.ok(template.includes("'key' => 'done'"), 'built-in done status fallback must remain in the template')
	assert.match(template, /data-kanban-cards/, 'cards list hook must survive in the rail')
	assert.match(template, /data-kanban-count/, 'count hook must survive in the rail')
	assert.match(template, /id="tc-kanban-col-<\?php p\(\$status\); \?>"/, 'h2 id must survive for aria-labelledby')
	assert.match(template, /aria-labelledby="tc-kanban-col-<\?php p\(\$status\); \?>"/, 'section must keep its accessible name binding')
	assert.match(template, /aria-describedby="<\?php p\(\$kanbanRailHintId\); \?>"/, 'rail must expose the drop hint as its description')
	assert.match(template, /tabindex="-1"/, 'rail section must be programmatically focusable for the JS focus handoff')
})

test('rail renders the drop hint with the provisioned l10n key and a check icon', () => {
	assert.ok(template.includes('kanban_done_drop_hint'), 'drop hint l10n key missing')
	assert.match(template, /IconCatalog::render\('check-circle'\)/, 'drop hint needs a check icon')
	const hintBlock = template.slice(template.indexOf('tc-kanban__rail-hint'), template.indexOf('tc-kanban__rail-expand'))
	assert.match(hintBlock, /tc-sr-only/, 'hint text must be visually hidden (icon is the visual affordance)')
})

test('rail expand control is a real GET anchor with hide_done=0 and an accessible name', () => {
	const expandStart = template.indexOf('class="tc-kanban__rail-expand"')
	assert.ok(expandStart > -1, 'rail expand link missing')
	const anchorHead = template.slice(Math.max(0, expandStart - 400), expandStart + 700)
	assert.match(anchorHead, /<a\b/, 'expand control must be an anchor')
	assert.match(anchorHead, /href="<\?php p\(\$kanbanShowDoneUrl\); \?>"/, 'expand anchor must use the computed show-done URL')
	assert.match(anchorHead, /show_done_tickets/, 'expand control must label itself with show_done_tickets')
	assert.match(anchorHead, /aria-label="<\?php p\(\$l->t\('show_done_tickets'\)\); \?>"/, 'expand anchor needs an aria-label')
	assert.match(anchorHead, /title="<\?php p\(\$l->t\('show_done_tickets'\)\); \?>"/, 'expand anchor needs a visible tooltip title')
	assert.match(anchorHead, /IconCatalog::render\('eye'\)/, 'expand anchor needs an icon')
	// No nested form inside the rail (the expand is a plain link).
	const railBodyStart = template.indexOf('<div class="tc-kanban__rail-body">')
	const railBodyEnd = template.indexOf('</div>', template.indexOf('tc-kanban__rail-expand'))
	const railBody = template.slice(railBodyStart, railBodyEnd)
	assert.doesNotMatch(railBody, /<form\b/, 'rail must not contain a nested form')
})

test('show-done URL reuses the view-toggle query builder and forces hide_done=0', () => {
	assert.match(template, /is_callable\(\$ticketViewLink \?\? null\)/, 'template should reuse the shared view-toggle helper when present')
	assert.match(template, /\$ticketViewLink\('ticketcheck\.ticket\.kanban', \$kanbanShowDoneQuery\)/,
		'rail URL must pass the merged filter query to the shared helper')
	// The merge starts from every active currentFilter (so resource/team and
	// other keys survive) and forces hide_done=0 last.
	assert.ok(
		template.includes("foreach ((array)($_['currentFilters'] ?? []) as $kanbanFilterKey => $kanbanFilterValue)"),
		'rail URL must merge the full currentFilters map',
	)
	assert.match(template, /\$kanbanShowDoneQuery\['hide_done'\] = '0'/, 'show-done URL must force hide_done=0')
	assert.match(viewToggle, /function \(string \$routeName, array \$overrides = \[\]\)/,
		'view-toggle helper must accept per-link query overrides')
	assert.match(viewToggle, /\$query\[\$overrideKey\] = \(string\) \$overrideValue/,
		'overrides must be merged into the preserved filter query')
	// Fallback builder also merges currentFilters and forces hide_done=0.
	assert.match(template, /linkToRoute\('ticketcheck\.ticket\.kanban'\)/, 'URL must target the kanban route')
})

test('CSS lays the rail out as a fixed 3.5rem flex strip on desktop', () => {
	const board = ruleBody('#app-content.tc-app .tc-kanban--done-rail')
	assert.match(board, /display:\s*flex/, 'rail board must switch to a flex row')
	assert.match(board, /align-items:\s*stretch/, 'rail must stretch to full board height')

	const rail = ruleBody('#app-content.tc-app .tc-kanban--done-rail .tc-kanban__column--rail')
	assert.match(rail, /flex:\s*0 0 3\.5rem/, 'rail flex-basis must be 3.5rem')
	assert.match(rail, /width:\s*3\.5rem/, 'rail width must be 3.5rem')
	assert.match(rail, /min-width:\s*3\.5rem/, 'rail min-width must be 3.5rem')

	const normal = ruleBody('#app-content.tc-app .tc-kanban--done-rail .tc-kanban__column:not(.tc-kanban__column--rail)')
	assert.match(normal, /flex:\s*1 1 0/, 'active columns must share the freed width')
	assert.match(normal, /min-width:\s*0/, 'active columns must remain shrinkable')
})

test('CSS keeps rail hooks usable: hidden list, vertical label, 44px control, focus + dragover', () => {
	const cards = ruleBody('#app-content.tc-app .tc-kanban__column--rail .tc-kanban__cards')
	assert.match(cards, /display:\s*none/, 'rail cards list may be display:none (drop listeners are on the section)')

	const label = ruleBody('#app-content.tc-app .tc-kanban--done-rail .tc-kanban__column--rail .tc-kanban__column-label')
	assert.match(label, /writing-mode:\s*vertical-rl/, 'rail title label should use vertical writing mode')

	const expand = ruleBody('#app-content.tc-app .tc-kanban__rail-expand')
	assert.match(expand, /min-height:\s*var\(--tc-touch-min, 44px\)/, 'expand control needs a 44px hit area')
	assert.match(expand, /min-width:\s*var\(--tc-touch-min, 44px\)/, 'expand control needs a 44px hit area')

	const focus = ruleBody('#app-content.tc-app .tc-kanban__rail-expand:focus-visible')
	assert.match(focus, /outline:\s*2px solid var\(--color-primary-element/, 'expand needs a visible focus outline token')

	const dragover = ruleBody('#app-content.tc-app .tc-kanban__column--rail.tc-kanban__column--dragover')
	assert.ok(dragover.length > 0, 'rail must participate in the column dragover state')

	const railFocus = ruleBody('#app-content.tc-app .tc-kanban__column--rail:focus-visible')
	assert.match(railFocus, /outline:/, 'programmatic rail focus needs a visible style')

	assert.ok(css.includes('@media (prefers-reduced-motion: reduce)') && css.includes('.tc-kanban__rail-expand'),
		'rail transitions must be disabled under reduced motion')
})

test('CSS provides a mobile strip inside the existing 768.98px breakpoint', () => {
	const mobileBlock = css.slice(css.indexOf('@media (max-width: 768.98px)'))
	// The first 768 block is the pre-existing grid rule; find the rail one.
	const railMobile = mobileBlock.slice(mobileBlock.indexOf('.tc-kanban--done-rail .tc-kanban__column--rail'))
	assert.ok(railMobile.length > 0, 'rail needs mobile layout rules in the existing breakpoint')
	assert.match(railMobile.slice(0, 600), /flex-direction:\s*row/, 'rail becomes a horizontal strip on phones')
})

test('CSS resets the native select arrow for issue #43', () => {
	const select = ruleBody('#app-content.tc-app .tc-kanban__status-select')
	assert.match(select, /background-image:\s*none/, 'select background arrow must be reset')
	assert.match(select, /appearance:\s*none/, 'appearance:none must remain')
	const ms = ruleBody('#app-content.tc-app .tc-kanban__status-select::-ms-expand')
	assert.match(ms, /display:\s*none/, 'ms-expand arrow must be hidden')
})

test('kanban-dnd.js removes the card and bumps the rail count only after a successful write', () => {
	assert.ok(js.includes("classList.contains('tc-kanban__column--rail')"), 'JS must detect the rail target')
	assert.ok(js.includes('function bumpRailCount'), 'rail count helper missing')
	assert.match(js, /count\.textContent = '\(' \+ next \+ '\)'/, 'rail count must keep the (N) format')

	const successCheck = js.indexOf('data.success !== true')
	const railBranch = js.indexOf("classList.contains('tc-kanban__column--rail')")
	const remove = js.indexOf('card.remove()')
	assert.ok(successCheck > -1 && railBranch > successCheck, 'rail branch must run after the success check')
	assert.ok(remove > railBranch, 'card removal must happen inside the rail success branch')

	// Failure path must not remove the card.
	const catchStart = js.indexOf('.catch(function (err) {')
	const finallyStart = js.indexOf('.finally(function () {')
	assert.ok(catchStart > -1 && finallyStart > catchStart, 'catch/finally structure missing')
	const catchBlock = js.slice(catchStart, finallyStart)
	assert.doesNotMatch(catchBlock, /card\.remove\(\)/, 'failed moves must keep the card in place')
})

test('kanban-dnd.js keeps the cards/count/status hooks and drop delegation', () => {
	assert.match(js, /querySelectorAll\('\[data-kanban-status\]'\)/, 'columns NodeList must still use data-kanban-status')
	assert.match(js, /column\.querySelector\('\[data-kanban-cards\]'\)/, 'refreshColumn must still resolve the cards list')
	assert.match(js, /targetColumn\.querySelector\('\[data-kanban-cards\]'\)/, 'move path must still resolve the target cards list')
	assert.match(js, /querySelector\('\[data-kanban-count\]'\)/, 'count node lookup must survive')
	assert.match(js, /column\.addEventListener\('drop'/, 'drop listeners stay on the column section (rail included)')
})
