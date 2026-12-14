<?php
declare(strict_types=1);

require __DIR__ . '/../menu_lib.php';

$db = account_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    if ($action === 'settings') {
        $enabledIds = array_map('intval', (array)($_POST['meal_times'] ?? []));
        foreach (db_all($db, 'SELECT id FROM meal_times') as $mt) {
            db_exec($db, 'UPDATE meal_times SET enabled = ? WHERE id = ?',
                [in_array((int)$mt['id'], $enabledIds, true) ? 1 : 0, (int)$mt['id']]);
        }
        $anchor = trim($_POST['anchor'] ?? '');
        db_exec($db,
            "INSERT INTO settings (setting_key, setting_value) VALUES ('rotation_anchor_date', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [$anchor !== '' ? $anchor : null]);
        flash('ok', 'Menu settings saved.');
        redirect('menu', ['week' => (int)($_POST['week'] ?? 1)]);
    }

    if ($action === 'save_week') {
        $week = (int)($_POST['week'] ?? 1);
        foreach ((array)($_POST['slot'] ?? []) as $dow => $byMeal) {
            foreach ((array)$byMeal as $mealTimeId => $value) {
                $dow = (int)$dow;
                $mealTimeId = (int)$mealTimeId;
                $recipeId = null;
                $leftoverId = null;
                if (preg_match('/^r(\d+)$/', (string)$value, $m)) {
                    $recipeId = (int)$m[1];
                } elseif (preg_match('/^l(\d+)$/', (string)$value, $m)) {
                    $leftoverId = (int)$m[1];
                }

                if ($recipeId !== null) {
                    db_exec($db,
                        'INSERT INTO menu_slots (week_no, day_of_week, meal_time_id, recipe_id)
                         VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE recipe_id = VALUES(recipe_id)',
                        [$week, $dow, $mealTimeId, $recipeId]);
                } else {
                    db_exec($db,
                        'DELETE FROM menu_slots WHERE week_no = ? AND day_of_week = ? AND meal_time_id = ?',
                        [$week, $dow, $mealTimeId]);
                }

                if ($leftoverId !== null) {
                    db_exec($db,
                        'INSERT INTO menu_leftovers (week_no, day_of_week, meal_time_id, source_recipe_id)
                         VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE source_recipe_id = VALUES(source_recipe_id)',
                        [$week, $dow, $mealTimeId, $leftoverId]);
                } else {
                    db_exec($db,
                        'DELETE FROM menu_leftovers WHERE week_no = ? AND day_of_week = ? AND meal_time_id = ?',
                        [$week, $dow, $mealTimeId]);
                }
            }
        }
        flash('ok', 'Week ' . $week . ' saved.');
        redirect('menu', ['week' => $week]);
    }

    if ($action === 'toggle_skip') {
        $date = $_POST['date'] ?? '';
        $mealTimeId = (int)($_POST['meal_time_id'] ?? 0);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && $mealTimeId > 0) {
            $removed = db_exec($db,
                'DELETE FROM menu_skips WHERE skip_date = ? AND meal_time_id = ?', [$date, $mealTimeId]);
            if ($removed === 0) {
                db_exec($db,
                    'INSERT INTO menu_skips (skip_date, meal_time_id) VALUES (?, ?)', [$date, $mealTimeId]);
            }
        }
        redirect('menu', ['week' => (int)($_POST['week'] ?? 1)]);
    }
}

$allMealTimes = db_all($db, 'SELECT * FROM meal_times ORDER BY sort_order, name');
$mealTimes    = array_values(array_filter($allMealTimes, fn($mt) => (int)$mt['enabled'] === 1));
$recipes      = db_all($db, 'SELECT id, name, meal_time_id, lunch_leftovers FROM recipes WHERE active = 1 ORDER BY name');
$mealTypeById = [];
foreach ($allMealTimes as $mt) {
    $mealTypeById[(int)$mt['id']] = strtolower((string)$mt['name']);
}
$plannedRecipeIds = array_fill_keys(array_map('intval', array_column(
    db_all($db, 'SELECT DISTINCT recipe_id FROM menu_slots WHERE week_no BETWEEN 1 AND ?', [ROTATION_WEEKS]),
    'recipe_id'
)), true);
$leftoverRecipes = array_values(array_filter(
    $recipes,
    fn($r) => (int)$r['lunch_leftovers'] === 1 && isset($plannedRecipeIds[(int)$r['id']])
));

$anchorRaw = db_val($db, "SELECT setting_value FROM settings WHERE setting_key = 'rotation_anchor_date'");
$today = new DateTimeImmutable('today');
$currentWeek = rotation_week_for($db, $today);
$week = (int)($_GET['week'] ?? $currentWeek);
$week = max(1, min(ROTATION_WEEKS, $week));

$slots = [];
foreach (db_all($db, 'SELECT * FROM menu_slots WHERE week_no = ?', [$week]) as $s) {
    $slots[$s['day_of_week'] . '-' . $s['meal_time_id']] = (int)$s['recipe_id'];
}
$leftovers = [];
foreach (db_all($db, 'SELECT * FROM menu_leftovers WHERE week_no = ?', [$week]) as $l) {
    $leftovers[$l['day_of_week'] . '-' . $l['meal_time_id']] =
        $l['source_recipe_id'] !== null ? (int)$l['source_recipe_id'] : 0;
}

$dayNames = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

// "This week" strip: today + 6 days with skip toggles.
$thisWeek = expand_menu($db, $today, 7);

