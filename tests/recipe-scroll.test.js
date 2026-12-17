const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');
const key = 'grocery-recipe-scroll';

function storage() {
  const values = new Map();
  return {
    getItem: (name) => values.get(name) ?? null,
    setItem: (name, value) => values.set(name, value),
    removeItem: (name) => values.delete(name)
  };
}

function page(ids, store, search = '?p=recipes') {
  let scroll;
  const rows = ids.map((id, index) => ({
    dataset: { recipeRowId: String(id) },
    getBoundingClientRect: () => ({ top: 100 + 50 * index })
  }));
  const forms = rows.map((row) => {
    let submit;
    return {
      closest: () => row,
      addEventListener: (event, handler) => { if (event === 'submit') { submit = handler; } },
      submit: () => submit()
    };
  });
  const document = {
    addEventListener: (name, callback) => { if (name === 'DOMContentLoaded') { callback(); } },
    getElementById: () => null,
    querySelectorAll: (selector) => ({
      '[data-recipe-row-id]': rows,
      'form[data-recipe-row-delete]': forms
    }[selector] || [])
  };
  const window = {
    location: { pathname: '/grocery/', search },
    scrollY: 450,
    scrollBy: (x, y) => { scroll = { method: 'by', x, y }; },
    scrollTo: (x, y) => { scroll = { method: 'to', x, y }; }
  };
  vm.runInNewContext(script, { document, window, sessionStorage: store, URLSearchParams, console });
  return { forms, scroll: () => scroll };
}

test('deleting a recipe restores the following row after redirect', () => {
  const store = storage();
  page([1, 2, 3], store, '?p=recipes&q=soup').forms[1].submit();
  assert.deepEqual(JSON.parse(store.getItem(key)), {
    page: '/grocery/?p=recipes', item: '2', next: '3', offset: 150, scrollY: 450
  });
  assert.deepEqual(page([1, 3], store, '?p=recipes&q=soup').scroll(), { method: 'by', x: 0, y: 0 });
  assert.equal(store.getItem(key), null);
});

test('deleting the last recipe falls back to the previous row or the scroll position', () => {
  const store = storage();
  page([1, 2], store).forms[1].submit();
  assert.equal(JSON.parse(store.getItem(key)).next, '1');
  assert.deepEqual(page([1], store).scroll(), { method: 'by', x: 0, y: -50 });

  page([1], store).forms[0].submit();
  assert.deepEqual(page([], store).scroll(), { method: 'to', x: 0, y: 450 });
  assert.equal(store.getItem(key), null);
});

test('a different page does not consume the saved position by scrolling', () => {
  const store = storage();
  page([1, 2], store).forms[0].submit();
  assert.equal(page([1, 2], store, '?p=items').scroll(), undefined);
  assert.equal(store.getItem(key), null);
});
