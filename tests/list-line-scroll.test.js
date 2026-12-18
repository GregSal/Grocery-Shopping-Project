const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');
const storageKey = 'grocery-list-line-scroll';

function createStorage() {
  const values = new Map();
  return {
    getItem: (key) => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, value),
    removeItem: (key) => values.delete(key)
  };
}

function createPage(ids, storage) {
  let scroll;
  const rows = ids.map((id, index) => ({
    dataset: { listLineId: String(id) },
    getBoundingClientRect: () => ({ top: 200 + index * 40 })
  }));
  const forms = rows.map((row) => {
    const handlers = {};
    const form = {
      dataset: { listLineDetails: '' },
      closest: () => row,
      addEventListener: (event, handler) => { handlers[event] = handler; },
      submit: () => { form.submitted = true; },
      change: () => handlers.change()
    };
    return form;
  });
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: () => null,
    querySelectorAll: (selector) => {
      if (selector === '[data-list-line-id]') { return rows; }
      if (selector === 'form[data-autosubmit]') { return forms; }
      return [];
    }
  };
  const window = {
    location: { pathname: '/grocery/', search: '?p=list&start=2026-12-18&days=7' },
    scrollBy: (x, y) => { scroll = { x, y }; }
  };
  vm.runInNewContext(script, {
    document, window, sessionStorage: storage, URLSearchParams, console
  });
  return { forms, scroll: () => scroll };
}

test('review detail autosave restores the changed list row', () => {
  const storage = createStorage();
  const page = createPage([10, 11, 12], storage);
  page.forms[1].change();

  assert.equal(page.forms[1].submitted, true);
  assert.deepEqual(JSON.parse(storage.getItem(storageKey)), {
    page: '/grocery/?p=list',
    item: '11',
    next: '12',
    offset: 240
  });

  const reloaded = createPage([10, 11, 12], storage);
  assert.deepEqual(reloaded.scroll(), { x: 0, y: 0 });
  assert.equal(storage.getItem(storageKey), null);
});
