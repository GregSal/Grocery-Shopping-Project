const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');

function createPage({ showChecked = false, response, count = 1 } = {}) {
  const filter = { checked: showChecked };
  const empty = { hidden: true };
  const alerts = [];
  const section = {
    removed: false,
    querySelector: () => items.find((item) => !item.removed),
    remove() { this.removed = true; }
  };
  const items = Array.from({ length: count }, (_, index) => {
    const item = {
      dataset: { csrf: 'token', id: String(index + 1), url: '/shop' },
      classList: { toggle: (name, state) => { item.inCart = state; } },
      closest: () => section,
      remove() { this.removed = true; }
    };
    const box = {
      checked: false,
      disabled: false,
      closest: () => item,
      addEventListener: (event, handler) => { box.change = handler; }
    };
    item.box = box;
    return item;
  });
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: (id) => ({
      'shop-show-checked': filter,
      'shop-no-visible-items': empty
    })[id] || null,
    querySelectorAll: (selector) => selector === '.shop-item input[type=checkbox]'
      ? items.map((item) => item.box) : [],
    querySelector: () => items.find((item) => !item.removed)
  };
  const calls = [];
  const context = {
    document,
    window: { location: { pathname: '/', search: '?p=shop' } },
    sessionStorage: { getItem: () => null },
    URLSearchParams,
    console,
    alert: (message) => alerts.push(message),
    fetch: (url, options) => {
      calls.push({ url, options });
      return Promise.resolve(response || { ok: true, json: () => Promise.resolve({ ok: true }) });
    }
  };
  vm.runInNewContext(script, context);
  return { items, section, empty, alerts, calls };
}

async function checkItem(item) {
  item.box.checked = true;
  item.box.change();
  assert.equal(item.box.disabled, true);
  await new Promise(setImmediate);
  assert.equal(item.box.disabled, false);
}

test('hides saved checked items and their empty section when the filter is off', async () => {
  const page = createPage({ count: 2 });
  await checkItem(page.items[0]);
  assert.equal(page.items[0].removed, true);
  assert.equal(page.section.removed, false);
  assert.equal(page.empty.hidden, true);
  assert.equal(new URLSearchParams(page.calls[0].options.body).get('in_cart'), '1');

  await checkItem(page.items[1]);
  assert.equal(page.section.removed, true);
  assert.equal(page.empty.hidden, false);
});

test('keeps checked items visible when the filter is on', async () => {
  const page = createPage({ showChecked: true });
  await checkItem(page.items[0]);
  assert.equal(page.items[0].removed, undefined);
  assert.equal(page.items[0].inCart, true);
});

test('keeps the item visible and reverts its state when saving fails', async () => {
  const page = createPage({ response: { ok: false } });
  await checkItem(page.items[0]);
  assert.equal(page.items[0].removed, undefined);
  assert.equal(page.items[0].box.checked, false);
  assert.equal(page.items[0].inCart, false);
  assert.equal(page.alerts.length, 1);
});
