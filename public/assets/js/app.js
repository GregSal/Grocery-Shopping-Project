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

  var shopScrollKey = 'grocery-shop-location-scroll';
  try {
    var shopScroll = sessionStorage.getItem(shopScrollKey);
    if (shopScroll !== null) {
      sessionStorage.removeItem(shopScrollKey);
      var shopPosition = JSON.parse(shopScroll);
      if (shopPosition.page === window.location.pathname + window.location.search) {
        window.scrollTo(0, shopPosition.y);
      }
    }
  } catch (error) {
    console.warn('Could not restore shop scroll position:', error);
  }

  function moveShopItem(item, destination, newSectionName) {
    var currentSection = item.closest('.shop-section');
    if (item.dataset.moving || destination === currentSection.dataset.sectionId) { return; }
    if (item.dataset.savingCart) {
      alert('Wait for the shopping item to finish saving before changing its location.');
      return;
    }
    var createItem = item.dataset.adHoc === '1' && destination !== 'unplaced';
    if (createItem && !confirm('Add this item to the catalog so its store location can be saved?')) { return; }

    item.dataset.moving = '1';
    var cartBox = item.querySelector('input[type=checkbox]');
    cartBox.disabled = true;
    var body = new URLSearchParams();
    body.set('csrf', item.dataset.csrf);
    body.set('action', 'move_item');
    body.set('list_item_id', item.dataset.id);
    body.set('destination', destination);
    body.set('new_section_name', newSectionName || '');
    body.set('create_item', createItem ? '1' : '0');

    function save() {
      return fetch(item.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      }).then(function (response) {
        return response.json().then(function (result) {
          if (!response.ok || !result.ok) {
            if (result.code === 'existing_item' && body.get('use_existing') !== '1' &&
                confirm('An item with this name already exists. Use the existing catalog item?')) {
              body.set('use_existing', '1');
              return save();
            }
            throw new Error(result.message || 'Could not save the location.');
          }
          return result;
        });
      });
    }

    save().then(function () {
      try {
        sessionStorage.setItem(shopScrollKey, JSON.stringify({
          page: window.location.pathname + window.location.search, y: window.scrollY
        }));
      } catch (error) {
        console.warn('Could not save shop scroll position:', error);
      }
      window.location.reload();
    }).catch(function (error) {
      alert(error.message || 'Could not save the location. Please try again.');
      delete item.dataset.moving;
      cartBox.disabled = false;
    });
  }

  document.querySelectorAll('.shop-item').forEach(function (item) {
    var destination = item.querySelector('[data-shop-destination]');
    var newLocation = item.querySelector('[data-shop-new-location]');
    var newName = newLocation.querySelector('input');
    var handle = item.querySelector('.shop-drag-handle');
    var drag = null;

    destination.addEventListener('change', function () {
      newLocation.hidden = destination.value !== 'new';
      if (!newLocation.hidden) { newName.focus(); }
    });
    item.querySelector('[data-shop-move]').addEventListener('click', function () {
      if (destination.value === 'new' && !newName.value.trim()) {
        alert('Enter a name for the new location.');
        newName.focus();
        return;
      }
      moveShopItem(item, destination.value, newName.value);
    });

    function dropTarget(event) {
      var element = document.elementFromPoint(event.clientX, event.clientY);
      var section = element && element.closest('.shop-section[data-section-id]');
      return section && section !== item.closest('.shop-section') ? section : null;
    }
    function clearDrag() {
      if (drag && drag.target) { drag.target.classList.remove('is-drop-target'); }
      item.classList.remove('is-dragging');
      drag = null;
    }
    handle.addEventListener('pointerdown', function (event) {
      if (event.button !== 0 || !event.isPrimary || item.dataset.moving) { return; }
      drag = { id: event.pointerId, x: event.clientX, y: event.clientY, active: false, target: null };
      handle.setPointerCapture(event.pointerId);
    });
    handle.addEventListener('pointermove', function (event) {
      if (!drag || drag.id !== event.pointerId) { return; }
      if (!drag.active && Math.hypot(event.clientX - drag.x, event.clientY - drag.y) < 8) { return; }
      drag.active = true;
      item.classList.add('is-dragging');
      var target = dropTarget(event);
      if (target !== drag.target) {
        if (drag.target) { drag.target.classList.remove('is-drop-target'); }
        if (target) { target.classList.add('is-drop-target'); }
        drag.target = target;
      }
      if (event.clientY < 48) { window.scrollBy(0, -12); }
      if (event.clientY > window.innerHeight - 48) { window.scrollBy(0, 12); }
    });
    handle.addEventListener('pointerup', function (event) {
      if (!drag || drag.id !== event.pointerId) { return; }
      var target = drag.active ? dropTarget(event) : null;
      clearDrag();
      if (target) { moveShopItem(item, target.dataset.sectionId, ''); }
    });
    handle.addEventListener('pointercancel', clearDrag);
    handle.addEventListener('lostpointercapture', clearDrag);
  });

  // Shopping view: checkbox posts state change in the background.
  var showChecked = document.getElementById('shop-show-checked');
  document.querySelectorAll('.shop-item input[type=checkbox]').forEach(function (box) {
    box.addEventListener('change', function () {
      var item = box.closest('.shop-item');
      item.classList.toggle('in-cart', box.checked);
      item.dataset.savingCart = '1';
      box.disabled = true;
      var body = new URLSearchParams();
      body.set('csrf', item.dataset.csrf);
      body.set('action', 'toggle_cart');
      body.set('list_item_id', item.dataset.id);
      body.set('in_cart', box.checked ? '1' : '0');
      fetch(item.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      }).then(function (response) {
        if (!response.ok) { throw new Error('Shopping item update failed'); }
        return response.json();
      }).then(function (result) {
        if (!result.ok) { throw new Error('Shopping item update failed'); }
        if (box.checked && showChecked && !showChecked.checked) {
          var section = item.closest('.shop-section');
          item.remove();
          if (!section.querySelector('.shop-item')) { section.remove(); }
          if (!document.querySelector('.shop-item')) {
            document.getElementById('shop-no-visible-items').hidden = false;
          }
        }
      }).catch(function () {
        // Revert visual state if the save failed.
        box.checked = !box.checked;
        item.classList.toggle('in-cart', box.checked);
        alert('Could not save — are you offline?');
      }).finally(function () {
        delete item.dataset.savingCart;
        box.disabled = false;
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
