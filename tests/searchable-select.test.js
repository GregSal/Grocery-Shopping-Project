const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');

function setup({ menu = false, choices, selected = '' }) {
  class Event {
    constructor(type, options = {}) { this.type = type; this.bubbles = options.bubbles; }
  }
  function element(properties = {}) {
    const listeners = {};
    return {
      ...properties,
      addEventListener(type, handler) { (listeners[type] ||= []).push(handler); },
      dispatchEvent(event) {
        (listeners[event.type] || []).forEach((handler) => handler(event));
        if (event.bubbles && this.form) { this.form.dispatchEvent(event); }
      },
      setAttribute(name, value) { this[name] = value; },
      setCustomValidity(message) { this.validationMessage = message; },
      appendChild(child) { (this.children ||= []).push(child); }
    };
  }

  const forms = Array.from({ length: menu ? 2 : 1 }, () => {
    const form = element({ dataset: {} });
    const parent = { insertBefore(child) { (this.children ||= []).push(child); } };
    const select = element({
      name: menu ? 'slot[1][1]' : 'pending_item_id',
      id: menu ? '' : 'pending-item-id',
      value: selected,
      options: [{ value: '', textContent: '—' }, ...choices.map(([value, name]) => ({ value, textContent: name }))],
      classList: { add() {} },
      parentNode: parent,
      hasAttribute: (name) => name === 'data-menu-slot' && menu,
      appendChild(child) { this.options.push(child); },
      closest: () => menu ? form : null,
      form
    });
    form.select = select;
    form.elements = { namedItem: (name) => name === select.name ? select : null };
    form.querySelectorAll = () => [select];
    return form;
  });
  const document = {
    addEventListener(type, handler) { if (type === 'DOMContentLoaded') { handler(); } },
    createElement: () => element(),
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll(selector) {
      if (selector === 'select[data-searchable-select]') { return forms.map((form) => form.select); }
      if (selector === 'form[data-menu-week]' && menu) { return forms; }
      return [];
    }
  };
  vm.runInNewContext(script, {
    document, Event, URLSearchParams, console,
    window: { location: { pathname: '/', search: menu ? '?p=menu' : '?p=recipe' } },
    sessionStorage: { getItem: () => null }
  });
  return forms.map((form) => ({
    select: form.select,
    input: form.select.parentNode.children[0],
    list: form.select.parentNode.children[1]
  }));
}

function type(input, value) {
  input.value = value;
  input.dispatchEvent({ type: 'input', bubbles: true });
}

test('ingredient search selects an item by name and rejects incomplete text', () => {
  const [field] = setup({ choices: [['1', 'Milk'], ['2', 'Soy Milk']] });
  assert.deepEqual(field.list.children.map((option) => option.value), ['Milk', 'Soy Milk']);
  type(field.input, 'mil');
  assert.notEqual(field.input.validationMessage, '');
  assert.equal(field.select.value, '');
  type(field.input, 'milk');
  assert.equal(field.input.validationMessage, '');
  assert.equal(field.select.value, '1');
  type(field.input, 'unknown');
  assert.notEqual(field.input.validationMessage, '');
  assert.equal(field.select.value, '1');
  type(field.input, '');
  assert.equal(field.select.value, '');
  assert.equal(field.input.validationMessage, '');
});

test('menu slots allow new recipe text and synchronize it with the other layout', () => {
  const [desktop, mobile] = setup({
    menu: true,
    choices: [['r1', 'Chicken curry'], ['l1', '↩ Chicken curry']],
    selected: 'r1'
  });
  type(desktop.input, 'chick');
  assert.equal(mobile.input.value, 'chick');
  assert.equal(mobile.input.validationMessage, '');
  assert.equal(desktop.select.value, 'n:chick');
  assert.equal(mobile.select.value, 'n:chick');
  type(desktop.input, 'chicken curry');
  assert.equal(desktop.select.value, 'r1');
  assert.equal(mobile.select.value, 'r1');
  type(mobile.input, '↩ Chicken curry');
  assert.equal(desktop.input.value, '↩ Chicken curry');
  assert.equal(desktop.input.validationMessage, '');
  assert.equal(desktop.select.value, 'l1');
  assert.equal(mobile.select.value, 'l1');
  type(desktop.input, '');
  assert.equal(mobile.input.value, '');
  assert.equal(mobile.select.value, '');
});

test('duplicate option names remain individually selectable', () => {
  const [field] = setup({ choices: [['r1', 'Soup'], ['r2', 'Soup']] });
  assert.deepEqual(field.list.children.map((option) => option.value), ['Soup [r1]', 'Soup [r2]']);
  type(field.input, 'Soup [r2]');
  assert.equal(field.select.value, 'r2');
});
