<?php
declare(strict_types=1);

$db = $GLOBALS['template_editor_db'] ?? account_db();
$id = (int)($_GET['id'] ?? 0);
$recipe = db_row($db, 'SELECT * FROM recipes WHERE id = ?', [$id]);
if ($recipe === null) {
    flash('error', 'Recipe not found.');
    redirect('recipes');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (($_POST['action'] ?? '') === 'save') {
        $mealTimeId = (int)($_POST['meal_time_id'] ?? 0);
        if ($mealTimeId === 0 || db_val($db, 'SELECT id FROM meal_times WHERE id = ?', [$mealTimeId]) === null) {
            flash('error', 'Choose a valid meal time.');
            redirect('recipe', ['id' => $id]);
        }

        $postedIngredientItems = $_POST['ingredient_item'] ?? [];
        $postedIngredientDetails = $_POST['ingredient_details'] ?? [];
        $postedRemovals = $_POST['remove_ingredients'] ?? [];
        $postedAdditions = $_POST['new_ingredients'] ?? [];
        if (
            !is_array($postedIngredientItems)
            || !is_array($postedIngredientDetails)
            || !is_array($postedRemovals)
            || !is_array($postedAdditions)
        ) {
            flash('error', 'Ingredient changes are invalid.');
            redirect('recipe', ['id' => $id]);
        }

        $ingredientUpdates = [];
        foreach ($postedIngredientItems as $rawLineId => $rawItemId) {
            $lineId = filter_var((string)$rawLineId, FILTER_VALIDATE_INT);
            $itemId = is_string($rawItemId) || is_int($rawItemId)
                ? filter_var((string)$rawItemId, FILTER_VALIDATE_INT) : false;
            $details = $postedIngredientDetails[$rawLineId] ?? null;
            if (
                $lineId === false || $lineId < 1
                || db_val($db, 'SELECT id FROM recipe_items WHERE id = ? AND recipe_id = ?', [$lineId, $id]) === null
            ) {
                flash('error', 'An ingredient could not be found.');
                redirect('recipe', ['id' => $id]);
            }
            if (
                $itemId === false || $itemId < 1
                || db_val($db, 'SELECT id FROM items WHERE id = ?', [$itemId]) === null
            ) {
                flash('error', 'Choose a valid ingredient item.');
                redirect('recipe', ['id' => $id]);
            }
            if (!is_string($details) || mb_strlen($details, 'UTF-8') > 255) {
                flash('error', 'Ingredient details must be 255 characters or fewer.');
                redirect('recipe', ['id' => $id]);
            }
            $ingredientUpdates[(int)$lineId] = [
                'item_id' => (int)$itemId,
                'details' => trim($details),
            ];
        }

        $removalIds = [];
        foreach ($postedRemovals as $rawLineId) {
            $lineId = is_string($rawLineId) || is_int($rawLineId)
                ? filter_var((string)$rawLineId, FILTER_VALIDATE_INT) : false;
            if (
                $lineId === false || $lineId < 1
                || db_val($db, 'SELECT id FROM recipe_items WHERE id = ? AND recipe_id = ?', [$lineId, $id]) === null
            ) {
                flash('error', 'An ingredient could not be found.');
                redirect('recipe', ['id' => $id]);
            }
            $removalIds[(int)$lineId] = true;
        }

        $pendingItemId = $_POST['pending_item_id'] ?? '';
        $pendingNewItem = $_POST['pending_new_item'] ?? '';
        $pendingDetails = $_POST['pending_details'] ?? '';
        if (!is_string($pendingItemId) || !is_string($pendingNewItem) || !is_string($pendingDetails)) {
            flash('error', 'New ingredient details are invalid.');
            redirect('recipe', ['id' => $id]);
        }
        if ($pendingItemId !== '' || trim($pendingNewItem) !== '' || trim($pendingDetails) !== '') {
            $postedAdditions[] = [
                'item_id' => $pendingItemId,
                'new_item' => $pendingNewItem,
                'details' => $pendingDetails,
            ];
        }

        $ingredientAdditions = [];
        foreach ($postedAdditions as $addition) {
            if (!is_array($addition)) {
                flash('error', 'New ingredient details are invalid.');
                redirect('recipe', ['id' => $id]);
            }
            $rawItemId = $addition['item_id'] ?? '';
            $newItem = $addition['new_item'] ?? '';
            $details = $addition['details'] ?? '';
            if (
                (!is_string($rawItemId) && !is_int($rawItemId))
                || !is_string($newItem)
                || !is_string($details)
            ) {
                flash('error', 'New ingredient details are invalid.');
                redirect('recipe', ['id' => $id]);
            }
            $itemId = null;
            if ((string)$rawItemId !== '') {
                $itemId = filter_var((string)$rawItemId, FILTER_VALIDATE_INT);
                if ($itemId === false || $itemId < 1 || db_val($db, 'SELECT id FROM items WHERE id = ?', [$itemId]) === null) {
                    flash('error', 'Choose a valid ingredient item.');
                    redirect('recipe', ['id' => $id]);
                }
            }
            $newItem = trim($newItem);
            $details = trim($details);
            if ($itemId === null && $newItem === '' && $details === '') {
                continue;
            }
            if ($itemId === null && $newItem === '') {
                flash('error', 'Pick an item or type a new item name.');
                redirect('recipe', ['id' => $id]);
            }
            if ($itemId === null && mb_strlen($newItem, 'UTF-8') > 100) {
                flash('error', 'New item names must be 100 characters or fewer.');
                redirect('recipe', ['id' => $id]);
            }
            if (mb_strlen($details, 'UTF-8') > 255) {
                flash('error', 'Ingredient details must be 255 characters or fewer.');
                redirect('recipe', ['id' => $id]);
            }
            $ingredientAdditions[] = [
                'item_id' => $itemId !== null ? (int)$itemId : null,
                'new_item' => $newItem,
                'details' => $details,
            ];
        }

        try {
            $db->beginTransaction();
            db_exec($db,
                'UPDATE recipes SET name = ?, season_id = ?, meal_time_id = ?, complexity_id = ?, lunch_leftovers = ?, notes = ?, active = ?
                 WHERE id = ?',
                [
                    trim($_POST['name'] ?? ''),
                    ($_POST['season_id'] ?? '') !== '' ? (int)$_POST['season_id'] : null,
                    $mealTimeId,
                    ($_POST['complexity_id'] ?? '') !== '' ? (int)$_POST['complexity_id'] : null,
                    isset($_POST['lunch_leftovers']) ? 1 : 0,
                    trim($_POST['notes'] ?? '') ?: null,
                    isset($_POST['active']) ? 1 : 0,
                    $id,
                ]);
            db_exec($db, 'DELETE FROM recipe_tags WHERE recipe_id = ?', [$id]);
            foreach ((array)($_POST['tags'] ?? []) as $tagId) {
                db_exec($db, 'INSERT INTO recipe_tags (recipe_id, tag_id) VALUES (?, ?)', [$id, (int)$tagId]);
            }
            db_exec($db, 'DELETE FROM recipe_cooks WHERE recipe_id = ?', [$id]);
            foreach ((array)($_POST['cooks'] ?? []) as $personId) {
                db_exec($db, 'INSERT INTO recipe_cooks (recipe_id, person_id) VALUES (?, ?)', [$id, (int)$personId]);
            }

            foreach (array_keys($removalIds) as $lineId) {
                db_exec($db, 'DELETE FROM recipe_items WHERE id = ? AND recipe_id = ?', [$lineId, $id]);
            }
            foreach ($ingredientUpdates as $lineId => $ingredient) {
                if (isset($removalIds[$lineId])) {
                    continue;
                }
                db_exec($db,
                    'UPDATE recipe_items SET item_id = ?, details = ? WHERE id = ? AND recipe_id = ?',
                    [
                        $ingredient['item_id'],
                        $ingredient['details'] !== '' ? $ingredient['details'] : null,
                        $lineId,
                        $id,
                    ]);
            }
            foreach ($ingredientAdditions as $addition) {
                $itemId = $addition['item_id'];
                if ($itemId === null) {
                    $existingItemId = db_val($db, 'SELECT id FROM items WHERE name = ?', [$addition['new_item']]);
                    if ($existingItemId !== null) {
                        $itemId = (int)$existingItemId;
                    } else {
                        db_exec($db, 'INSERT INTO items (name, active) VALUES (?, 1)', [$addition['new_item']]);
                        $itemId = (int)$db->lastInsertId();
                    }
                }
                db_exec($db,
                    'INSERT INTO recipe_items (recipe_id, item_id, details) VALUES (?, ?, ?)',
                    [$id, $itemId, $addition['details'] !== '' ? $addition['details'] : null]);
            }
            $db->commit();
            flash('ok', 'Recipe saved.');
        } catch (PDOException $ex) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            flash('error', str_contains($ex->getMessage(), 'Duplicate')
                ? 'That name is already in use.' : 'Database error: ' . $ex->getMessage());
        }
    }
    redirect('recipe', ['id' => $id]);
}

