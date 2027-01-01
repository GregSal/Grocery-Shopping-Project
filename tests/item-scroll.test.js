const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');
const key = 'grocery-item-scroll';

function storage() {
  const values = new Map();
  return {
    getItem: (name) => values.get(name) ?? null,
    setItem: (name, value) => values.set(name, value),
    removeItem: (name) => values.delete(name)
  };
}

function page(ids, store) {
  let scroll;
  const rows = ids.map((id, index) => ({
    dataset: { itemRowId: String(id) },
    getBoundingClientRect: () => ({ top: 100 + 50 * index })
  }));
  function control(row) {
    const handlers = {};
    return {
      closest: () => row,
      addEventListener: (event, handler) => { handlers[event] = handler; },
      click: (event = {}) => handlers.click({ button: 0, ...event }),
      submit: () => handlers.submit()
    };
  }
  const links = rows.map(control);
  const saveForms = rows.map(control);
  const deleteForms = rows.map(control);
  const document = {
    addEventListener: (name, callback) => { if (name === 'DOMContentLoaded') { callback(); } },
    getElementById: () => null,
    querySelectorAll: (selector) => ({
      '[data-item-row-id]': rows,
      '[data-item-row-link]': links,
      'form[data-item-row-save]': saveForms,
      'form[data-item-row-delete]': deleteForms
    }[selector] || [])
  };
  const window = {
    location: { pathname: '/grocery/', search: '?p=items' },
    scrollY: 450,
    scrollBy: (x, y) => { scroll = { x, y }; },
    scrollTo: (x, y) => { scroll = { method: 'to', x, y }; }
  };
  vm.runInNewContext(script, { document, window, sessionStorage: store, URLSearchParams, console });
  return { links, forms: saveForms, deleteForms, scroll: () => scroll };
}

test('edit and cancel links restore the selected item after navigation', () => {
  const store = storage();
  const initial = page([1, 2, 3], store);
  initial.links[1].click();
  assert.deepEqual(JSON.parse(store.getItem(key)), {
    page: '/grocery/?p=items', item: '2', next: '3', offset: 150
  });
  const edit = page([2, 3], store);
  assert.deepEqual(edit.scroll(), { x: 0, y: -50 });
  edit.links[0].click();
  assert.deepEqual(page([1, 2, 3], store).scroll(), { x: 0, y: 50 });
  assert.equal(store.getItem(key), null);
});

test('save restores a moved row or the next row when the item disappears', () => {
  const store = storage();
  page([1, 2, 3], store).forms[1].submit();
  assert.deepEqual(page([2, 1, 3], store).scroll(), { x: 0, y: -50 });

  page([1, 2, 3], store).forms[1].submit();
  assert.deepEqual(page([3], store).scroll(), { x: 0, y: -50 });

  page([1, 2], store).forms[1].submit();
  assert.equal(page([1], store).scroll(), undefined);
  assert.equal(store.getItem(key), null);
});

test('opening an edit link in a new tab does not save a position in the current tab', () => {
  const store = storage();
  const initial = page([1, 2], store);
  initial.links[0].click({ ctrlKey: true });
  initial.links[0].click({ metaKey: true });
  initial.links[0].click({ button: 1 });
  assert.equal(store.getItem(key), null);
});

test('deleting an item restores the surrounding row after redirect', () => {
  const store = storage();
  page([1, 2, 3], store).deleteForms[1].submit();
  assert.deepEqual(JSON.parse(store.getItem(key)), {
    page: '/grocery/?p=items', item: '2', next: '3', offset: 150, scrollY: 450
  });
  assert.deepEqual(page([1, 3], store).scroll(), { x: 0, y: 0 });
  assert.equal(store.getItem(key), null);
});

test('deleting the last item keeps the previous row or falls back to the scroll position', () => {
  const store = storage();
  page([1, 2], store).deleteForms[1].submit();
  assert.deepEqual(page([1], store).scroll(), { x: 0, y: -50 });

  page([1], store).deleteForms[0].submit();
  assert.deepEqual(page([], store).scroll(), { method: 'to', x: 0, y: 450 });
  assert.equal(store.getItem(key), null);
});
