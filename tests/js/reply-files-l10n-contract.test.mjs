import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const appRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const js = readFileSync(join(appRoot, 'js', 'ticket-detail.js'), 'utf8')
const en = JSON.parse(readFileSync(join(appRoot, 'l10n', 'en.json'), 'utf8'))

test('reply_files_not_emailed uses a named browser placeholder everywhere it is wired', () => {
	const source = en.translations.reply_files_not_emailed
	assert.equal(typeof source, 'string')
	assert.match(source, /\{files\}/, 'catalog value must expose {files}')
	assert.doesNotMatch(source, /%s/, 'browser-rendered catalog value must not keep positional %s')

	const callStart = js.indexOf("'reply_files_not_emailed'")
	assert.notEqual(callStart, -1, 'reply_files_not_emailed call missing')
	const call = js.slice(callStart, callStart + 420)
	assert.match(call, /\{\s*files: omittedNames\s*\}/,
		'tSafe must pass an object named files, never a positional array')
})
