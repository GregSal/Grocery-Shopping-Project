<?php
declare(strict_types=1);

$db = $GLOBALS['template_editor_db'] ?? account_db();
$sortColumns = [
    'recipe' => 'r.name',
    'meal_time' => 'mt.name',
    'complexity' => 'mc.name',
    'season' => 's.name',
    'tags' => 'recipe_tag_names.tag_names',
];
$sorts = [];
$seenSorts = [];
$requestedSort = $_GET['sort'] ?? null;
if (is_string($requestedSort)) {
    foreach (explode(',', $requestedSort) as $sortToken) {
        $parts = explode(':', $sortToken, 2);
        $column = $parts[0];
        $direction = $parts[1] ?? ($_GET['direction'] ?? 'asc');
        if (
            array_key_exists($column, $sortColumns)
            && is_string($direction)
            && in_array(strtolower($direction), ['asc', 'desc'], true)
            && !isset($seenSorts[$column])
        ) {
            $seenSorts[$column] = true;
            $sorts[] = ['column' => $column, 'direction' => strtolower($direction)];
        }
    }
}
if (!$sorts) {
    $sorts[] = ['column' => 'recipe', 'direction' => 'asc'];
}
$sortQuery = implode(',', array_map(
    static fn(array $sort): string => $sort['column'] . ':' . $sort['direction'],
    $sorts
));
$filterParams = array_filter([
    'tag' => $_GET['tag'] ?? null,
    'season' => $_GET['season'] ?? null,
    'meal_time' => $_GET['meal_time'] ?? null,
    'complexity' => $_GET['complexity'] ?? null,
    'cook' => $_GET['cook'] ?? null,
    'q' => $_GET['q'] ?? null,
    'inactive' => $_GET['inactive'] ?? null,
    'sort' => $sortQuery,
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
$complexities = db_all($db, 'SELECT * FROM meal_complexity ORDER BY sort_order, name');
$cooks     = db_all($db, 'SELECT * FROM people ORDER BY name');
$mealTimes = db_all($db, 'SELECT * FROM meal_times ORDER BY sort_order, name');
$supperMealTimeId = db_val($db, 'SELECT id FROM meal_times WHERE name = ?', ['Supper']);

$filterTag = ($_GET['tag'] ?? '') !== '' ? (int)$_GET['tag'] : null;
$filterSeason = ($_GET['season'] ?? '') !== '' ? (int)$_GET['season'] : null;
$filterMealTime = ($_GET['meal_time'] ?? '') !== '' ? (int)$_GET['meal_time'] : null;
$filterComplexity = ($_GET['complexity'] ?? '') !== '' ? (int)$_GET['complexity'] : null;
$filterCook = ($_GET['cook'] ?? '') !== '' ? (int)$_GET['cook'] : null;
$showInactive = ($_GET['inactive'] ?? '') === '1';
$search = trim($_GET['q'] ?? '');

$sql = 'SELECT r.*, s.name AS season_name, mt.name AS meal_time_name,
               mc.name AS complexity_name
        FROM recipes r
        LEFT JOIN seasons s ON s.id = r.season_id
        JOIN meal_times mt ON mt.id = r.meal_time_id
        LEFT JOIN meal_complexity mc ON mc.id = r.complexity_id
        LEFT JOIN (
            SELECT rt.recipe_id,
                   GROUP_CONCAT(t.name ORDER BY t.sort_order, t.name SEPARATOR \', \') AS tag_names
            FROM recipe_tags rt
            JOIN meal_tags t ON t.id = rt.tag_id
            GROUP BY rt.recipe_id
        ) recipe_tag_names ON recipe_tag_names.recipe_id = r.id
        WHERE 1=1';
$params = [];
if (!$showInactive)         { $sql .= ' AND r.active = 1'; }
if ($filterSeason !== null) { $sql .= ' AND r.season_id = ?'; $params[] = $filterSeason; }
if ($filterMealTime !== null) {
    $sql .= ' AND r.meal_time_id = ?';
    $params[] = $filterMealTime;
}
if ($filterComplexity !== null) {
    $sql .= ' AND r.complexity_id = ?';
    $params[] = $filterComplexity;
}
if ($filterCook !== null) {
    $sql .= ' AND EXISTS (SELECT 1 FROM recipe_cooks rc WHERE rc.recipe_id = r.id AND rc.person_id = ?)';
    $params[] = $filterCook;
}
if ($search !== '')         { $sql .= ' AND r.name LIKE ?'; $params[] = '%' . $search . '%'; }
if ($filterTag !== null) {
    $sql .= ' AND EXISTS (SELECT 1 FROM recipe_tags rt WHERE rt.recipe_id = r.id AND rt.tag_id = ?)';
    $params[] = $filterTag;
}
$orderClauses = [];
foreach ($sorts as $sort) {
    $orderClauses[] = $sortColumns[$sort['column']] . ' ' . strtoupper($sort['direction']);
}
$orderClauses[] = 'r.name ASC';
$sql .= ' ORDER BY ' . implode(', ', $orderClauses);
$recipes = db_all($db, $sql, $params);

$tagsByRecipe = [];
foreach (db_all($db,
    'SELECT rt.recipe_id, t.name FROM recipe_tags rt JOIN meal_tags t ON t.id = rt.tag_id
     ORDER BY t.sort_order, t.name') as $row) {
    $tagsByRecipe[(int)$row['recipe_id']][] = $row['name'];
}
$sortHeader = static function (string $column, string $label) use ($filterParams, $sorts): string {
    $nextSorts = $sorts;
    $selectedSort = ['column' => $column, 'direction' => 'asc'];
    foreach ($nextSorts as $index => $sort) {
        if ($sort['column'] === $column) {
            $selectedSort['direction'] = $sort['direction'] === 'asc' ? 'desc' : 'asc';
            unset($nextSorts[$index]);
            break;
        }
    }
    array_unshift($nextSorts, $selectedSort);
    $nextSorts = array_values($nextSorts);
    $nextSortQuery = implode(',', array_map(
        static fn(array $sort): string => $sort['column'] . ':' . $sort['direction'],
        $nextSorts
    ));
    $query = array_merge($filterParams, ['sort' => $nextSortQuery]);
    $indicator = '';
    foreach ($sorts as $index => $sort) {
        if ($sort['column'] === $column) {
            $indicator = ' <span class="small muted">(' . ($index + 1) . '&nbsp;'
                . ($sort['direction'] === 'desc' ? '&darr;' : '&uarr;') . ')</span>';
            break;
        }
    }
    return '<a href="' . e(url('recipes', $query)) . '">' . e($label) . $indicator . '</a>';
};
$sortAria = static fn(string $column): string => ($sorts[0]['column'] ?? '') === $column
    ? (($sorts[0]['direction'] ?? 'asc') === 'asc' ? 'ascending' : 'descending')
    : 'none';

page_header('Recipes', 'recipes');
?>
<div class="card">
  <form method="get" class="form-row" data-autosubmit>
    <input type="hidden" name="p" value="recipes">
    <input type="hidden" name="sort" value="<?= e($sortQuery) ?>">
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
      <label for="meal_time">Meal time</label>
      <select name="meal_time" id="meal_time">
        <option value="">All</option>
        <?php foreach ($mealTimes as $mealTime): ?>
          <option value="<?= $mealTime['id'] ?>" <?= $filterMealTime === (int)$mealTime['id'] ? 'selected' : '' ?>><?= e($mealTime['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="complexity">Meal Complexity</label>
      <select name="complexity" id="complexity">
        <option value="">All</option>
        <?php foreach ($complexities as $complexity): ?>
          <option value="<?= $complexity['id'] ?>" <?= $filterComplexity === (int)$complexity['id'] ? 'selected' : '' ?>><?= e($complexity['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="cook">Cook</label>
      <select name="cook" id="cook">
        <option value="">All</option>
        <?php foreach ($cooks as $cook): ?>
          <option value="<?= $cook['id'] ?>" <?= $filterCook === (int)$cook['id'] ? 'selected' : '' ?>><?= e($cook['name']) ?></option>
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
    <div>
      <button type="submit" class="btn-quiet">Filter</button>
      <a class="btn btn-quiet" href="<?= e(url('recipes', ['sort' => $sortQuery])) ?>">Clear filters</a>
    </div>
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

<div class="table-scroll" role="region" aria-label="Recipes" tabindex="0">
<table class="grid mobile-card-table">
  <tr class="mobile-sort-row">
    <th aria-sort="<?= e($sortAria('recipe')) ?>"><?= $sortHeader('recipe', 'Recipe') ?></th>
    <th aria-sort="<?= e($sortAria('meal_time')) ?>"><?= $sortHeader('meal_time', 'Meal time') ?></th>
    <th aria-sort="<?= e($sortAria('complexity')) ?>"><?= $sortHeader('complexity', 'Meal complexity') ?></th>
    <th aria-sort="<?= e($sortAria('season')) ?>"><?= $sortHeader('season', 'Season') ?></th>
    <th aria-sort="<?= e($sortAria('tags')) ?>"><?= $sortHeader('tags', 'Tags') ?></th>
    <th></th>
  </tr>
  <?php foreach ($recipes as $r): ?>
    <tr data-recipe-row-id="<?= (int)$r['id'] ?>">
      <td data-label="Recipe">
        <a href="<?= e(url('recipe', ['id' => $r['id']])) ?>"><?= e($r['name']) ?></a>
        <?= $r['active'] ? '' : ' <span class="muted small">(retired)</span>' ?>
        <?= $r['lunch_leftovers'] ? ' <span class="tag-chip">leftovers→lunch</span>' : '' ?>
      </td>
      <td data-label="Meal time"><?= e($r['meal_time_name']) ?></td>
      <td data-label="Meal complexity"><?= e($r['complexity_name'] ?? '—') ?></td>
      <td data-label="Season"><?= e($r['season_name'] ?? '—') ?></td>
      <td data-label="Tags">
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
</div>
<?php
page_footer();
