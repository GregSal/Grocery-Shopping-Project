const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/account.js'), 'utf8');

function fixture(withDialog = true) {
  function element() {
    const listeners = {};
    return {
      listeners,
      addEventListener(type, handler) { listeners[type] = handler; },
      fire(type, properties = {}) {
        const event = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...properties };
        listeners[type]?.(event);
        return event;
      }
    };
  }
  const password = { value: '', focus() {} };
  const dialogForm = element();
  const cancel = element();
  const dialog = Object.assign(element(), {
    open: false,
    showModal() { this.open = true; },
    close() { this.open = false; this.fire('close'); },
    querySelector(selector) {
      return selector === '[data-account-confirm-password]' ? password :
        selector === '[data-account-confirm-cancel]' ? cancel : dialogForm;
    }
  });
  const forms = Array.from({ length: 5 }, () => {
    const input = { required: true, value: '' };
    const fileFields = [{ value: '' }, { value: '' }];
    const label = { style: {}, querySelector() { return input; } };
    return Object.assign(element(), {
      input, label, fileFields, submissions: [],
      querySelector(selector) { return selector === '[data-account-password]' ? label : input; },
      querySelectorAll() { return fileFields; },
      requestSubmit(button) {
        const event = this.fire('submit', { submitter: button });
        if (!event.defaultPrevented) this.submissions.push({ button, password: input.value });
      }
    });
  });
  const document = {
    addEventListener(type, callback) { if (type === 'DOMContentLoaded') callback(); },
    querySelector(selector) { return selector === '[data-account-confirm]' ? dialog : null; },
    querySelectorAll() { return forms; }
  };
  function HTMLDialogElement() {}
  if (withDialog) HTMLDialogElement.prototype.showModal = function () {};
  function HTMLFormElement() {}
  HTMLFormElement.prototype.requestSubmit = function () {};
  vm.runInNewContext(script, { document, HTMLDialogElement, HTMLFormElement });
  return { forms, dialog, dialogForm, password, cancel };
}

test('each account change prompts and preserves the clicked action', () => {
  const { forms, dialog, dialogForm, password } = fixture();
  for (const form of forms) {
    const button = { value: 'chosen-action' };
    assert.equal(form.input.required, false);
    assert.equal(form.label.style.display, 'none');
    form.requestSubmit(button);
    assert.equal(dialog.open, true);
    assert.equal(form.submissions.length, 0);
    password.value = 'current password';
    dialogForm.fire('submit');
    assert.deepEqual(form.submissions, [{ button, password: 'current password' }]);
    assert.equal(password.value, '');
    assert.equal(dialog.open, false);
  }
});

test('submitted connection passwords are cleared from the form after form data is captured', () => {
  const { forms } = fixture();
  forms[0].input.value = 'account password';
  forms[0].fileFields[0].value = 'file password';
  forms[0].fileFields[1].value = 'file password';
  forms[0].fire('formdata');
  assert.equal(forms[0].input.value, '');
  assert.deepEqual(forms[0].fileFields.map((field) => field.value), ['', '']);
});

test('cancelling does not submit and browsers without dialogs keep inline inputs', () => {
  const { forms, dialog, password, cancel } = fixture();
  forms[0].requestSubmit({ value: 'name' });
  password.value = 'current password';
  cancel.fire('click');
  assert.equal(dialog.open, false);
  assert.equal(password.value, '');
  assert.equal(forms[0].submissions.length, 0);
  const fallback = fixture(false);
  assert.equal(fallback.forms[0].input.required, true);
  assert.notEqual(fallback.forms[0].label.style.display, 'none');
});
