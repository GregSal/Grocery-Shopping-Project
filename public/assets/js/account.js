'use strict';

document.addEventListener('DOMContentLoaded', function () {
  if (typeof HTMLDialogElement === 'undefined' || !HTMLDialogElement.prototype.showModal) return;

  var unlock = document.querySelector('[data-account-unlock]');
  if (unlock) {
    var openButton = document.querySelector('[data-account-unlock-open]');
    var cancelButton = unlock.querySelector('[data-account-unlock-cancel]');
    var unlockDialog = document.createElement('dialog');
    unlockDialog.className = 'menu-filter-dialog';
    unlockDialog.setAttribute('aria-labelledby', 'account-unlock-title');
    unlock.before(unlockDialog);
    unlockDialog.appendChild(unlock);
    cancelButton.hidden = false;
    openButton.hidden = false;
    openButton.addEventListener('click', function () { unlockDialog.showModal(); });
    cancelButton.addEventListener('click', function () { unlockDialog.close(); });
    unlockDialog.addEventListener('close', function () {
      unlock.querySelector('input[name="current_password"]').value = '';
      openButton.focus();
    });
    unlockDialog.showModal();
  }

  var dialog = document.querySelector('[data-account-confirm]');
  if (!dialog || typeof HTMLFormElement.prototype.requestSubmit !== 'function') return;
  var password = dialog.querySelector('[data-account-confirm-password]');
  var pendingForm = null;
  var pendingButton = null;
  var confirmed = false;
  document.querySelectorAll('form[data-account-change]').forEach(function (form) {
    var label = form.querySelector('[data-account-password]');
    var input = label.querySelector('input');
    input.required = false;
    label.style.display = 'none';
    form.addEventListener('formdata', function () {
      input.value = '';
      form.querySelectorAll('input[name="file_password"], input[name="file_password_confirm"]').forEach(function (field) {
        field.value = '';
      });
    });
    form.addEventListener('submit', function (event) {
      if (confirmed) {
        confirmed = false;
        return;
      }
      event.preventDefault();
      input.value = '';
      pendingForm = form;
      pendingButton = event.submitter;
      dialog.showModal();
      password.focus();
    });
  });
  dialog.querySelector('form').addEventListener('submit', function (event) {
    event.preventDefault();
    if (!pendingForm || !password.value) return;
    var form = pendingForm;
    var button = pendingButton;
    form.querySelector('[data-account-password] input').value = password.value;
    password.value = '';
    pendingForm = null;
    pendingButton = null;
    dialog.close();
    confirmed = true;
    if (button) form.requestSubmit(button);
    else form.requestSubmit();
    confirmed = false;
  });
  dialog.querySelector('[data-account-confirm-cancel]').addEventListener('click', function () {
    dialog.close();
  });
  dialog.addEventListener('close', function () {
    password.value = '';
    pendingForm = null;
    pendingButton = null;
  });
});
