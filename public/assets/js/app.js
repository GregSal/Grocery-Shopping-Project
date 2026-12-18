/* Grocery app — minimal vanilla JS helpers. */

document.addEventListener('DOMContentLoaded', function () {
  var suggestionScrollKey = 'grocery-suggestion-scroll';
  var itemScrollKey = 'grocery-item-scroll';
  var recipeScrollKey = 'grocery-recipe-scroll';
  var listLineScrollKey = 'grocery-list-line-scroll';
  var suggestionPage = window.location.pathname + '?p=' +
    new URLSearchParams(window.location.search).get('p');

  function rememberRow(element, selector, idField, storageKey, preserveWithoutNext) {
    var row = element.closest(selector);
    if (!row) { return; }
    var rows = Array.from(document.querySelectorAll(selector));
    var index = rows.indexOf(row);
    var next = rows[index + 1] || (preserveWithoutNext ? rows[index - 1] : null);
    try {
      var position = {
        page: suggestionPage,
        item: row.dataset[idField],
        next: next ? next.dataset[idField] : null,
        offset: row.getBoundingClientRect().top
      };
      if (preserveWithoutNext) { position.scrollY = window.scrollY; }
      sessionStorage.setItem(storageKey, JSON.stringify(position));
    } catch (error) {
      console.warn('Could not save row scroll position:', error);
    }
  }

  function restoreRow(selector, idField, storageKey) {
    try {
      var savedScroll = sessionStorage.getItem(storageKey);
      if (savedScroll !== null) {
        sessionStorage.removeItem(storageKey);
        var position = JSON.parse(savedScroll);
        if (position.page === suggestionPage) {
          var rows = Array.from(document.querySelectorAll(selector));
          var target = rows.find(function (row) {
            return row.dataset[idField] === position.item;
          }) || rows.find(function (row) {
            return row.dataset[idField] === position.next;
          });
          if (target) {
            window.scrollBy(0, target.getBoundingClientRect().top - position.offset);
          } else if (storageKey === recipeScrollKey && Number.isFinite(position.scrollY)) {
            window.scrollTo(0, position.scrollY);
          }
        }
      }
    } catch (error) {
      console.warn('Could not restore row scroll position:', error);
    }
  }

  function rememberSuggestion(form) {
    rememberRow(form, '[data-suggestion-item-id]', 'suggestionItemId', suggestionScrollKey);
  }

  function rememberItem(element) {
    rememberRow(element, '[data-item-row-id]', 'itemRowId', itemScrollKey);
  }

  restoreRow('[data-suggestion-item-id]', 'suggestionItemId', suggestionScrollKey);
  restoreRow('[data-item-row-id]', 'itemRowId', itemScrollKey);
  restoreRow('[data-recipe-row-id]', 'recipeRowId', recipeScrollKey);
  restoreRow('[data-list-line-id]', 'listLineId', listLineScrollKey);

  document.querySelectorAll('[data-item-row-link]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      if (!event.defaultPrevented && event.button === 0 &&
          !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
        rememberItem(link);
      }
    });
  });
  document.querySelectorAll('form[data-item-row-save]').forEach(function (form) {
    form.addEventListener('submit', function () { rememberItem(form); });
  });
  document.querySelectorAll('form[data-recipe-row-delete]').forEach(function (form) {
    form.addEventListener('submit', function () {
      rememberRow(form, '[data-recipe-row-id]', 'recipeRowId', recipeScrollKey, true);
    });
  });

  // Auto-submit forms marked data-autosubmit when any control changes.
  document.querySelectorAll('form[data-autosubmit]').forEach(function (form) {
    form.addEventListener('change', function () {
      rememberSuggestion(form);
      if (form.dataset && form.dataset.listLineDetails !== undefined) {
        rememberRow(form, '[data-list-line-id]', 'listLineId', listLineScrollKey);
      }
      form.submit();
    });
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
    form.addEventListener('submit', function () {
      clearTimeout(pending);
      rememberSuggestion(form);
    });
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
