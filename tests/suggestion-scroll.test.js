const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');
const storageKey = 'grocery-suggestion-scroll';

function createPage(ids, storage, options = {}) {
  const rows = ids.map((id, index) => ({
    dataset: { suggestionItemId: String(id) },
    getBoundingClientRect: () => ({ top: 100 + index * 75 })
  }));
  const timers = new Map();
  let nextTimer = 0;
  let scroll;

  function makeForm(row) {
    const handlers = {};
    const detailsHandlers = {};
    const button = {};
    const form = {
      closest: () => row,
      addEventListener: (event, handler) => { handlers[event] = handler; },
      querySelector: (selector) => selector === '[data-need-it]' ? button : {
        addEventListener: (event, handler) => { detailsHandlers[event] = handler; }
      },
      submit: () => { form.submitted = true; },
      requestSubmit: (submitter) => {
        form.submitter = submitter;
        handlers.submit();
      },
      change: () => handlers.change(),
      changeDetails: () => detailsHandlers.change(),
      submitManually: () => handlers.submit(),
      button
    };
    return form;
  }

  const suggestionForms = rows.map((row) => makeForm(row));
  const stockedForms = rows.map((row) => makeForm(row));
  const filterForm = makeForm(null);
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: () => null,
    querySelectorAll: (selector) => {
      if (selector === '[data-suggestion-item-id]') { return rows; }
      if (selector === 'form[data-suggestion]') { return suggestionForms; }
      if (selector === 'form[data-autosubmit]') { return [...stockedForms, filterForm]; }
      return [];
    }
  };
  const window = {
    location: { pathname: '/grocery/', search: options.search || '?p=list' },
    scrollBy: (x, y) => { scroll = { x, y }; }
  };
  const context = {
    document, window, sessionStorage: storage, URLSearchParams, console: options.console || console,
    setTimeout: (callback) => {
      const id = ++nextTimer;
      timers.set(id, callback);
      return id;
    },
    clearTimeout: (id) => timers.delete(id)
  };
  vm.runInNewContext(script, context);

  return {
    rows, suggestionForms, stockedForms, filterForm,
    scroll: () => scroll,
    runTimers: () => {
      for (const [id, callback] of timers) {
        timers.delete(id);
        callback();
      }
    }
  };
}

function createStorage() {
  const values = new Map();
  return {
    getItem: (key) => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, value),
    removeItem: (key) => values.delete(key)
  };
}

test('details auto-submit saves the current and next IDs and restores the current row', () => {
  const storage = createStorage();
  const page = createPage([1, 2, 3], storage);
  page.suggestionForms[1].changeDetails();
  page.runTimers();
  assert.equal(page.suggestionForms[1].submitter, page.suggestionForms[1].button);
  assert.deepEqual(JSON.parse(storage.getItem(storageKey)), {
    page: '/grocery/?p=list', item: '2', next: '3', offset: 175
  });

  const reloaded = createPage([2, 3], storage);
  assert.deepEqual(reloaded.scroll(), { x: 0, y: -75 });
  assert.equal(storage.getItem(storageKey), null);
});

test('manual suggestion submission restores the next row when the current row disappears', () => {
  const storage = createStorage();
  const page = createPage([1, 2, 3], storage);
  page.suggestionForms[1].submitManually();

  const reloaded = createPage([1, 3], storage);
  assert.deepEqual(reloaded.scroll(), { x: 0, y: 0 });
  assert.equal(storage.getItem(storageKey), null);
});

test('stocked checkbox saves a fallback across groups and submits normally', () => {
  const storage = createStorage();
  const page = createPage([1, 2, 3], storage);
  page.stockedForms[1].change();
  assert.equal(page.stockedForms[1].submitted, true);
  assert.equal(JSON.parse(storage.getItem(storageKey)).next, '3');

  const reloaded = createPage([3], storage);
  assert.deepEqual(reloaded.scroll(), { x: 0, y: -75 });
});

test('missing rows, other pages, and unrelated auto-submit forms do not restore a position', () => {
  const storage = createStorage();
  const page = createPage([1, 2], storage);
  page.filterForm.change();
  assert.equal(page.filterForm.submitted, true);
  assert.equal(storage.getItem(storageKey), null);

  page.suggestionForms[1].submitManually();
  assert.equal(createPage([1], storage).scroll(), undefined);
  assert.equal(storage.getItem(storageKey), null);

  page.suggestionForms[0].submitManually();
  assert.equal(createPage([], storage).scroll(), undefined);
  assert.equal(storage.getItem(storageKey), null);

  page.suggestionForms[0].submitManually();
  assert.equal(createPage([1, 2], storage, { search: '?p=shop' }).scroll(), undefined);
  assert.equal(storage.getItem(storageKey), null);
});

test('explicit submit cancels the queued details auto-submit', () => {
  const storage = createStorage();
  const page = createPage([1, 2], storage);
  page.suggestionForms[0].changeDetails();
  page.suggestionForms[0].submitManually();
  page.runTimers();
  assert.equal(page.suggestionForms[0].submitter, undefined);
  assert.equal(JSON.parse(storage.getItem(storageKey)).item, '1');
});

test('storage failure is reported without blocking a stocked checkbox submission', () => {
  const warnings = [];
  const storage = {
    getItem: () => null,
    setItem: () => { throw new Error('Storage unavailable'); }
  };
  const page = createPage([1], storage, {
    console: { warn: (...args) => warnings.push(args) }
  });
  page.stockedForms[0].change();
  assert.equal(page.stockedForms[0].submitted, true);
  assert.equal(warnings.length, 1);
});
