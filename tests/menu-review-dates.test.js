const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/app.js'), 'utf8');

function createPage({ unsaved = false, confirm = true } = {}) {
  const handlers = {};
  const start = { value: '2027-01-01', defaultValue: '2027-01-01', validity: { valid: true } };
  const end = { value: '2027-01-07', defaultValue: '2027-01-07', validity: { valid: true } };
  const error = { hidden: true };
  const form = {
    querySelector: (selector) => selector === '#review-end' ? end : error,
    addEventListener: (type, handler) => { handlers[type] = handler; },
    requestSubmit: () => { form.submitted = true; }
  };
  start.form = form;
  const document = {
    addEventListener: (event, handler) => { if (event === 'DOMContentLoaded') { handler(); } },
    getElementById: (id) => id === 'review-start' ? start : null,
    querySelector: (selector) => selector === '[data-track-unsaved] .btn-unsaved' && unsaved ? {} : null,
    querySelectorAll: () => []
  };
  const window = {
    location: { pathname: '/', search: '?p=menu' },
    confirm: () => confirm
  };
  vm.runInNewContext(script, {
    document, window, sessionStorage: { getItem: () => null }, URLSearchParams, console
  });
  return { start, end, error, form, change: (target) => handlers.change({ target }) };
}

test('valid review date changes apply immediately', () => {
  const page = createPage();
  page.end.value = '2027-01-09';
  page.change(page.end);
  assert.equal(page.form.submitted, true);
});

test('reversed or incomplete dates wait for a valid range', () => {
  const page = createPage();
  page.start.value = '2027-01-08';
  page.change(page.start);
  assert.equal(page.error.hidden, false);
  assert.equal(page.form.submitted, undefined);
  page.end.value = '2027-01-09';
  page.change(page.end);
  assert.equal(page.error.hidden, true);
  assert.equal(page.form.submitted, true);
});

test('cancelling an unsaved-changes warning restores the date', () => {
  const page = createPage({ unsaved: true, confirm: false });
  page.start.value = '2027-01-08';
  page.change(page.start);
  page.end.value = '2027-01-09';
  page.change(page.end);
  assert.equal(page.start.value, '2027-01-01');
  assert.equal(page.end.value, '2027-01-07');
  assert.equal(page.error.hidden, true);
  assert.equal(page.form.submitted, undefined);
});
