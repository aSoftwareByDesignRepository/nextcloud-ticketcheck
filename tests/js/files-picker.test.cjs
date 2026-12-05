const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function loadPicker() {
  const window = {};
  const context = vm.createContext({
    window,
    document: {},
    URL,
    Promise,
    Number,
    String,
    Array,
    Object,
    parseInt,
    RegExp,
    console,
    setTimeout,
    clearTimeout,
  });
  vm.runInContext(fs.readFileSync('js/common/files-picker.js', 'utf8'), context);
  assert.ok(window.CheckFilesPicker, 'picker global is installed');
  return window.CheckFilesPicker;
}

test('extractPickerPickResult reads size and display name from attributes without throwing', () => {
  const picker = loadPicker();
  const row = picker.extractPickerPickResult({
    fileid: 123,
    path: '/Docs/report.pdf',
    attributes: {
      displayname: 'report.pdf',
      size: 4567,
    },
  });
  assert.deepEqual(JSON.parse(JSON.stringify(row)), {
    path: '/Docs/report.pdf',
    fileId: 123,
    name: 'report.pdf',
    size: 4567,
  });
});

test('extractPickerPickResult normalizes legacy scalar paths without inventing an id', () => {
  const picker = loadPicker();
  assert.deepEqual(JSON.parse(JSON.stringify(picker.extractPickerPickResult('/Docs/a.pdf'))), {
    path: '/Docs/a.pdf',
    fileId: null,
    name: 'a.pdf',
    size: null,
  });
  assert.equal(picker.extractPickerPickResult([]), null);
});

test('normalizeMimeTypeFilter dedupes and canonicalizes jpeg', () => {
  const picker = loadPicker();
  assert.deepEqual(
    Array.from(picker.normalizeMimeTypeFilter(['image/jpg', 'IMAGE/JPEG', ' application/pdf ', 'image/jpeg', '*'])),
    ['image/jpeg', 'application/pdf'],
  );
});
