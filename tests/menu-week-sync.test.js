const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');

function createWeekForms() {
  const forms = Array.from({ length: 2 }, () => {
    const listeners = {};
    const button = {
      textContent: 'Save week 1',
      classList: { toggle: (name, value) => { button.unsaved = value; } },
      setAttribute: () => {}
    };
    const form = {
      dataset: {},
      querySelector: () => button,
      querySelectorAll: () => form.selects,
      addEventListener: (type, handler) => { listeners[type] = handler; },
      dispatchEvent: (event) => { if (listeners[event.type]) { listeners[event.type](event); } }
    };
    form.selects = ['slot[1][1][1]', 'slot[1][2][1]', 'slot[4][1][1]'].map((name) => {
      const handlers = {};
      const select = {
        name,
        tagName: 'SELECT',
        value: 'r1',
        options: [{ value: 'r1', defaultSelected: true }, { value: 'l2', defaultSelected: false }],
        addEventListener: (type, handler) => { handlers[type] = handler; },
        dispatchEvent: (event) => {
          if (handlers[event.type]) { handlers[event.type](event); }
          if (event.bubbles) { form.dispatchEvent(event); }
        }
      };
      return select;
    });
    form.elements = { namedItem: (name) => form.selects.find((select) => select.name === name) };
    form.button = button;
    return form;
  });
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: (selector) => ['form[data-track-unsaved]', 'form[data-menu-week]'].includes(selector)
      ? forms : []
  };
  class Event {
    constructor(type, options = {}) { this.type = type; this.bubbles = options.bubbles; }
  }
  vm.runInNewContext(script, {
    document,
    Event,
    window: { location: { pathname: '/', search: '?p=menu' } },
    sessionStorage: { getItem: () => null },
    URLSearchParams,
    console
  });
  return { forms, Event };
}

test('menu edits synchronize between layouts and retain unsaved state', () => {
  const { forms: [desktop, mobile], Event } = createWeekForms();
  mobile.selects[0].value = 'l2';
  mobile.selects[0].dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(desktop.selects[0].value, 'l2');
  assert.equal(desktop.selects[1].value, 'r1');
  assert.equal(desktop.selects[2].value, 'r1');
  assert.equal(mobile.selects[2].value, 'r1');
  assert.equal(desktop.button.unsaved, true);
  assert.equal(mobile.button.unsaved, true);

  desktop.selects[0].value = 'r1';
  desktop.selects[0].dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(mobile.selects[0].value, 'r1');
  assert.equal(desktop.button.unsaved, false);
  assert.equal(mobile.button.unsaved, false);
});

test('different rotation weeks retain independent edits across layouts', () => {
  const { forms: [desktop, mobile], Event } = createWeekForms();
  desktop.selects[0].value = 'l2';
  desktop.selects[0].dispatchEvent(new Event('change', { bubbles: true }));
  mobile.selects[2].value = 'l2';
  mobile.selects[2].dispatchEvent(new Event('change', { bubbles: true }));
  desktop.selects[0].value = 'r1';
  desktop.selects[0].dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(mobile.selects[0].value, 'r1');
  assert.equal(desktop.selects[2].value, 'l2');
  assert.equal(desktop.button.unsaved, true);
  assert.equal(mobile.button.unsaved, true);
});
