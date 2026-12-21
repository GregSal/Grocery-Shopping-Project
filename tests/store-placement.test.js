const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');

function placementValuesAfterChange(selections, initialValues, changedIndex, newValue) {
  const rows = selections.map((checked, index) => {
    const checkbox = { checked };
    const select = {
      value: initialValues[index],
      addEventListener: (event, handler) => { select.changeHandler = handler; }
    };
    return {
      checkbox,
      select,
      querySelector: (selector) => selector === '[data-placement-item-select]'
        ? checkbox : selector === '[data-placement-section]' ? select : null
    };
  });
  const table = {
    querySelectorAll: (selector) => selector === '[data-placement-row]' ? rows : []
  };
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: (selector) => selector === '[data-placement-table]' ? [table] : []
  };
  const sessionStorage = { getItem: () => null, removeItem: () => {}, setItem: () => {} };
  const window = {
    location: { pathname: '/grocery/', search: '?p=store&id=3' },
    scrollY: 0,
    scrollTo: () => {}
  };

  vm.runInNewContext(script, { document, window, sessionStorage, URLSearchParams, console });
  rows[changedIndex].select.value = newValue;
  rows[changedIndex].select.changeHandler();
  return rows.map((row) => row.select.value);
}

test('changing a selected item section updates all selected items only', () => {
  assert.deepEqual(
    placementValuesAfterChange(
      [true, true, false],
      ['section-1', 'section-2', 'section-3'],
      0,
      'section-4'
    ),
    ['section-4', 'section-4', 'section-3']
  );
});
