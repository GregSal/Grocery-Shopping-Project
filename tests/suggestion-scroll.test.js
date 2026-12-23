const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');
const storageKey = 'grocery-suggestion-scroll';

function createPage(ids, storage, options = {}) {
  const groups = (options.groups || []).map((id) => ({
    dataset: { suggestionGroup: String(id) },
    open: true
  }));
  const rows = ids.map((id, index) => {
    const group = groups[(options.rowGroups || [])[index]];
    return {
      dataset: { suggestionItemId: String(id) },
      closest: () => group || null,
      getBoundingClientRect: () => ({ top: group && !group.open ? 0 : 100 + index * 75 })
    };
  });
  const timers = new Map();
  const frames = [];
  let nextTimer = 0;
  let scroll;
  let resize;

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
        form.submitCount = (form.submitCount || 0) + 1;
        handlers.submit();
      },
      change: () => handlers.change(),
      changeDetails: () => detailsHandlers.change(),
      keydownDetails: (event) => detailsHandlers.keydown(event),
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
      if (selector === '[data-suggestion-group]') { return groups; }
      if (selector === 'form[data-suggestion]') { return suggestionForms; }
      if (selector === 'form[data-autosubmit]') { return [...stockedForms, filterForm]; }
      return [];
    }
  };
  const window = {
    location: { pathname: '/grocery/', search: options.search || '?p=list' },
    matchMedia: () => ({
      matches: !!options.mobile,
      addEventListener: (event, handler) => { if (event === 'change') { resize = handler; } }
    }),
    requestAnimationFrame: (callback) => frames.push(callback),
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
    rows, groups, suggestionForms, stockedForms, filterForm,
    resize: (mobile) => resize({ matches: mobile }),
    scroll: () => scroll,
    runFrame: () => { frames.splice(0).forEach((callback) => callback()); },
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

test('Enter in suggestion details submits Need it once, even with a queued change', () => {
  const storage = createStorage();
  const page = createPage([1, 2], storage);
  const form = page.suggestionForms[0];
  form.changeDetails();
  const event = { key: 'Enter', isComposing: false, preventDefault() { this.prevented = true; } };
  form.keydownDetails(event);
  page.runTimers();
  assert.equal(event.prevented, true);
  assert.equal(form.submitter, form.button);
  assert.equal(form.submitCount, 1);
  assert.equal(JSON.parse(storage.getItem(storageKey)).item, '1');
});

test('suggestion details leave other keys and IME composition alone', () => {
  const page = createPage([1], createStorage());
  const form = page.suggestionForms[0];
  for (const event of [{ key: 'a' }, { key: 'Enter', isComposing: true }]) {
    event.preventDefault = () => { event.prevented = true; };
    form.keydownDetails(event);
    assert.equal(event.prevented, undefined);
  }
  assert.equal(form.submitCount, undefined);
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

test('mobile restoration reopens expanded categories and the fallback row category', () => {
  const storage = createStorage();
  const page = createPage([1, 2, 3], storage, {
    groups: ['a', 'b', 'c'], rowGroups: [0, 0, 2], mobile: true
  });
  assert.deepEqual(page.groups.map((group) => group.open), [false, false, false]);
  page.groups[0].open = true;
  page.groups[1].open = true;
  page.suggestionForms[1].submitManually();

  const reloaded = createPage([1, 3], storage, {
    groups: ['a', 'b', 'c'], rowGroups: [0, 2], mobile: true
  });
  assert.deepEqual(reloaded.groups.map((group) => group.open), [true, true, true]);
  assert.equal(reloaded.scroll(), undefined);
  reloaded.runFrame();
  reloaded.runFrame();
  assert.deepEqual(reloaded.scroll(), { x: 0, y: 0 });
});

test('switching layouts shows desktop groups and restores mobile expansion state', () => {
  const page = createPage([1, 2], createStorage(), {
    groups: ['a', 'b'], rowGroups: [0, 1], mobile: true
  });
  page.groups[1].open = true;
  page.resize(false);
  assert.deepEqual(page.groups.map((group) => group.open), [true, true]);
  page.resize(true);
  assert.deepEqual(page.groups.map((group) => group.open), [false, true]);
});
