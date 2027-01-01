/* Grocery app — minimal vanilla JS helpers. */

document.addEventListener('DOMContentLoaded', function () {
  var suggestionScrollKey = 'grocery-suggestion-scroll';
  var itemScrollKey = 'grocery-item-scroll';
  var recipeScrollKey = 'grocery-recipe-scroll';
  var listLineScrollKey = 'grocery-list-line-scroll';
  var storeScrollKey = 'grocery-store-scroll';
  var pageParams = new URLSearchParams(window.location.search);
  var storePage = pageParams.get('p') === 'store'
    ? window.location.pathname + '?p=store&id=' + pageParams.get('id') : null;
  var suggestionPage = window.location.pathname + '?p=' +
    new URLSearchParams(window.location.search).get('p');
  var suggestionGroups = document.querySelectorAll('[data-suggestion-group]');
  if (suggestionGroups.length) {
    var mobileSuggestions = window.matchMedia('(max-width: 640px)');
    var mobileOpenGroups = [];
    if (mobileSuggestions.matches) {
      suggestionGroups.forEach(function (group) { group.open = false; });
    }
    mobileSuggestions.addEventListener('change', function (event) {
      if (!event.matches) {
        mobileOpenGroups = Array.from(suggestionGroups)
          .filter(function (group) { return group.open; })
          .map(function (group) { return group.dataset.suggestionGroup; });
      }
      suggestionGroups.forEach(function (group) {
        group.open = !event.matches || mobileOpenGroups.includes(group.dataset.suggestionGroup);
      });
    });
  }

  function rememberStoreScroll() {
    if (!storePage) { return; }
    try {
      sessionStorage.setItem(storeScrollKey, JSON.stringify({ page: storePage, y: window.scrollY }));
    } catch (error) {
      console.warn('Could not save store scroll position:', error);
    }
  }

  try {
    var storeScroll = sessionStorage.getItem(storeScrollKey);
    if (storeScroll !== null) {
      sessionStorage.removeItem(storeScrollKey);
      var storePosition = JSON.parse(storeScroll);
      if (storePage && storePosition.page === storePage && Number.isFinite(storePosition.y)) {
        window.scrollTo(0, storePosition.y);
      }
    }
  } catch (error) {
    console.warn('Could not restore store scroll position:', error);
  }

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
      if (storageKey === suggestionScrollKey && suggestionGroups.length) {
        position.openGroups = Array.from(suggestionGroups)
          .filter(function (group) { return group.open; })
          .map(function (group) { return group.dataset.suggestionGroup; });
      }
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
          if (storageKey === suggestionScrollKey && Array.isArray(position.openGroups)) {
            suggestionGroups.forEach(function (group) {
              if (position.openGroups.includes(group.dataset.suggestionGroup)) { group.open = true; }
            });
          }
          var rows = Array.from(document.querySelectorAll(selector));
          var target = rows.find(function (row) {
            return row.dataset[idField] === position.item;
          }) || rows.find(function (row) {
            return row.dataset[idField] === position.next;
          });
          if (target) {
            if (storageKey === suggestionScrollKey && suggestionGroups.length) {
              var group = target.closest('[data-suggestion-group]');
              if (group) { group.open = true; }
              // Let browser scroll restoration finish after reopening categories.
              window.requestAnimationFrame(function () {
                window.requestAnimationFrame(function () {
                  window.scrollBy(0, target.getBoundingClientRect().top - position.offset);
                });
              });
            } else {
              window.scrollBy(0, target.getBoundingClientRect().top - position.offset);
            }
          } else if (Number.isFinite(position.scrollY)) {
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
  document.querySelectorAll('form[data-item-row-delete]').forEach(function (form) {
    form.addEventListener('submit', function () {
      rememberRow(form, '[data-item-row-id]', 'itemRowId', itemScrollKey, true);
    });
  });
  document.querySelectorAll('form[data-recipe-row-delete]').forEach(function (form) {
    form.addEventListener('submit', function () {
      rememberRow(form, '[data-recipe-row-id]', 'recipeRowId', recipeScrollKey, true);
    });
  });
  document.querySelectorAll('form[data-store-scroll]').forEach(function (form) {
    form.addEventListener('submit', rememberStoreScroll);
  });
  document.querySelectorAll('a[data-store-scroll]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      if (!event.defaultPrevented && event.button === 0 &&
          !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
        rememberStoreScroll();
      }
    });
  });

  // Auto-submit forms marked data-autosubmit when any control changes.
  document.querySelectorAll('form[data-autosubmit]').forEach(function (form) {
    form.addEventListener('change', function () {
      var daysInput = document.getElementById('days');
      if (daysInput && daysInput.form === form && !daysInput.reportValidity()) { return; }
      rememberSuggestion(form);
      if (form.dataset && form.dataset.listLineDetails !== undefined) {
        rememberRow(form, '[data-list-line-id]', 'listLineId', listLineScrollKey);
      }
      if (form.dataset && form.dataset.storeScroll !== undefined) {
        rememberStoreScroll();
      }
      form.submit();
    });
  });

  var reviewStart = document.getElementById('review-start');
  if (reviewStart) {
    var reviewForm = reviewStart.form;
    var reviewEnd = reviewForm.querySelector('#review-end');
    var reviewOrderError = reviewForm.querySelector('[data-review-order-error]');
    reviewForm.addEventListener('change', function (event) {
      if (event.target !== reviewStart && event.target !== reviewEnd) { return; }
      var reversed = reviewStart.value && reviewEnd.value && reviewStart.value > reviewEnd.value;
      reviewOrderError.hidden = !reversed;
      if (!reviewStart.validity.valid || !reviewEnd.validity.valid || reversed) { return; }
      if (document.querySelector('[data-track-unsaved] .btn-unsaved') &&
          !window.confirm('Changing review dates will discard unsaved menu changes. Continue?')) {
        reviewStart.value = reviewStart.defaultValue;
        reviewEnd.value = reviewEnd.defaultValue;
        reviewOrderError.hidden = true;
        return;
      }
      reviewForm.requestSubmit();
    });
  }

  var searchableInputs = new WeakMap();
  var editingSearchableInputs = new WeakSet();
  function setSearchableValue(select, value, label) {
    var option = Array.from(select.options).find(function (candidate) { return candidate.value === value; });
    if (!option && value.indexOf('n:') === 0) {
      option = document.createElement('option');
      option.value = value;
      option.textContent = label;
      select.appendChild(option);
    }
    select.value = value;
  }
  document.querySelectorAll('select[data-searchable-select]').forEach(function (select, index) {
    var input = document.createElement('input');
    var list = document.createElement('datalist');
    var options = Array.from(select.options).filter(function (option) { return option.value !== ''; });
    var names = options.map(function (option) { return option.textContent.trim(); });
    var labels = names.map(function (name, i) {
      return names.filter(function (other) { return other.toLocaleLowerCase() === name.toLocaleLowerCase(); }).length > 1
        ? name + ' [' + options[i].value + ']' : name;
    });
    list.id = 'searchable-select-options-' + index;
    options.forEach(function (option, i) {
      var suggestion = document.createElement('option');
      suggestion.value = labels[i];
      list.appendChild(suggestion);
    });
    input.type = 'text';
    input.className = 'searchable-select-input';
    var isMenuSlot = select.hasAttribute('data-menu-slot');
    input.placeholder = isMenuSlot ? 'Type or choose a recipe…' : 'Start typing…';
    if (isMenuSlot) { input.maxLength = 100; }
    input.autocomplete = 'off';
    input.setAttribute('list', list.id);
    if (select.id) {
      input.id = select.id;
      select.id += '-select';
    }
    if (select.hasAttribute('aria-label')) {
      input.setAttribute('aria-label', select.getAttribute('aria-label'));
    }
    function selectedLabel() {
      var optionIndex = options.findIndex(function (option) { return option.value === select.value; });
      return optionIndex === -1 ? '' : labels[optionIndex];
    }
    input.value = selectedLabel();
    input.defaultValue = input.value;
    select.parentNode.insertBefore(input, select.nextSibling);
    select.parentNode.insertBefore(list, input.nextSibling);
    select.classList.add('searchable-select-source');
    searchableInputs.set(select, input);

    select.addEventListener('change', function () {
      if (!editingSearchableInputs.has(input)) {
        input.value = selectedLabel();
        input.setCustomValidity('');
      }
    });
    input.addEventListener('input', function () {
      var value = input.value.trim().toLocaleLowerCase();
      var match = labels.findIndex(function (label) { return label.toLocaleLowerCase() === value; });
      var valid = value === '' || match !== -1 || (isMenuSlot && input.value.length <= 100);
      var message = valid ? '' : 'Choose an option from the list or clear the field.';
      input.setCustomValidity(message);
      if (valid) {
        var selectedValue = match === -1
          ? (isMenuSlot && value !== '' ? 'n:' + input.value.trim() : '')
          : options[match].value;
        if (select.value !== selectedValue) {
          setSearchableValue(select, selectedValue, input.value.trim());
          editingSearchableInputs.add(input);
          select.dispatchEvent(new Event('change', { bubbles: true }));
          editingSearchableInputs.delete(input);
        }
      }
      var form = select.closest('form[data-menu-week]');
      if (form) {
        document.querySelectorAll('form[data-menu-week]').forEach(function (otherForm) {
          if (otherForm === form) { return; }
          var other = otherForm.elements.namedItem(select.name);
          var otherInput = other && searchableInputs.get(other);
          if (otherInput) {
            otherInput.value = input.value;
            otherInput.setCustomValidity(message);
            otherInput.dispatchEvent(new Event('change', { bubbles: true }));
          }
        });
      }
    });
  });

  document.querySelectorAll('form[data-track-unsaved]').forEach(function (form) {
    var saveButton = form.querySelector('[data-unsaved-save]');
    var saveLabel = saveButton.textContent.trim();
    var controls = form.querySelectorAll(
      'input:not([type="hidden"]):not([data-unsaved-ignore]), select:not([data-unsaved-ignore]), textarea:not([data-unsaved-ignore])'
    );
    var updateSaveButton = function () {
      var unsaved = form.dataset.pendingChanges === 'true' || Array.from(controls).some(function (control) {
        if (control.disabled) { return false; }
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

  var menuWeekForms = document.querySelectorAll('form[data-menu-week]');
  menuWeekForms.forEach(function (form) {
    form.querySelectorAll('select[data-menu-slot]').forEach(function (select) {
      select.addEventListener('change', function () {
        menuWeekForms.forEach(function (otherForm) {
          if (otherForm === form) { return; }
          var other = otherForm.elements.namedItem(select.name);
          if (other && other.value !== select.value) {
            var input = searchableInputs.get(select);
            var otherInput = searchableInputs.get(other);
            setSearchableValue(other, select.value, input ? input.value.trim() : '');
            if (input && otherInput) {
              otherInput.value = input.value;
              otherInput.setCustomValidity(input.validationMessage || '');
              editingSearchableInputs.add(otherInput);
            }
            other.dispatchEvent(new Event('change', { bubbles: true }));
            if (otherInput) {
              editingSearchableInputs.delete(otherInput);
              otherInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
          }
        });
      });
    });
  });

  var menuWeekToggles = document.querySelectorAll('[data-menu-week-toggle]');
  if (menuWeekToggles.length) {
    var menuSelectionForms = document.querySelectorAll('form[data-menu-week], form[data-menu-selection]');
    function updateMenuWeeks() {
      var weeks = Array.from(menuWeekToggles)
        .filter(function (toggle) { return toggle.checked; })
        .map(function (toggle) { return toggle.value; });
      menuWeekToggles.forEach(function (toggle) {
        toggle.closest('label').classList.toggle('active', toggle.checked);
      });
      document.querySelectorAll('[data-menu-week-column]').forEach(function (column) {
        column.hidden = !weeks.includes(column.dataset.menuWeekColumn);
        column.querySelectorAll('select, input').forEach(function (control) {
          control.disabled = column.hidden;
        });
      });
      document.querySelectorAll('[data-menu-meal-heading]').forEach(function (heading) {
        heading.colSpan = Math.max(1, weeks.length);
      });
      menuWeekForms.forEach(function (form) {
        form.hidden = weeks.length === 0;
        form.dispatchEvent(new Event('change', { bubbles: true }));
      });
      document.querySelector('[data-menu-no-weeks]').hidden = weeks.length !== 0;
      menuSelectionForms.forEach(function (form) {
        form.querySelectorAll('[data-menu-selected-week]').forEach(function (input) { input.remove(); });
        weeks.forEach(function (week) {
          var input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'weeks[]';
          input.value = week;
          input.setAttribute('data-menu-selected-week', '');
          form.appendChild(input);
        });
      });
      document.querySelectorAll('[data-menu-selection-link]').forEach(function (link) {
        var target = new URL(link.href);
        Array.from(target.searchParams.keys()).forEach(function (key) {
          if (key === 'weeks' || key.startsWith('weeks[')) { target.searchParams.delete(key); }
        });
        weeks.forEach(function (week, index) { target.searchParams.set('weeks[' + index + ']', week); });
        link.href = target.toString();
      });
    }
    menuWeekToggles.forEach(function (toggle) {
      toggle.addEventListener('change', updateMenuWeeks);
    });
    updateMenuWeeks();
  }

  document.querySelectorAll('[data-placement-table]').forEach(function (table) {
    var rows = table.querySelectorAll('[data-placement-row]');
    rows.forEach(function (row) {
      var itemCheckbox = row.querySelector('[data-placement-item-select]');
      var sectionSelect = row.querySelector('[data-placement-section]');
      sectionSelect.addEventListener('change', function () {
        if (!itemCheckbox.checked) { return; }
        rows.forEach(function (selectedRow) {
          var selectedCheckbox = selectedRow.querySelector('[data-placement-item-select]');
          if (selectedCheckbox && selectedCheckbox.checked) {
            selectedRow.querySelector('[data-placement-section]').value = sectionSelect.value;
          }
        });
      });
    });
  });

  document.querySelectorAll('[data-ingredient-row]').forEach(function (row) {
    var editButton = row.querySelector('[data-ingredient-edit]');
    var editFields = row.querySelectorAll('[data-ingredient-edit-field]');
    var displayFields = row.querySelectorAll('[data-ingredient-item-display], [data-ingredient-details-display]');
    editButton.addEventListener('click', function () {
      var editing = editButton.getAttribute('aria-pressed') === 'true';
      editFields.forEach(function (field) {
        if (editing) {
          if (field.tagName === 'SELECT') {
            Array.from(field.options).forEach(function (option) {
              option.selected = option.defaultSelected;
            });
          } else {
            field.value = field.defaultValue;
          }
        }
        field.disabled = editing;
        field.hidden = editing;
      });
      displayFields.forEach(function (field) { field.hidden = !editing; });
      editButton.setAttribute('aria-pressed', String(!editing));
      editButton.textContent = editing ? 'Edit' : 'Cancel edit';
      editFields.forEach(function (field) {
        field.dispatchEvent(new Event('change', { bubbles: true }));
      });
    });

    row.querySelector('.details-column input[data-ingredient-edit-field]').addEventListener('keydown', function (event) {
      if (event.key !== 'Enter' || event.isComposing) { return; }
      event.preventDefault();
      var nextRow = row.nextElementSibling;
      while (nextRow && !nextRow.matches('[data-ingredient-row]')) {
        nextRow = nextRow.nextElementSibling;
      }
      if (nextRow) {
        var nextEditButton = nextRow.querySelector('[data-ingredient-edit]');
        if (nextEditButton.getAttribute('aria-pressed') !== 'true') { nextEditButton.click(); }
        nextRow.querySelector('.details-column input[data-ingredient-edit-field]').focus();
      }
    });

    var removeButton = row.querySelector('[data-ingredient-remove]');
    var removalCheckbox = row.querySelector('[data-ingredient-removal]');
    removeButton.addEventListener('click', function () {
      removalCheckbox.checked = !removalCheckbox.checked;
      row.classList.toggle('ingredient-row-removing', removalCheckbox.checked);
      removeButton.setAttribute('aria-pressed', String(removalCheckbox.checked));
      removeButton.textContent = removalCheckbox.checked ? 'Undo remove' : 'Remove';
      removalCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
    });
  });

  var recipeForm = document.getElementById('recipe-edit-form');
  if (recipeForm) {
    var stageButton = recipeForm.querySelector('[data-stage-ingredient]');
    var stageItem = recipeForm.querySelector('[data-stage-item]');
    var stageDefaultQty = recipeForm.querySelector('[data-stage-default-qty]');
    var stageNewItem = recipeForm.querySelector('[data-stage-new-item]');
    var stageDetails = recipeForm.querySelector('#pending-details');
    var stageMessage = recipeForm.querySelector('[data-stage-message]');
    var ingredientRows = recipeForm.querySelector('[data-ingredient-rows]');
    var emptyIngredientRow = ingredientRows.querySelector('[data-empty-ingredient-row]');
    var rowTemplate = recipeForm.querySelector('#staged-ingredient-row-template');
    var nextAdditionIndex = 0;

    var updateStageDefaultQuantity = function () {
      var selectedOption = stageItem.options[stageItem.selectedIndex];
      var defaultQty = stageItem.value && selectedOption ? selectedOption.dataset.defaultQty : '';
      stageDefaultQty.textContent = defaultQty ? 'Default quantity: ' + defaultQty : '';
      stageDefaultQty.hidden = !defaultQty;
    };

    stageItem.addEventListener('change', updateStageDefaultQuantity);
    updateStageDefaultQuantity();

    stageDetails.addEventListener('keydown', function (event) {
      if (event.key !== 'Enter' || event.isComposing) { return; }
      event.preventDefault();
      stageButton.click();
    });

    var updatePendingChanges = function () {
      recipeForm.dataset.pendingChanges = String(
        ingredientRows.querySelector('[data-staged-ingredient-row]') !== null
      );
      recipeForm.dispatchEvent(new Event('input', { bubbles: true }));
    };

    stageButton.addEventListener('click', function () {
      var stageSearch = searchableInputs.get(stageItem);
      if (stageSearch && !stageSearch.reportValidity()) { return; }
      var selectedOption = stageItem.options[stageItem.selectedIndex];
      var itemId = stageItem.value;
      var newItemName = stageNewItem.value.trim();
      var details = stageDetails.value.trim();
      if (!itemId && !newItemName) {
        stageMessage.textContent = 'Pick an item or type a new item name.';
        return;
      }

      var row = rowTemplate.content.firstElementChild.cloneNode(true);
      var index = nextAdditionIndex++;
      var stagedItemId = row.querySelector('[data-staged-item-id]');
      var stagedNewItem = row.querySelector('[data-staged-new-item]');
      var stagedDetails = row.querySelector('[data-staged-details-value]');
      stagedItemId.name = 'new_ingredients[' + index + '][item_id]';
      stagedNewItem.name = 'new_ingredients[' + index + '][new_item]';
      stagedDetails.name = 'new_ingredients[' + index + '][details]';
      stagedItemId.value = itemId;
      stagedNewItem.value = itemId ? '' : newItemName;
      stagedDetails.value = details;
      row.querySelector('[data-staged-item-name]').textContent = itemId
        ? selectedOption.textContent.trim() : newItemName;
      row.querySelector('[data-staged-default-qty]').textContent = itemId
        ? selectedOption.dataset.defaultQty : '';
      row.querySelector('[data-staged-details]').textContent = details;
      emptyIngredientRow.hidden = true;
      ingredientRows.appendChild(row);
      stageItem.value = '';
      stageNewItem.value = '';
      stageDetails.value = '';
      stageMessage.textContent = '';
      [stageItem, stageNewItem, stageDetails].forEach(function (field) {
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.dispatchEvent(new Event('change', { bubbles: true }));
      });
      updatePendingChanges();
      row.querySelector('[data-discard-staged-ingredient]').addEventListener('click', function () {
        row.remove();
        emptyIngredientRow.hidden = ingredientRows.querySelector('[data-ingredient-row]') !== null
          || ingredientRows.querySelector('[data-staged-ingredient-row]') !== null;
        updatePendingChanges();
      });
    });
  }

  document.querySelectorAll('[data-default-qty-select]').forEach(function (select) {
    var quantity = select.closest('tr').querySelector('[data-default-qty-display]');
    var updateDefaultQuantity = function () {
      var selectedOption = select.options[select.selectedIndex];
      quantity.textContent = selectedOption ? selectedOption.dataset.defaultQty : '';
    };

    select.addEventListener('change', updateDefaultQuantity);
    updateDefaultQuantity();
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
    var details = form.querySelector('input[name=details]');
    details.addEventListener('keydown', function (event) {
      if (event.key !== 'Enter' || event.isComposing) { return; }
      event.preventDefault();
      form.requestSubmit(form.querySelector('[data-need-it]'));
    });
    details.addEventListener('change', function () {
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

  });

  function enableRowReordering(table, rowSelector, saveOrder, keyboard) {
    Array.from(table.querySelectorAll(rowSelector)).forEach(function (row) {
      var handle = row.querySelector('.route-drag-handle');
      var drag = null;

      function clearRouteDrag() {
        if (drag && drag.target) { drag.target.classList.remove('is-drop-target'); }
        row.classList.remove('is-dragging');
        drag = null;
      }

      function targetRouteRow(event) {
        var element = document.elementFromPoint(event.clientX, event.clientY);
        var target = element && element.closest(rowSelector);
        return target && target !== row && table.contains(target) ? target : null;
      }

      handle.addEventListener('pointerdown', function (event) {
        if (event.button !== 0 || !event.isPrimary) { return; }
        drag = { id: event.pointerId, x: event.clientX, y: event.clientY, active: false, target: null };
        handle.setPointerCapture(event.pointerId);
      });
      handle.addEventListener('pointermove', function (event) {
        if (!drag || drag.id !== event.pointerId) { return; }
        if (!drag.active && Math.hypot(event.clientX - drag.x, event.clientY - drag.y) < 8) { return; }
        drag.active = true;
        row.classList.add('is-dragging');
        var target = targetRouteRow(event);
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
        var originalPosition = Array.from(table.querySelectorAll(rowSelector)).indexOf(row);
        var target = drag.active ? targetRouteRow(event) : null;
        var moved = false;
        if (target) {
          var targetRect = target.getBoundingClientRect();
          if (event.clientY < targetRect.top + targetRect.height / 2) {
            target.before(row);
          } else {
            target.after(row);
          }
          var newPosition = Array.from(table.querySelectorAll(rowSelector)).indexOf(row);
          moved = originalPosition !== newPosition;
        }
        clearRouteDrag();
        if (moved) { saveOrder(); }
      });
      handle.addEventListener('pointercancel', clearRouteDrag);
      handle.addEventListener('lostpointercapture', clearRouteDrag);
      if (keyboard) {
        handle.addEventListener('keydown', function (event) {
          if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') { return; }
          event.preventDefault();
          var rows = Array.from(table.querySelectorAll(rowSelector));
          var index = rows.indexOf(row);
          var target = rows[index + (event.key === 'ArrowUp' ? -1 : 1)];
          if (!target) { return; }
          if (event.key === 'ArrowUp') { target.before(row); } else { target.after(row); }
          saveOrder();
        });
      }
    });
  }

  var storeRoute = document.querySelectorAll('[data-store-route]')[0];
  if (storeRoute) {
    enableRowReordering(storeRoute, '.store-route-row', function () {
      var ids = Array.from(storeRoute.querySelectorAll('.store-route-row'))
        .map(function (row) { return row.dataset.sectionId; });
      var body = new URLSearchParams();
      body.set('csrf', storeRoute.dataset.csrf);
      body.set('action', 'reorder_sections');
      body.set('section_ids', JSON.stringify(ids));
      fetch(storeRoute.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      }).then(function (response) {
        if (!response.ok) { throw new Error('Could not save the section order.'); }
        Array.from(storeRoute.querySelectorAll('.store-route-row')).forEach(function (row, index) {
          var number = row.querySelector('.route-number');
          if (number) { number.textContent = String(index + 1); }
        });
      }).catch(function (error) {
        alert(error.message);
        window.location.reload();
      });
    }, false);
  }

  var categoryOrder = document.querySelectorAll('[data-category-order]')[0];
  if (categoryOrder) {
    enableRowReordering(categoryOrder, '.category-order-row', function () {
      var form = document.getElementById('category-reorder-form');
      form.elements.ordered_ids.value = JSON.stringify(
        Array.from(categoryOrder.querySelectorAll('.category-order-row'))
          .map(function (row) { return row.dataset.categoryId; })
      );
      form.submit();
    }, true);
  }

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