page_header('Menu planning', 'menu');
?>
<div class="card">
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="settings">
    <input type="hidden" name="week" value="<?= $week ?>">
    <div>
      <label>Meals on the calendar</label>
      <?php foreach ($allMealTimes as $mt): ?>
        <label style="display:inline-block; font-weight: normal; margin-right: 0.8rem;">
          <input type="checkbox" name="meal_times[]" value="<?= $mt['id'] ?>" <?= $mt['enabled'] ? 'checked' : '' ?>>
          <?= e($mt['name']) ?>
        </label>
      <?php endforeach; ?>
    </div>
    <div>
      <label>Week 1 starts <span class="muted small">(any date in a "week 1" week)</span></label>
      <input type="date" name="anchor" value="<?= e((string)$anchorRaw) ?>">
    </div>
    <div><button type="submit" class="btn-quiet">Save settings</button></div>
  </form>
  <?php if (!$anchorRaw): ?>
    <p class="small muted">No anchor set — the current week is treated as week 1.</p>
  <?php endif; ?>
</div>

<div class="week-tabs">
  <?php for ($w = 1; $w <= ROTATION_WEEKS; $w++): ?>
    <a href="<?= e(url('menu', ['week' => $w])) ?>" class="<?= $w === $week ? 'active' : '' ?>">
      Week <?= $w ?><?= $w === $currentWeek ? ' • now' : '' ?>
    </a>
  <?php endfor; ?>
</div>

<form method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_week">
  <input type="hidden" name="week" value="<?= $week ?>">
  <div class="menu-grid">
    <table class="grid">
      <tr>
        <th>Day</th>
        <?php foreach ($mealTimes as $mt): ?><th><?= e($mt['name']) ?></th><?php endforeach; ?>
      </tr>
      <?php foreach ($dayNames as $dow => $dayName): ?>
        <tr>
          <th><?= e($dayName) ?></th>
          <?php foreach ($mealTimes as $mt): ?>
            <?php
              $key = $dow . '-' . $mt['id'];
              $sel = isset($slots[$key]) ? 'r' . $slots[$key]
                   : (isset($leftovers[$key]) ? 'l' . $leftovers[$key] : '');
              $mealType = strtolower((string)$mt['name']);
              $allowedMealTypes = match ($mealType) {
                  'breakfast', 'lunch', 'snack' => [$mealType],
                  'dinner', 'supper' => ['dinner', 'supper'],
                  default => null,
              };
              $slotRecipes = $allowedMealTypes === null
                  ? $recipes
                  : array_values(array_filter(
                      $recipes,
                      fn($r) => in_array($mealTypeById[(int)$r['meal_time_id']] ?? '', $allowedMealTypes, true)
                  ));
              $slotLeftoverRecipes = $allowedMealTypes === null || in_array($mealType, ['lunch', 'dinner', 'supper'], true)
                  ? $leftoverRecipes
                  : [];
            ?>
            <td>
              <select name="slot[<?= $dow ?>][<?= $mt['id'] ?>]">
                <option value="">—</option>
                <optgroup label="Recipes">
                  <?php foreach ($slotRecipes as $r): ?>
                    <option value="r<?= $r['id'] ?>" <?= $sel === 'r' . $r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                  <?php endforeach; ?>
                </optgroup>
                <?php if ($slotLeftoverRecipes): ?>
                  <optgroup label="Leftovers from…">
                    <?php foreach ($slotLeftoverRecipes as $r): ?>
                      <option value="l<?= $r['id'] ?>" <?= $sel === 'l' . $r['id'] ? 'selected' : '' ?>>↩ <?= e($r['name']) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                <?php endif; ?>
              </select>
            </td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <p><button type="submit">Save week <?= $week ?></button></p>
</form>

<div class="card">
  <h2>This week (<?= e($today->format('M j')) ?> – <?= e($today->modify('+6 days')->format('M j')) ?>)</h2>
  <p class="small muted">Skip meals you won't cook — skipped meals are left out of shopping suggestions.</p>
  <table class="grid">
    <tr><th>Date</th><th>Meal</th><th>Planned</th><th></th></tr>
    <?php foreach ($thisWeek as $entry): ?>
      <tr class="<?= $entry['skipped'] ? 'menu-cell-skip' : '' ?>">
        <td><?= e($entry['date']->format('D M j')) ?> <span class="muted small">wk<?= $entry['week_no'] ?></span></td>
        <td><?= e($entry['meal_time_name']) ?></td>
        <td>
          <?php if ($entry['is_leftover']): ?>
            ↩ Leftovers<?= $entry['leftover_of_name'] ? ' of ' . e($entry['leftover_of_name']) : '' ?>
          <?php else: ?>
            <?= e($entry['recipe_name'] ?? '—') ?>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($entry['is_leftover']): ?>
            <button type="button" class="btn-small btn-quiet" disabled title="Leftover meals are automatically skipped.">Skipped</button>
          <?php else: ?>
            <form method="post" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle_skip">
              <input type="hidden" name="week" value="<?= $week ?>">
              <input type="hidden" name="date" value="<?= e($entry['date']->format('Y-m-d')) ?>">
              <input type="hidden" name="meal_time_id" value="<?= $entry['meal_time_id'] ?>">
              <button type="submit" class="btn-small <?= $entry['skipped'] ? '' : 'btn-quiet' ?>">
                <?= $entry['skipped'] ? 'Unskip' : 'Skip' ?>
              </button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php
page_footer();
