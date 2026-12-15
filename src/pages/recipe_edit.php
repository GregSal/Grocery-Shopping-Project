<?php
declare(strict_types=1);

$db = account_db();
$id = (int)($_GET['id'] ?? 0);
$recipe = db_row($db, 'SELECT * FROM recipes WHERE id = ?', [$id]);
if ($recipe === null) {
    flash('error', 'Recipe not found.');
    redirect('recipes');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save') {
            $mealTimeId = (int)($_POST['meal_time_id'] ?? 0);
            if ($mealTimeId === 0 || db_val($db, 'SELECT id FROM meal_times WHERE id = ?', [$mealTimeId]) === null) {
                flash('error', 'Choose a valid meal time.');
                redirect('recipe', ['id' => $id]);
            }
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
            // Tags: replace the set.
            db_exec($db, 'DELETE FROM recipe_tags WHERE recipe_id = ?', [$id]);
            foreach ((array)($_POST['tags'] ?? []) as $tagId) {
                db_exec($db, 'INSERT INTO recipe_tags (recipe_id, tag_id) VALUES (?, ?)', [$id, (int)$tagId]);
            }
            // Cooks: replace the set.
            db_exec($db, 'DELETE FROM recipe_cooks WHERE recipe_id = ?', [$id]);
            foreach ((array)($_POST['cooks'] ?? []) as $personId) {
                db_exec($db, 'INSERT INTO recipe_cooks (recipe_id, person_id) VALUES (?, ?)', [$id, (int)$personId]);
            }
            flash('ok', 'Recipe saved.');
        } elseif ($action === 'add_ingredient') {
            $itemId = ($_POST['item_id'] ?? '') !== '' ? (int)$_POST['item_id'] : null;
            $newItem = trim($_POST['new_item'] ?? '');
            if ($itemId === null && $newItem !== '') {
                // Inline item creation (or reuse by exact name).
                $existing = db_val($db, 'SELECT id FROM items WHERE name = ?', [$newItem]);
                if ($existing !== null) {
                    $itemId = (int)$existing;
                } else {
                    db_exec($db, 'INSERT INTO items (name, active) VALUES (?, 1)', [$newItem]);
                    $itemId = (int)$db->lastInsertId();
                }
            }
            if ($itemId !== null) {
                $details = $_POST['details'] ?? '';
                if (!is_string($details) || mb_strlen($details, 'UTF-8') > 255) {
                    flash('error', 'Ingredient details must be 255 characters or fewer.');
                    redirect('recipe', ['id' => $id]);
                }
                $details = trim($details);
                db_exec($db,
                    'INSERT INTO recipe_items (recipe_id, item_id, details) VALUES (?, ?, ?)',
                    [$id, $itemId, $details !== '' ? $details : null]);
                flash('ok', 'Ingredient added.');
            } else {
                flash('error', 'Pick an item or type a new item name.');
            }
        } elseif ($action === 'remove_ingredient') {
            db_exec($db, 'DELETE FROM recipe_items WHERE id = ? AND recipe_id = ?', [(int)$_POST['line_id'], $id]);
            flash('ok', 'Ingredient removed.');
        }
    } catch (PDOException $ex) {
        flash('error', str_contains($ex->getMessage(), 'Duplicate')
            ? 'That name is already in use.' : 'Database error: ' . $ex->getMessage());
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
    'SELECT ri.*, i.name AS item_name FROM recipe_items ri
     JOIN items i ON i.id = ri.item_id WHERE ri.recipe_id = ? ORDER BY i.name', [$id]);

page_header('Recipe: ' . $recipe['name'], 'recipes');
?>
<p><a href="<?= e(url('recipes')) ?>">← All recipes</a></p>

<div class="card">
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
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
    <p><button type="submit">Save recipe</button></p>
  </form>
</div>

<div class="card">
  <h2>Ingredients</h2>
  <table class="grid" style="max-width: 36rem;">
    <tr><th>Ingredient</th><th></th></tr>
    <?php foreach ($lines as $line): ?>
      <tr>
        <td><?= e($line['item_name']) ?><?= $line['details'] !== null && $line['details'] !== '' ? ', ' . e($line['details']) : '' ?></td>
        <td>
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="remove_ingredient">
            <input type="hidden" name="line_id" value="<?= $line['id'] ?>">
            <button type="submit" class="btn-small btn-danger">Remove</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$lines): ?><tr><td colspan="2" class="muted">No ingredients yet.</td></tr><?php endif; ?>
  </table>

  <h2>Add ingredient</h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_ingredient">
    <div>
      <label>Existing item</label>
      <select name="item_id">
        <option value="">— pick —</option>
        <?php foreach ($items as $i): ?>
          <option value="<?= $i['id'] ?>"><?= e($i['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label>…or new item</label>
      <input type="text" name="new_item" placeholder="e.g. Basil">
    </div>
    <div>
      <label>Details</label>
      <input type="text" name="details" maxlength="255" placeholder="e.g. 2 cups, finely chopped" style="max-width: 16rem;">
    </div>
    <div><button type="submit">Add</button></div>
  </form>
</div>
<?php
page_footer();
