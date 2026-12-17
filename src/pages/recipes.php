<?php
declare(strict_types=1);

$db = account_db();
$filterParams = array_filter([
    'tag' => $_GET['tag'] ?? null,
    'season' => $_GET['season'] ?? null,
    'q' => $_GET['q'] ?? null,
    'inactive' => $_GET['inactive'] ?? null,
], static fn($value) => $value !== null && $value !== '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (($_POST['action'] ?? '') === 'add') {
        $name = trim($_POST['name'] ?? '');
        $mealTimeId = (int)($_POST['meal_time_id'] ?? 0);
        if ($name !== '' && $mealTimeId > 0) {
            try {
                db_exec($db, 'INSERT INTO recipes (name, meal_time_id, active) VALUES (?, ?, 1)', [$name, $mealTimeId]);
                redirect('recipe', ['id' => (int)$db->lastInsertId()]);
            } catch (PDOException $ex) {
                flash('error', str_contains($ex->getMessage(), 'Duplicate')
                    ? 'A recipe with that name already exists.' : $ex->getMessage());
            }
        } elseif ($name !== '') {
            flash('error', 'Choose a meal time.');
        }
    } elseif (($_POST['action'] ?? '') === 'delete') {
        db_exec($db, 'DELETE FROM recipes WHERE id = ?', [(int)$_POST['id']]);
        flash('ok', 'Recipe deleted.');
        redirect('recipes', $filterParams);
    }
    redirect('recipes');
}

$tags      = db_all($db, 'SELECT * FROM meal_tags ORDER BY sort_order, name');
$seasons   = db_all($db, 'SELECT * FROM seasons ORDER BY name');
$mealTimes = db_all($db, 'SELECT * FROM meal_times ORDER BY sort_order, name');
$supperMealTimeId = db_val($db, 'SELECT id FROM meal_times WHERE name = ?', ['Supper']);

$filterTag    = ($_GET['tag'] ?? '') !== '' ? (int)$_GET['tag'] : null;
$filterSeason = ($_GET['season'] ?? '') !== '' ? (int)$_GET['season'] : null;
$showInactive = ($_GET['inactive'] ?? '') === '1';
$search       = trim($_GET['q'] ?? '');

$sql = 'SELECT r.*, s.name AS season_name, mt.name AS meal_time_name,
               mc.name AS complexity_name
        FROM recipes r
        LEFT JOIN seasons s ON s.id = r.season_id
        JOIN meal_times mt ON mt.id = r.meal_time_id
        LEFT JOIN meal_complexity mc ON mc.id = r.complexity_id
        WHERE 1=1';
$params = [];
if (!$showInactive)         { $sql .= ' AND r.active = 1'; }
if ($filterSeason !== null) { $sql .= ' AND r.season_id = ?'; $params[] = $filterSeason; }
if ($search !== '')         { $sql .= ' AND r.name LIKE ?'; $params[] = '%' . $search . '%'; }
if ($filterTag !== null) {
    $sql .= ' AND EXISTS (SELECT 1 FROM recipe_tags rt WHERE rt.recipe_id = r.id AND rt.tag_id = ?)';
    $params[] = $filterTag;
}
$sql .= ' ORDER BY r.name';
$recipes = db_all($db, $sql, $params);

$tagsByRecipe = [];
foreach (db_all($db,
    'SELECT rt.recipe_id, t.name FROM recipe_tags rt JOIN meal_tags t ON t.id = rt.tag_id
     ORDER BY t.sort_order, t.name') as $row) {
    $tagsByRecipe[(int)$row['recipe_id']][] = $row['name'];
}

page_header('Recipes', 'recipes');
?>
<div class="card">
  <form method="get" class="form-row" data-autosubmit>
    <input type="hidden" name="p" value="recipes">
    <div>
      <label for="tag">Tag</label>
      <select name="tag" id="tag">
        <option value="">All</option>
        <?php foreach ($tags as $t): ?>
          <option value="<?= $t['id'] ?>" <?= $filterTag === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="season">Season</label>
      <select name="season" id="season">
        <option value="">All</option>
        <?php foreach ($seasons as $s): ?>
          <option value="<?= $s['id'] ?>" <?= $filterSeason === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="q">Search</label>
      <input type="text" name="q" id="q" value="<?= e($search) ?>">
    </div>
    <div>
      <label><input type="checkbox" name="inactive" value="1" <?= $showInactive ? 'checked' : '' ?>> show retired</label>
    </div>
    <div><button type="submit" class="btn-quiet">Filter</button></div>
  </form>
  <p class="small"><a href="<?= e(url('tags')) ?>">Manage meal tags →</a></p>
</div>

<div class="card">
  <h2>New recipe</h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div><label>Name</label><input type="text" name="name" required></div>
    <div>
      <label>Meal time</label>
      <select name="meal_time_id" required>
        <?php foreach ($mealTimes as $mealTime): ?>
          <option value="<?= $mealTime['id'] ?>" <?= (int)$supperMealTimeId === (int)$mealTime['id'] ? 'selected' : '' ?>>
            <?= e($mealTime['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><button type="submit">Create &amp; edit</button></div>
  </form>
</div>

<table class="grid">
  <tr><th>Recipe</th><th>Meal time</th><th>Meal complexity</th><th>Season</th><th>Tags</th><th></th></tr>
  <?php foreach ($recipes as $r): ?>
    <tr data-recipe-row-id="<?= (int)$r['id'] ?>">
      <td>
        <a href="<?= e(url('recipe', ['id' => $r['id']])) ?>"><?= e($r['name']) ?></a>
        <?= $r['active'] ? '' : ' <span class="muted small">(retired)</span>' ?>
        <?= $r['lunch_leftovers'] ? ' <span class="tag-chip">leftovers→lunch</span>' : '' ?>
      </td>
      <td><?= e($r['meal_time_name']) ?></td>
      <td><?= e($r['complexity_name'] ?? '—') ?></td>
      <td><?= e($r['season_name'] ?? '—') ?></td>
      <td>
        <?php foreach ($tagsByRecipe[(int)$r['id']] ?? [] as $tn): ?>
          <span class="tag-chip"><?= e($tn) ?></span>
        <?php endforeach; ?>
      </td>
      <td class="actions">
        <form method="post" class="inline-form" data-recipe-row-delete>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= $r['id'] ?>">
          <button type="submit" class="btn-small btn-danger"
                  data-confirm="Delete recipe '<?= e($r['name']) ?>' and its ingredient list?">Delete</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$recipes): ?><tr><td colspan="6" class="muted">No recipes match.</td></tr><?php endif; ?>
</table>
<?php
page_footer();
