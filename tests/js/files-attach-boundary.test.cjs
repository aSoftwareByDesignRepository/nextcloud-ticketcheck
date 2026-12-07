const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');

const SOURCE = fs.readFileSync('js/files-attach.js', 'utf8');
const MIB = 1024 * 1024;

function harnessHtml() {
	const source = SOURCE.replace(/<\/script/gi, '<\\/script');
	return `<!doctype html>
<html><body>
<form id="ticket-form">
	<input type="file" name="device_attachments[]" multiple data-device-input>
	<div class="tc-files-attach" data-tc-files-attach data-tc-files-attach-mode="pending">
		<button type="button" data-tc-files-attach-open>open</button>
		<span data-tc-files-attach-status role="status" aria-live="polite"></span>
	</div>
</form>
<script>
window.__pickerQueue = [];
window.__pickerCalls = [];
window.CheckFilesPicker = {
	pickFiles: function (options) {
		window.__pickerCalls.push({ multiSelect: Boolean(options && options.multiSelect) });
		return Promise.resolve(window.__pickerQueue.shift() || []);
	},
};
</script>
<script>${source}</script>
</body></html>`;
}

function rows(count, startId = 1, size = 1024) {
	return Array.from({ length: count }, function (_, index) {
		const id = startId + index;
		return { fileId: id, name: 'boundary-' + id + '.pdf', size };
	});
}

function range(startId, endId) {
	return Array.from({ length: endId - startId + 1 }, function (_, index) { return startId + index; });
}

async function launchBrowser() {
	return chromium.launch({
		headless: true,
		executablePath: process.env.E2E_CHROMIUM_EXECUTABLE || undefined,
	});
}

async function newHarnessPage(browser) {
	const page = await browser.newPage();
	const pageErrors = [];
	page.on('pageerror', function (error) { pageErrors.push(error); });
	await page.setContent(harnessHtml(), { waitUntil: 'domcontentloaded' });
	await page.waitForSelector('input[name="attachment_file_ids"]', { state: 'attached' });
	assert.deepEqual(pageErrors, []);
	return page;
}

async function flushHarness(page) {
	await page.evaluate(function () {
		return new Promise(function (resolve) { window.setTimeout(resolve, 0); });
	});
}

async function pickRows(page, pickedRows) {
	const before = await page.evaluate(function () { return window.__pickerCalls.length; });
	await page.evaluate(function (value) { window.__pickerQueue.push(value); }, pickedRows);
	await page.click('[data-tc-files-attach-open]');
	await page.waitForFunction(function (expected) {
		return window.__pickerCalls.length === expected;
	}, before + 1);
	await flushHarness(page);
}

async function clickWithoutPicker(page) {
	await page.click('[data-tc-files-attach-open]');
	await flushHarness(page);
}

async function selectedIds(page) {
	return page.$eval('input[name="attachment_file_ids"]', function (input) { return JSON.parse(input.value); });
}

async function badgeCount(page) {
	return page.locator('[data-tc-files-attach-list] .tc-files-attach__selected').count();
}

async function pickerCalls(page) {
	return page.evaluate(function () { return window.__pickerCalls.length; });
}

async function statusText(page) {
	return page.locator('[data-tc-files-attach-status]').textContent();
}

async function setDeviceFiles(page, specs) {
	await page.evaluate(function (fileSpecs) {
		const input = document.querySelector('[data-device-input]');
		const transfer = new DataTransfer();
		fileSpecs.forEach(function (spec) {
			transfer.items.add(new File([new Uint8Array(spec.size)], spec.name, { type: 'text/plain' }));
		});
		input.files = transfer.files;
		input.dispatchEvent(new Event('change', { bubbles: true }));
	}, specs);
	await flushHarness(page);
}