$seasons      = db_all($db, 'SELECT * FROM seasons ORDER BY name');
$mealTimes    = db_all($db, 'SELECT * FROM meal_times ORDER BY sort_order, name');
$complexities = db_all($db, 'SELECT * FROM meal_complexity ORDER BY sort_order, name');
$tags    = db_all($db, 'SELECT * FROM meal_tags ORDER BY sort_order, name');
$people  = db_all($db, 'SELECT * FROM people ORDER BY name');
$items   = db_all($db, 'SELECT * FROM items ORDER BY name');
$myTags  = array_map('intval', array_column(
    db_all($db, 'SELECT tag_id FROM recipe_tags WHERE recipe_id = ?', [$id]), 'tag_id'));
$myCooks = array_map('intval', array_column(
    db_all($db, 'SELECT person_id FROM recipe_cooks WHERE recipe_id = ?', [$id]), 'person_id'));
$lines = db_all($db,
    'SELECT ri.*, i.name AS item_name, i.default_qty, i.default_unit FROM recipe_items ri
     JOIN items i ON i.id = ri.item_id WHERE ri.recipe_id = ? ORDER BY i.name', [$id]);

page_header('Recipe: ' . $recipe['name'], 'recipes');
?>
<p><a href="<?= e(url('recipes')) ?>">← All recipes</a></p>

<form id="recipe-edit-form" method="post" data-track-unsaved>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <div class="card">
    <label>Name</label>
    <input type="text" name="name" value="<?= e($recipe['name']) ?>" required>

    <div class="form-row">
      <div>
        <label>Season</label>
        <select name="season_id">
          <option value="">—</option>
          <?php foreach ($seasons as $s): ?>
            <option value="<?= $s['id'] ?>" <?= (int)$recipe['season_id'] === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label>Meal time</label>
        <select name="meal_time_id" required>
          <?php foreach ($mealTimes as $mealTime): ?>
            <option value="<?= $mealTime['id'] ?>" <?= (int)$recipe['meal_time_id'] === (int)$mealTime['id'] ? 'selected' : '' ?>>
              <?= e($mealTime['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label>Meal complexity</label>
        <select name="complexity_id">
          <option value="">—</option>
          <?php foreach ($complexities as $complexity): ?>
            <option value="<?= $complexity['id'] ?>" <?= (int)$recipe['complexity_id'] === (int)$complexity['id'] ? 'selected' : '' ?>>
              <?= e($complexity['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <?php if ($tags): ?>
      <label>Tags</label>
      <?php foreach ($tags as $t): ?>
        <label style="display:inline-block; font-weight: normal; margin-right: 0.8rem;">
          <input type="checkbox" name="tags[]" value="<?= $t['id'] ?>" <?= in_array((int)$t['id'], $myTags, true) ? 'checked' : '' ?>>
          <?= e($t['name']) ?>
          <?php if (!empty($t['description'])): ?>
            <span class="small muted">— <?= e($t['description']) ?></span>
          <?php endif; ?>
        </label>
      <?php endforeach; ?>
    <?php endif; ?>

    <?php if ($people): ?>
      <label>Cooks</label>
      <?php foreach ($people as $p): ?>
        <label style="display:inline-block; font-weight: normal; margin-right: 0.8rem;">
          <input type="checkbox" name="cooks[]" value="<?= $p['id'] ?>" <?= in_array((int)$p['id'], $myCooks, true) ? 'checked' : '' ?>>
          <?= e($p['name']) ?>
        </label>
      <?php endforeach; ?>
    <?php else: ?>
      <p class="small muted">Add household members under <a href="<?= e(url('people')) ?>">People</a> to assign cooks.</p>
    <?php endif; ?>

    <label style="font-weight: normal;">
      <input type="checkbox" name="lunch_leftovers" <?= $recipe['lunch_leftovers'] ? 'checked' : '' ?>>
      Leftovers make a later lunch
    </label>
    <label style="font-weight: normal;">
      <input type="checkbox" name="active" <?= $recipe['active'] ? 'checked' : '' ?>>
      Active (appears in menu planning)
    </label>

    <label>Notes</label>
    <textarea name="notes"><?= e($recipe['notes'] ?? '') ?></textarea>
  </div>

  <div class="card">
    <h2>Ingredients</h2>
    <div class="items-table">
      <table class="grid recipe-ingredients-table mobile-card-table">
        <tr class="mobile-card-head">
          <th>Item</th>
          <th class="default-quantity-column">Default quantity</th>
          <th class="details-column">Details</th>
          <th></th>
        </tr>
        <tbody data-ingredient-rows>
          <?php foreach ($lines as $line): ?>
            <?php $lineId = (int)$line['id']; ?>
            <tr data-ingredient-row>
              <td data-label="Item">
                <span data-ingredient-item-display><?= e($line['item_name']) ?></span>
                <select name="ingredient_item[<?= $lineId ?>]" data-default-qty-select aria-label="Ingredient item"
                  data-ingredient-edit-field hidden disabled>
                  <?php foreach ($items as $item): ?>
                    <?php $itemDefaultQty = format_default_qty(
                        $item['default_qty'] !== null ? (float)$item['default_qty'] : null,
                        $item['default_unit']
                    ); ?>
                    <option value="<?= (int)$item['id'] ?>" data-default-qty="<?= e($itemDefaultQty) ?>"
                      <?= (int)$item['id'] === (int)$line['item_id'] ? 'selected' : '' ?>>
                      <?= e($item['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </td>
              <td class="default-quantity-column" data-label="Default quantity">
                <span data-default-qty-display><?= e(format_default_qty(
                    $line['default_qty'] !== null ? (float)$line['default_qty'] : null,
                    $line['default_unit']
                )) ?></span>
              </td>
              <td class="details-column" data-label="Details">
                <span data-ingredient-details-display><?= e($line['details'] ?? '') ?></span>
                <input name="ingredient_details[<?= $lineId ?>]" type="text" maxlength="255" aria-label="Ingredient details"
                  value="<?= e($line['details'] ?? '') ?>" data-ingredient-edit-field hidden disabled
                  style="max-width: 100%;">
              </td>
              <td>
                <input type="checkbox" name="remove_ingredients[]" value="<?= $lineId ?>"
                  data-ingredient-removal hidden>
                <button type="button" class="btn-small btn-quiet" data-ingredient-edit aria-pressed="false">Edit</button>
                <button type="button" class="btn-small btn-danger" data-ingredient-remove aria-pressed="false">Remove</button>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr data-empty-ingredient-row <?= $lines ? 'hidden' : '' ?>>
            <td colspan="4" class="muted">No ingredients yet.</td>
          </tr>
        </tbody>
      </table>
    </div>

    <template id="staged-ingredient-row-template">
      <tr data-staged-ingredient-row>
        <td data-label="Item">
          <span data-staged-item-name></span>
          <input type="hidden" data-staged-item-id>
          <input type="hidden" data-staged-new-item>
        </td>
        <td class="default-quantity-column" data-label="Default quantity"><span data-staged-default-qty></span></td>
        <td class="details-column" data-label="Details">
          <span data-staged-details></span>
          <input type="hidden" data-staged-details-value>
        </td>
        <td><button type="button" class="btn-small btn-quiet" data-discard-staged-ingredient>Undo</button></td>
      </tr>
    </template>

    <h2>Add ingredient</h2>
    <div class="form-row">
      <div>
        <label for="pending-item-id">Existing item</label>
        <select id="pending-item-id" name="pending_item_id" data-stage-item data-searchable-select>
          <option value="">— pick —</option>
          <?php foreach ($items as $item): ?>
            <?php $itemDefaultQty = format_default_qty(
                $item['default_qty'] !== null ? (float)$item['default_qty'] : null,
                $item['default_unit']
            ); ?>
            <option value="<?= (int)$item['id'] ?>" data-default-qty="<?= e($itemDefaultQty) ?>">
              <?= e($item['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <div class="small muted" data-stage-default-qty aria-live="polite" hidden></div>
      </div>
      <div>
        <label for="pending-new-item">…or new item</label>
        <input id="pending-new-item" name="pending_new_item" type="text" maxlength="100"
          placeholder="e.g. Basil" data-stage-new-item>
      </div>
      <div>
        <label for="pending-details">Details</label>
        <input id="pending-details" name="pending_details" type="text" maxlength="255"
          placeholder="e.g. 2 cups, finely chopped" style="max-width: 16rem;">
      </div>
      <div><button type="button" class="btn-small btn-quiet" data-stage-ingredient>Stage ingredient</button></div>
    </div>
    <p class="small muted" data-stage-message aria-live="polite"></p>
    <p class="small muted">Recipe and ingredient changes are saved together.</p>
    <p><button type="submit" data-unsaved-save>Save recipe</button></p>
  </div>
</form>
<?php
page_footer();
