/**
 * Contract for issue #38: instance-facing brand labels must use the themed
 * instance name, never a hardcoded product name, and the translation call
 * must pass the name argument (otherwise the `%s` placeholder renders raw).
 *
 * This scans PHP templates only. The literal English product name is still
 * legitimate in l10n catalogs, comments, copyright and protocol references.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const appRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const templatesRoot = join(appRoot, 'templates')

function phpFiles(dir) {
	return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const full = join(dir, entry.name)
		if (entry.isDirectory()) {
			return phpFiles(full)
		}
		return entry.name.endsWith('.php') ? [full] : []
	})
}

const files = phpFiles(templatesRoot)

test('no template hardcodes the Back/Sign-in with Nextcloud action label', () => {
	const offenders = []
	for (const file of files) {
		const src = readFileSync(file, 'utf8')
		for (const banned of ['Back to Nextcloud', 'Sign in with Nextcloud']) {
			if (src.includes(banned)) {
				offenders.push(`${relative(appRoot, file)} contains "${banned}"`)
			}
		}
	}
	assert.deepEqual(offenders, [], offenders.join('\n'))
})

test('every back_to_nextcloud translation call passes the instance-name argument', () => {
	const offenders = []
	for (const file of files) {
		const lines = readFileSync(file, 'utf8').split('\n')
		lines.forEach((line, i) => {
			if (!line.includes('back_to_nextcloud') || !line.includes('->t(')) {
				return
			}
			// All call sites are single-line; the name argument must be present.
			if (!line.includes(',') || !line.includes('$')) {
				offenders.push(`${relative(appRoot, file)}:${i + 1} back_to_nextcloud called without the name argument`)
			}
		})
	}
	assert.deepEqual(offenders, [], offenders.join('\n'))
})

test('brand translation keys carry the %s placeholder in en catalog', () => {
	const en = JSON.parse(readFileSync(join(appRoot, 'l10n', 'en.json'), 'utf8')).translations
	for (const key of ['back_to_nextcloud', 'sign_in_with_instance']) {
		assert.ok(typeof en[key] === 'string' && en[key].includes('%s'),
			`l10n/en.json ${key} must be a parameterized "...%s..." label`)
	}
})
