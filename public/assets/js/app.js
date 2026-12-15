/* Grocery app — minimal vanilla JS helpers. */

document.addEventListener('DOMContentLoaded', function () {
  // Auto-submit forms marked data-autosubmit when any control changes.
  document.querySelectorAll('form[data-autosubmit]').forEach(function (form) {
    form.addEventListener('change', function () { form.submit(); });
  });

  document.querySelectorAll('form[data-track-unsaved]').forEach(function (form) {
    var saveButton = form.querySelector('[data-unsaved-save]');
    var saveLabel = saveButton.textContent.trim();
    var controls = form.querySelectorAll('input:not([type="hidden"]), select');
    var updateSaveButton = function () {
      var unsaved = Array.from(controls).some(function (control) {
        if (control.tagName === 'SELECT') {
          var defaultOption = Array.from(control.options).find(function (option) {
            return option.defaultSelected;
          }) || control.options[0];
          return control.value !== (defaultOption ? defaultOption.value : '');
        }
        return control.type === 'checkbox'
          ? control.checked !== control.defaultChecked
          : control.value !== control.defaultValue;
      });
      saveButton.classList.toggle('btn-unsaved', unsaved);
      saveButton.setAttribute('aria-label', unsaved ? saveLabel + ' (unsaved changes)' : saveLabel);
    };

    form.addEventListener('input', updateSaveButton);
    form.addEventListener('change', updateSaveButton);
    updateSaveButton();
  });

  var menuFilterDialog = document.getElementById('menu-filter-dialog');
  if (menuFilterDialog && typeof menuFilterDialog.showModal === 'function') {
    document.querySelectorAll('[data-menu-filter-open]').forEach(function (button) {
      button.addEventListener('click', function () { menuFilterDialog.showModal(); });
    });
    menuFilterDialog.addEventListener('click', function (event) {
      if (event.target === menuFilterDialog) { menuFilterDialog.close(); }
    });
  }

  document.querySelectorAll('form[data-suggestion]').forEach(function (form) {
    var pending;
    form.querySelector('input[name=details]').addEventListener('change', function () {
      pending = setTimeout(function () {
        form.requestSubmit(form.querySelector('[data-need-it]'));
      }, 0);
    });
    form.addEventListener('submit', function () { clearTimeout(pending); });
  });

  // Shopping view: checkbox posts state change in the background.
  document.querySelectorAll('.shop-item input[type=checkbox]').forEach(function (box) {
    box.addEventListener('change', function () {
      var item = box.closest('.shop-item');
      item.classList.toggle('in-cart', box.checked);
      var body = new URLSearchParams();
      body.set('csrf', item.dataset.csrf);
      body.set('action', 'toggle_cart');
      body.set('list_item_id', item.dataset.id);
      body.set('in_cart', box.checked ? '1' : '0');
      fetch(item.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      }).catch(function () {
        // Revert visual state if the save failed.
        box.checked = !box.checked;
        item.classList.toggle('in-cart', box.checked);
        alert('Could not save — are you offline?');
      });
    });
  });

  // Confirmation prompts.
  document.querySelectorAll('[data-confirm]').forEach(function (el) {
    el.addEventListener('click', function (ev) {
      if (!confirm(el.dataset.confirm)) { ev.preventDefault(); }
    });
  });
});
