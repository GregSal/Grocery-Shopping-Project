const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');

test('location menu moves an item without a drag handle', async () => {
  const destination = {
    value: '2',
    addEventListener(event, handler) { this[event] = handler; }
  };
  const newName = { value: '', focus() {} };
  const newLocation = { hidden: true, querySelector: () => newName };
  const moveButton = { addEventListener(event, handler) { this[event] = handler; } };
  const checkbox = { disabled: false };
  const section = { dataset: { sectionId: '1' } };
  const item = {
    dataset: { id: '7', csrf: 'token', url: '/?p=shop&store=3', adHoc: '0' },
    closest: () => section,
    querySelector: (selector) => ({
      '[data-shop-destination]': destination,
      '[data-shop-new-location]': newLocation,
      '[data-shop-move]': moveButton,
      'input[type=checkbox]': checkbox
    })[selector] || null
  };
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: (selector) => selector === '.shop-item' ? [item] : []
  };
  let request;
  let reloaded = false;
  const window = {
    location: { pathname: '/', search: '?p=shop&store=3', reload: () => { reloaded = true; } },
    scrollY: 100
  };
  const sessionStorage = { getItem: () => null, setItem() {} };
  vm.runInNewContext(script, {
    document, window, sessionStorage, URLSearchParams, console,
    fetch: (url, options) => {
      request = { url, options };
      return Promise.resolve({ ok: true, json: () => Promise.resolve({ ok: true }) });
    }
  });

  moveButton.click();
  await new Promise(setImmediate);
  const body = new URLSearchParams(request.options.body);
  assert.equal(request.url, item.dataset.url);
  assert.equal(body.get('action'), 'move_item');
  assert.equal(body.get('list_item_id'), '7');
  assert.equal(body.get('destination'), '2');
  assert.equal(body.get('csrf'), 'token');
  assert.equal(reloaded, true);
});
