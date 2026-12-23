const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');

function element(properties = {}) {
  const listeners = {};
  return {
    ...properties,
    addEventListener(type, handler) { listeners[type] = handler; },
    dispatchEvent(event) { if (listeners[event.type]) { listeners[event.type](event); } },
    click() { this.dispatchEvent({ type: 'click' }); },
    focus() { this.focused = true; }
  };
}

function ingredientRow() {
  const details = element({ tagName: 'INPUT', value: 'original', defaultValue: 'original', hidden: true, disabled: true });
  const item = element({ tagName: 'SELECT', options: [], hidden: true, disabled: true });
  const display = [{}, {}];
  const edit = element({
    pressed: 'false',
    getAttribute() { return this.pressed; },
    setAttribute(name, value) { this.pressed = value; }
  });
  const remove = element({ setAttribute() {} });
  const removal = element({ checked: false });
  const row = {
    details,
    edit,
    nextElementSibling: null,
    classList: { toggle() {} },
    matches: (selector) => selector === '[data-ingredient-row]',
    querySelector(selector) {
      return {
        '[data-ingredient-edit]': edit,
        '[data-ingredient-remove]': remove,
        '[data-ingredient-removal]': removal,
        '.details-column input[data-ingredient-edit-field]': details
      }[selector];
    },
    querySelectorAll(selector) {
      return selector === '[data-ingredient-edit-field]' ? [item, details] : display;
    }
  };
  return row;
}

function setup() {
  const rows = [ingredientRow(), ingredientRow(), ingredientRow()];
  rows[0].nextElementSibling = rows[1];
  rows[1].nextElementSibling = rows[2];
  const stageButton = element();
  const stageItem = element({ value: '', selectedIndex: 0, options: [{ dataset: {} }] });
  const stageNewItem = element({ value: '' });
  const stageDetails = element({ value: '' });
  const stageMessage = {};
  const stagedRows = [];
  const emptyRow = {};
  const ingredientRows = {
    querySelector(selector) {
      if (selector === '[data-empty-ingredient-row]') { return emptyRow; }
      if (selector === '[data-staged-ingredient-row]') { return stagedRows[0] || null; }
      if (selector === '[data-ingredient-row]') { return rows[0]; }
      return null;
    },
    appendChild(row) { stagedRows.push(row); }
  };
  const rowTemplate = {
    content: {
      firstElementChild: {
        cloneNode() {
          const fields = {};
          return {
            fields,
            querySelector(selector) {
              if (!fields[selector]) { fields[selector] = element(); }
              return fields[selector];
            }
          };
        }
      }
    }
  };
  const form = element({
    dataset: {},
    querySelector(selector) {
      return {
        '[data-stage-ingredient]': stageButton,
        '[data-stage-item]': stageItem,
        '[data-stage-default-qty]': {},
        '[data-stage-new-item]': stageNewItem,
        '#pending-details': stageDetails,
        '[data-stage-message]': stageMessage,
        '[data-ingredient-rows]': ingredientRows,
        '#staged-ingredient-row-template': rowTemplate
      }[selector];
    }
  });
  const document = {
    addEventListener(type, handler) { if (type === 'DOMContentLoaded') { handler(); } },
    getElementById(id) { return id === 'recipe-edit-form' ? form : null; },
    querySelector() { return null; },
    querySelectorAll(selector) { return selector === '[data-ingredient-row]' ? rows : []; }
  };
  class Event {
    constructor(type, options = {}) { this.type = type; this.bubbles = options.bubbles; }
  }
  vm.runInNewContext(script, {
    document, Event, URLSearchParams, console,
    window: { location: { pathname: '/', search: '?p=recipe&id=1' } },
    sessionStorage: { getItem: () => null }
  });
  return { rows, stageNewItem, stageDetails, stageMessage, stagedRows, form };
}

function keydown(target, key = 'Enter', isComposing = false) {
  const event = { type: 'keydown', key, isComposing, preventDefault() { this.prevented = true; } };
  target.dispatchEvent(event);
  return event;
}

test('Enter in existing details opens and focuses the next row without losing edits', () => {
  const { rows } = setup();
  rows[0].edit.click();
  rows[0].details.value = 'changed';
  assert.equal(keydown(rows[0].details).prevented, true);
  assert.equal(rows[1].edit.pressed, 'true');
  assert.equal(rows[1].details.disabled, false);
  assert.equal(rows[1].details.focused, true);
  assert.equal(rows[0].details.value, 'changed');

  rows[1].details.value = 'already editing';
  keydown(rows[0].details);
  assert.equal(rows[1].details.value, 'already editing');
  assert.equal(rows[1].edit.pressed, 'true');
});

test('Enter on the last row does not submit; other keys and IME composition are untouched', () => {
  const { rows } = setup();
  rows[2].edit.click();
  assert.equal(keydown(rows[2].details).prevented, true);
  assert.equal(keydown(rows[2].details, 'a').prevented, undefined);
  assert.equal(keydown(rows[2].details, 'Enter', true).prevented, undefined);
});

test('Enter in new ingredient details stages the ingredient or shows the existing validation message', () => {
  const { stageNewItem, stageDetails, stageMessage, stagedRows, form } = setup();
  stageDetails.value = '2 cups';
  assert.equal(keydown(stageDetails).prevented, true);
  assert.equal(stageMessage.textContent, 'Pick an item or type a new item name.');
  assert.equal(stagedRows.length, 0);

  stageNewItem.value = 'Basil';
  assert.equal(keydown(stageDetails, 'Enter', true).prevented, undefined);
  assert.equal(stagedRows.length, 0);
  assert.equal(keydown(stageDetails).prevented, true);
  assert.equal(stagedRows.length, 1);
  assert.equal(stagedRows[0].fields['[data-staged-new-item]'].value, 'Basil');
  assert.equal(stagedRows[0].fields['[data-staged-details-value]'].value, '2 cups');
  assert.equal(stageDetails.value, '');
  assert.equal(form.dataset.pendingChanges, 'true');
});