test('files attach pending picker accounting exact boundaries', async function (t) {
	const browser = await launchBrowser();
	try {
		await t.test('ten valid rows are accepted, the eleventh is rejected, and a full selection does not reopen the picker', async function () {
			const page = await newHarnessPage(browser);
			try {
				await pickRows(page, rows(11, 1, 1024));
				assert.deepEqual(await selectedIds(page), range(1, 10));
				assert.equal(await badgeCount(page), 10);
				assert.equal(await pickerCalls(page), 1);
				assert.match(await statusText(page), /limit/i);

				await clickWithoutPicker(page);
				assert.equal(await pickerCalls(page), 1);
				assert.deepEqual(await selectedIds(page), range(1, 10));
			} finally {
				await page.close();
			}
		});

		await t.test('duplicates do not consume slots in one batch or after remove and re-add', async function () {
			const page = await newHarnessPage(browser);
			try {
				const batch = rows(9, 1, 1024);
				batch.push({ fileId: 9, name: 'boundary-9.pdf', size: 1024 });
				batch.push({ fileId: 10, name: 'boundary-10.pdf', size: 1024 });
				await pickRows(page, batch);
				assert.deepEqual(await selectedIds(page), range(1, 10));
				assert.equal(await badgeCount(page), 10);
				assert.doesNotMatch(await statusText(page), /limit/i);

				await page.locator('[data-tc-files-attach-list] .tc-files-attach__remove').nth(9).click();
				await flushHarness(page);
				assert.deepEqual(await selectedIds(page), range(1, 9));

				await pickRows(page, [
					{ fileId: 9, name: 'boundary-9.pdf', size: 1024 },
					{ fileId: 12, name: 'boundary-12.pdf', size: 1024 },
				]);
				assert.deepEqual(await selectedIds(page), range(1, 9).concat([12]));
				assert.equal(await badgeCount(page), 10);
			} finally {
				await page.close();
			}
		});

		await t.test('exactly 25 MiB of picker rows is accepted', async function () {
			const page = await newHarnessPage(browser);
			try {
				await pickRows(page, [
					{ fileId: 1, name: 'exact-a.pdf', size: 10 * MIB },
					{ fileId: 2, name: 'exact-b.pdf', size: 5 * MIB },
					{ fileId: 3, name: 'exact-c.pdf', size: 10 * MIB },
				]);
				assert.deepEqual(await selectedIds(page), [1, 2, 3]);
				assert.doesNotMatch(await statusText(page), /limit/i);
			} finally {
				await page.close();
			}
		});

		await t.test('the row crossing 25 MiB is rejected while a smaller row can still complete the exact cap', async function () {
			const page = await newHarnessPage(browser);
			try {
				await pickRows(page, [
					{ fileId: 1, name: 'bytes-a.pdf', size: 24 * MIB },
					{ fileId: 2, name: 'bytes-crossing.pdf', size: 2 * MIB },
					{ fileId: 3, name: 'bytes-c.pdf', size: 1 * MIB },
					{ fileId: 4, name: 'bytes-over.pdf', size: 1 },
				]);
				assert.deepEqual(await selectedIds(page), [1, 3]);
				assert.match(await statusText(page), /limit/i);
			} finally {
				await page.close();
			}
		});

		await t.test('two real device files consume exactly two picker slots', async function () {
			const page = await newHarnessPage(browser);
			try {
				await setDeviceFiles(page, [
					{ name: 'device-a.txt', size: 100 },
					{ name: 'device-b.txt', size: 200 },
				]);
				await pickRows(page, rows(9, 1, 1024));
				assert.deepEqual(await selectedIds(page), range(1, 8));
				assert.equal(await badgeCount(page), 8);
				assert.match(await statusText(page), /limit/i);
			} finally {
				await page.close();
			}
		});

		await t.test('real device file bytes count toward the independent 25 MiB cap', async function () {
			const page = await newHarnessPage(browser);
			try {
				await setDeviceFiles(page, [
					{ name: 'device-large.txt', size: 24 * MIB },
				]);
				await pickRows(page, [
					{ fileId: 1, name: 'exact-with-device.pdf', size: 1 * MIB },
					{ fileId: 2, name: 'over-with-device.pdf', size: 1 },
				]);
				assert.deepEqual(await selectedIds(page), [1]);
				assert.match(await statusText(page), /limit/i);
			} finally {
				await page.close();
			}
		});

		await t.test('a rejected file type does not consume an attachment slot', async function () {
			const page = await newHarnessPage(browser);
			try {
				await pickRows(page, [
					{ fileId: 1, name: 'not-allowed.exe', size: 1024 },
					{ fileId: 2, name: 'allowed.pdf', size: 1024 },
				]);
				assert.deepEqual(await selectedIds(page), [2]);
				assert.equal(await badgeCount(page), 1);
			} finally {
				await page.close();
			}
		});

		await t.test('form reset clears picked rows and synchronizes the hidden JSON input', async function () {
			const page = await newHarnessPage(browser);
			try {
				await pickRows(page, rows(2, 1, 1024));
				assert.deepEqual(await selectedIds(page), [1, 2]);
				await page.evaluate(function () { document.getElementById('ticket-form').reset(); });
				await flushHarness(page);
				assert.deepEqual(await selectedIds(page), []);
				assert.equal(await badgeCount(page), 0);
			} finally {
				await page.close();
			}
		});
	} finally {
		await browser.close();
	}
});
