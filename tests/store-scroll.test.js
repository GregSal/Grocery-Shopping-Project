const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');
const key = 'grocery-store-scroll';

function storage() {
  const values = new Map();
  return {
    getItem: (name) => values.get(name) ?? null,
    setItem: (name, value) => values.set(name, value),
    removeItem: (name) => values.delete(name)
  };
}

function page(store, search, scrollY = 850) {
  let scroll;
  const handlers = {};
  const linkHandlers = {};
  const saveButton = {
    textContent: 'Save placements',
    classList: { toggle: () => {} },
    setAttribute: () => {}
  };
  const unsavedForm = {
    dataset: {},
    querySelector: () => saveButton,
    querySelectorAll: () => [],
    addEventListener: () => {}
  };
  const form = {
    dataset: { storeScroll: '' },
    closest: () => null,
    addEventListener: (event, handler) => { handlers[event] = handler; },
    submit: () => { form.submitted = true; }
  };
  const link = {
    addEventListener: (event, handler) => { linkHandlers[event] = handler; }
  };
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: (selector) => {
      if (selector === 'form[data-track-unsaved]') { return [unsavedForm]; }
      if (selector === 'form[data-store-scroll]' || selector === 'form[data-autosubmit]') { return [form]; }
      if (selector === 'a[data-store-scroll]') { return [link]; }
      return [];
    }
  };
  const window = {
    location: { pathname: '/grocery/', search },
    scrollY,
    scrollTo: (x, y) => { scroll = { x, y }; }
  };
  vm.runInNewContext(script, { document, window, sessionStorage: store, URLSearchParams, console });
  return { form, handlers, linkHandlers, scroll: () => scroll };
}

test('store forms restore their scroll position after a redirect', () => {
  const store = storage();
  page(store, '?p=store&id=3&cat=1').handlers.submit();
  assert.deepEqual(JSON.parse(store.getItem(key)), { page: '/grocery/?p=store&id=3', y: 850 });
  assert.deepEqual(page(store, '?p=store&id=3&cat=1').scroll(), { x: 0, y: 850 });
  assert.equal(store.getItem(key), null);
});

test('category autosubmit restores scroll even when the query changes', () => {
  const store = storage();
  const initial = page(store, '?p=store&id=3&cat=1');
  initial.handlers.change();
  assert.equal(initial.form.submitted, true);
  assert.deepEqual(page(store, '?p=store&id=3&cat=2').scroll(), { x: 0, y: 850 });
});

test('store sorting links restore scroll after the sort changes', () => {
  const store = storage();
  const initial = page(store, '?p=store&id=3&sort=category%3Adesc');
  initial.linkHandlers.click({
    defaultPrevented: false,
    button: 0,
    ctrlKey: false,
    metaKey: false,
    shiftKey: false,
    altKey: false
  });
  assert.deepEqual(JSON.parse(store.getItem(key)), { page: '/grocery/?p=store&id=3', y: 850 });
  assert.deepEqual(
    page(store, '?p=store&id=3&sort=item%3Aasc').scroll(),
    { x: 0, y: 850 }
  );
});

test('saved positions do not affect another store or page', () => {
  const store = storage();
  page(store, '?p=store&id=3').handlers.submit();
  assert.equal(page(store, '?p=store&id=4').scroll(), undefined);
  page(store, '?p=store&id=3').handlers.submit();
  assert.equal(page(store, '?p=stores').scroll(), undefined);
});
