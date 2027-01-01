<?php
declare(strict_types=1);

require __DIR__ . '/../menu_lib.php';

$db = $GLOBALS['template_editor_db'] ?? account_db();
$templateMode = isset($GLOBALS['template_editor_db']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    $reviewPostParams = array_intersect_key($_POST, array_flip(['review_start', 'review_end']));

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
        redirect('menu', [
            'week' => (int)($_POST['week'] ?? 1),
            'weeks' => (array)($_POST['weeks'] ?? []),
        ] + $reviewPostParams);
    }

    if ($action === 'save_weeks') {
        $weeks = array_values(array_unique(array_map('intval', (array)($_POST['weeks'] ?? []))));
        if (!$weeks || array_diff($weeks, range(1, ROTATION_WEEKS))) {
            flash('error', 'Select valid weeks to save.');
            redirect('menu');
        }
        try {
            $db->beginTransaction();
            foreach ($weeks as $week) {
                foreach ((array)($_POST['slot'][$week] ?? []) as $dow => $byMeal) {
                    foreach ((array)$byMeal as $mealTimeId => $value) {
                        if (!is_string($value)) {
                            throw new RuntimeException('A menu slot selection is invalid.');
                        }
                        $dow = (int)$dow;
                        $mealTimeId = (int)$mealTimeId;
                        $recipeId = null;
                        $leftoverId = null;
                        if (str_starts_with($value, 'n:')) {
                            $recipeName = trim(substr($value, 2));
                            if ($recipeName === '' || mb_strlen($recipeName, 'UTF-8') > 100) {
                                throw new RuntimeException('Recipe names must be between 1 and 100 characters.');
                            }
                            if (db_val($db, 'SELECT id FROM meal_times WHERE id = ?', [$mealTimeId]) === null) {
                                throw new RuntimeException('Choose a valid meal time for the new recipe.');
                            }
                            $existingRecipe = db_row($db, 'SELECT id, meal_time_id FROM recipes WHERE name = ?', [$recipeName]);
                            if ($existingRecipe !== null) {
                                if ((int)$existingRecipe['meal_time_id'] !== $mealTimeId) {
                                    throw new RuntimeException('A recipe with that name already exists for a different meal time.');
                                }
                                $recipeId = (int)$existingRecipe['id'];
                            } else {
                                db_exec($db,
                                    'INSERT INTO recipes (name, meal_time_id, active) VALUES (?, ?, 1)',
                                    [$recipeName, $mealTimeId]);
                                $recipeId = (int)$db->lastInsertId();
                            }
                            $value = 'r' . $recipeId;
                        }
                        if (preg_match('/^r(\d+)$/', $value, $m)) {
                            $recipeId = (int)$m[1];
                        } elseif (preg_match('/^l(\d+)$/', $value, $m)) {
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
            }
            $db->commit();
        } catch (PDOException $ex) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            flash('error', str_contains($ex->getMessage(), 'Duplicate')
                ? 'A recipe with that name already exists.' : 'Database error: ' . $ex->getMessage());
            redirect('menu', ['week' => $weeks[0], 'weeks' => $weeks] + $reviewPostParams);
        } catch (RuntimeException $ex) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            flash('error', $ex->getMessage());
            redirect('menu', ['week' => $weeks[0], 'weeks' => $weeks] + $reviewPostParams);
        }
        flash('ok', 'Weeks ' . implode(', ', $weeks) . ' saved.');
        redirect('menu', ['week' => $weeks[0], 'weeks' => $weeks] + $reviewPostParams);
    }

    if ($action === 'toggle_skip') {
        if ($templateMode) {
            flash('error', 'Date-specific skips cannot be edited in the template.');
            redirect('menu');
        }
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
        redirect('menu', [
            'week' => (int)($_POST['week'] ?? 1),
            'weeks' => (array)($_POST['weeks'] ?? []),
        ] + $reviewPostParams);
    }
}

$allMealTimes = db_all($db, 'SELECT * FROM meal_times ORDER BY sort_order, name');
$mealTimes    = array_values(array_filter($allMealTimes, fn($mt) => (int)$mt['enabled'] === 1));
$showInactive = ($_GET['show_inactive'] ?? '') === '1';
$recipes      = db_all($db,
  'SELECT id, name, meal_time_id, lunch_leftovers, season_id, complexity_id
   FROM recipes' . ($showInactive ? '' : ' WHERE active = 1') . ' ORDER BY name');
$filterTags        = db_all($db, 'SELECT id, name FROM meal_tags ORDER BY sort_order, name');
$filterComplexity  = db_all($db, 'SELECT id, name FROM meal_complexity ORDER BY sort_order, name');
$filterCooks       = db_all($db, 'SELECT id, name FROM people ORDER BY name');
$filterSeasons     = db_all($db, 'SELECT id, name FROM seasons ORDER BY name');
$readFilterIds = static function (string $key, array $options): array {
    $values = $_GET[$key] ?? [];
    if (!is_array($values)) {
        return [];
    }

    $allowed = array_fill_keys(array_map('intval', array_column($options, 'id')), true);
    $selected = [];
    foreach ($values as $value) {
        if (is_string($value) && ctype_digit($value) && (int)$value > 0 && isset($allowed[(int)$value])) {
            $selected[(int)$value] = true;
        }
    }
    return array_map('intval', array_keys($selected));
};
$selectedTags        = $readFilterIds('filter_tags', $filterTags);
$selectedComplexity  = $readFilterIds('filter_complexities', $filterComplexity);
$selectedCooks       = $readFilterIds('filter_cooks', $filterCooks);
$selectedSeasons     = $readFilterIds('filter_seasons', $filterSeasons);
$tagsByRecipe = [];
foreach (db_all($db,
    'SELECT rt.recipe_id, rt.tag_id
     FROM recipe_tags rt JOIN recipes r ON r.id = rt.recipe_id
  ' . ($showInactive ? '' : 'WHERE r.active = 1')) as $row) {
    $tagsByRecipe[(int)$row['recipe_id']][] = (int)$row['tag_id'];
}
$cooksByRecipe = [];
foreach (db_all($db,
    'SELECT rc.recipe_id, rc.person_id
     FROM recipe_cooks rc JOIN recipes r ON r.id = rc.recipe_id
  ' . ($showInactive ? '' : 'WHERE r.active = 1')) as $row) {
    $cooksByRecipe[(int)$row['recipe_id']][] = (int)$row['person_id'];
}
$matchesSelected = static function (array $recipe) use (
    $selectedTags,
    $selectedComplexity,
    $selectedCooks,
    $selectedSeasons,
    $tagsByRecipe,
    $cooksByRecipe
): bool {
    if ($selectedTags && !array_intersect($selectedTags, $tagsByRecipe[(int)$recipe['id']] ?? [])) {
        return false;
    }
    if ($selectedComplexity
        && !in_array((int)($recipe['complexity_id'] ?? 0), $selectedComplexity, true)) {
        return false;
    }
    if ($selectedCooks && !array_intersect($selectedCooks, $cooksByRecipe[(int)$recipe['id']] ?? [])) {
        return false;
    }
    if ($selectedSeasons
        && !in_array((int)($recipe['season_id'] ?? 0), $selectedSeasons, true)) {
        return false;
    }
    return true;
};
$filteredRecipes = array_values(array_filter($recipes, $matchesSelected));
$filteredRecipeIds = array_fill_keys(array_map(
    'intval',
    array_column($filteredRecipes, 'id')
), true);
$mealTypeById = [];
foreach ($allMealTimes as $mt) {
    $mealTypeById[(int)$mt['id']] = strtolower((string)$mt['name']);
}
$plannedRecipeIds = array_fill_keys(array_map('intval', array_column(
    db_all($db, 'SELECT DISTINCT recipe_id FROM menu_slots WHERE week_no BETWEEN 1 AND ?', [ROTATION_WEEKS]),
    'recipe_id'
)), true);
$allLeftoverRecipes = array_values(array_filter(
    $recipes,
    fn($r) => (int)$r['lunch_leftovers'] === 1 && isset($plannedRecipeIds[(int)$r['id']])
));

$anchorRaw = db_val($db, "SELECT setting_value FROM settings WHERE setting_key = 'rotation_anchor_date'");
$today = new DateTimeImmutable('today');
$currentWeek = rotation_week_for($db, $today);
$reviewLastDay = menu_rotation_end($today, $currentWeek);
$reviewRange = menu_review_range($_GET['review_start'] ?? null, $_GET['review_end'] ?? null, $today, $reviewLastDay);
$reviewRangeError = (isset($_GET['review_start']) || isset($_GET['review_end'])) && $reviewRange === null;
if (!$templateMode && $reviewRange !== null && (int)($_SESSION['account_id'] ?? 0) > 0) {
    $_SESSION['menu_review_range'] = [
        'account_id' => (int)$_SESSION['account_id'],
        'start' => $reviewRange[0]->format('Y-m-d'),
        'end' => $reviewRange[1]->format('Y-m-d'),
    ];
}
[$reviewStart, $reviewEnd] = $reviewRange ?? ($templateMode
    ? [$today, min($today->modify('+6 days'), $reviewLastDay)]
    : menu_review_default_range($today, $reviewLastDay));
$reviewParams = $reviewRange === null && $templateMode ? [] : [
    'review_start' => $reviewStart->format('Y-m-d'),
    'review_end' => $reviewEnd->format('Y-m-d'),
];
$week = (int)($_GET['week'] ?? $currentWeek);
$week = max(1, min(ROTATION_WEEKS, $week));
$selectedWeeks = $readFilterIds('weeks', array_map(
    static fn($w) => ['id' => $w],
    range(1, ROTATION_WEEKS)
));
if (!$selectedWeeks) {
    $selectedWeeks = [$week];
}
$menuFilterParams = array_filter([
    'weeks' => $selectedWeeks,
    'filter_tags' => $selectedTags,
    'filter_complexities' => $selectedComplexity,
    'filter_cooks' => $selectedCooks,
    'filter_seasons' => $selectedSeasons,
], static fn($ids) => $ids !== []);
if ($showInactive) {
  $menuFilterParams['show_inactive'] = '1';
}
$menuFilterParams += $reviewParams;

$slots = [];
foreach (db_all($db, 'SELECT * FROM menu_slots WHERE week_no BETWEEN 1 AND ?', [ROTATION_WEEKS]) as $s) {
    $slots[$s['week_no'] . '-' . $s['day_of_week'] . '-' . $s['meal_time_id']] = (int)$s['recipe_id'];
}
$leftovers = [];
foreach (db_all($db, 'SELECT * FROM menu_leftovers WHERE week_no BETWEEN 1 AND ?', [ROTATION_WEEKS]) as $l) {
    $leftovers[$l['week_no'] . '-' . $l['day_of_week'] . '-' . $l['meal_time_id']] =
        $l['source_recipe_id'] !== null ? (int)$l['source_recipe_id'] : 0;
}

$dayNames = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

$reviewDays = (int)$reviewStart->diff($reviewEnd)->format('%a') + 1;
$reviewEntries = $templateMode ? [] : expand_menu($db, $reviewStart, $reviewDays);

page_header('Menu planning', 'menu');
?>
<div class="card">
  <form method="post" class="form-row" data-track-unsaved data-menu-selection>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="settings">
    <input type="hidden" name="week" value="<?= $week ?>">
    <?php foreach ($reviewParams as $name => $value): ?>
      <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
    <?php endforeach; ?>
    <?php foreach ($selectedWeeks as $w): ?>
      <input type="hidden" name="weeks[]" value="<?= $w ?>" data-menu-selected-week>
    <?php endforeach; ?>
    <div class="menu-settings-header">
      <h2>Menu settings</h2>
    </div>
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
    <div class="menu-settings-actions">
      <button type="submit" class="btn-quiet" data-unsaved-save>Save settings</button>
      <button type="button" data-menu-filter-open
              aria-haspopup="dialog" aria-controls="menu-filter-dialog">
        Filter recipes<?= ($selectedTags || $selectedComplexity || $selectedCooks || $selectedSeasons)
            ? ' (' . (count($selectedTags) + count($selectedComplexity) + count($selectedCooks) + count($selectedSeasons)) . ')'
            : '' ?>
      </button>
    </div>
  </form>
  <dialog id="menu-filter-dialog" class="menu-filter-dialog" aria-labelledby="menu-filter-title">
    <div class="menu-filter-header">
      <h2 id="menu-filter-title">Filter recipes</h2>
      <a class="btn btn-quiet" href="<?= e(url('menu', ['week' => $week] + $menuFilterParams)) ?>"
         data-menu-selection-link aria-label="Close filters">Close</a>
    </div>
    <form method="get" action="<?= e(url()) ?>" data-menu-selection>
      <input type="hidden" name="p" value="menu">
      <input type="hidden" name="week" value="<?= $week ?>">
      <?php foreach ($reviewParams as $name => $value): ?>
        <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
      <?php endforeach; ?>
      <?php foreach ($selectedWeeks as $w): ?>
        <input type="hidden" name="weeks[]" value="<?= $w ?>" data-menu-selected-week>
      <?php endforeach; ?>
      <?php
        $filterGroups = [
            ['Meal tags', 'filter_tags', $filterTags, $selectedTags],
            ['Meal complexity', 'filter_complexities', $filterComplexity, $selectedComplexity],
            ['Cooks', 'filter_cooks', $filterCooks, $selectedCooks],
            ['Seasons', 'filter_seasons', $filterSeasons, $selectedSeasons],
        ];
      ?>
      <div class="menu-filter-groups">
        <?php foreach ($filterGroups as [$groupLabel, $inputName, $options, $selectedIds]): ?>
          <fieldset class="menu-filter-group">
            <legend><?= e($groupLabel) ?></legend>
            <?php if ($options): ?>
              <div class="menu-filter-options">
                <?php foreach ($options as $option): ?>
                  <label>
                    <input type="checkbox" name="<?= e($inputName) ?>[]" value="<?= (int)$option['id'] ?>"
                        <?= in_array((int)$option['id'], $selectedIds, true) ? 'checked' : '' ?>>
                    <?= e($option['name']) ?>
                  </label>
                <?php endforeach; ?>
              </div>
            <?php else: ?>
              <p class="small muted">No options available.</p>
            <?php endif; ?>
          </fieldset>
        <?php endforeach; ?>
      </div>
      <label class="menu-filter-show-inactive">
        <input type="checkbox" name="show_inactive" value="1" <?= $showInactive ? 'checked' : '' ?>>
        Show inactive recipes
      </label>
      <div class="menu-filter-actions">
        <a class="btn btn-quiet" data-menu-selection-link
           href="<?= e(url('menu', ['week' => $week, 'weeks' => $selectedWeeks] + $reviewParams)) ?>">Clear</a>
        <button type="submit">Apply filters</button>
      </div>
    </form>
  </dialog>
  <?php if (!$anchorRaw): ?>
    <p class="small muted">No anchor set — the current week is treated as week 1.</p>
  <?php endif; ?>
</div>

<div class="week-tabs">
  <?php for ($w = 1; $w <= ROTATION_WEEKS; $w++): ?>
    <label class="<?= in_array($w, $selectedWeeks, true) ? 'active' : '' ?>">
      <input type="checkbox" value="<?= $w ?>" data-menu-week-toggle <?= in_array($w, $selectedWeeks, true) ? 'checked' : '' ?>>
      Week <?= $w ?><?= $w === $currentWeek ? ' • now' : '' ?>
    </label>
  <?php endfor; ?>
</div>
<p class="small muted" data-menu-no-weeks hidden>Select a week to show its menu.</p>

<?php $menuSlotFields = []; ?>
<form method="post" class="menu-week-desktop" data-menu-week data-track-unsaved>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_weeks">
  <?php foreach ($reviewParams as $name => $value): ?>
    <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
  <?php endforeach; ?>
  <?php foreach ($selectedWeeks as $w): ?>
    <input type="hidden" name="weeks[]" value="<?= $w ?>" data-menu-selected-week>
  <?php endforeach; ?>
  <div class="menu-grid">
    <table class="grid">
      <tr>
        <th rowspan="2" scope="col">Day</th>
        <?php foreach ($mealTimes as $mt): ?>
          <th scope="colgroup" data-menu-meal-heading colspan="<?= count($selectedWeeks) ?>"><?= e($mt['name']) ?></th>
        <?php endforeach; ?>
      </tr>
      <tr>
        <?php foreach ($mealTimes as $mt): ?>
          <?php for ($w = 1; $w <= ROTATION_WEEKS; $w++): ?>
            <th scope="col" data-menu-week-column="<?= $w ?>" <?= !in_array($w, $selectedWeeks, true) ? 'hidden' : '' ?>>Week <?= $w ?></th>
          <?php endfor; ?>
        <?php endforeach; ?>
      </tr>
      <?php foreach ($dayNames as $dow => $dayName): ?>
        <tr>
          <th><?= e($dayName) ?></th>
          <?php foreach ($mealTimes as $mt): ?>
            <?php for ($w = 1; $w <= ROTATION_WEEKS; $w++): ?>
            <?php
              $key = $w . '-' . $dow . '-' . $mt['id'];
              $sel = isset($slots[$key]) ? 'r' . $slots[$key]
                   : (isset($leftovers[$key]) ? 'l' . $leftovers[$key] : '');
              $mealType = strtolower((string)$mt['name']);
              $allowedMealTypes = match ($mealType) {
                  'breakfast', 'lunch', 'snack' => [$mealType],
                  'dinner', 'supper' => ['dinner', 'supper'],
                  default => null,
              };
              $allSlotRecipes = $allowedMealTypes === null
                  ? $recipes
                  : array_values(array_filter(
                      $recipes,
                      fn($r) => in_array($mealTypeById[(int)$r['meal_time_id']] ?? '', $allowedMealTypes, true)
                  ));
              $slotRecipes = array_values(array_filter(
                  $allSlotRecipes,
                  fn($r) => isset($filteredRecipeIds[(int)$r['id']])
              ));
              $allSlotLeftoverRecipes = $allowedMealTypes === null || in_array($mealType, ['lunch', 'dinner', 'supper'], true)
                  ? $allLeftoverRecipes
                  : [];
              $slotLeftoverRecipes = array_values(array_filter(
                  $allSlotLeftoverRecipes,
                  fn($r) => isset($filteredRecipeIds[(int)$r['id']])
              ));
              $currentRecipe = null;
              if (preg_match('/^r(\d+)$/', $sel, $selectedRecipeMatch)) {
                  foreach ($allSlotRecipes as $recipeOption) {
                      if ((int)$recipeOption['id'] === (int)$selectedRecipeMatch[1]
                          && !isset($filteredRecipeIds[(int)$recipeOption['id']])) {
                          $currentRecipe = $recipeOption;
                          break;
                      }
                  }
              }
              $currentLeftover = null;
              if (preg_match('/^l(\d+)$/', $sel, $selectedLeftoverMatch)) {
                  foreach ($allSlotLeftoverRecipes as $recipeOption) {
                      if ((int)$recipeOption['id'] === (int)$selectedLeftoverMatch[1]
                          && !isset($filteredRecipeIds[(int)$recipeOption['id']])) {
                          $currentLeftover = $recipeOption;
                          break;
                      }
                  }
              }
            ?>
            <td data-menu-week-column="<?= $w ?>" <?= !in_array($w, $selectedWeeks, true) ? 'hidden' : '' ?>>
              <?php ob_start(); ?>
              <select name="slot[<?= $w ?>][<?= $dow ?>][<?= $mt['id'] ?>]" data-menu-slot data-searchable-select
                      aria-label="<?= e('Week ' . $w . ' ' . $dayName . ' ' . $mt['name']) ?>">
                <option value="">—</option>
                <optgroup label="Recipes">
                  <?php if ($currentRecipe !== null): ?>
                    <option value="r<?= $currentRecipe['id'] ?>" selected>
                      <?= e($currentRecipe['name']) ?> (current; outside filters)
                    </option>
                  <?php endif; ?>
                  <?php foreach ($slotRecipes as $r): ?>
                    <option value="r<?= $r['id'] ?>" <?= $sel === 'r' . $r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                  <?php endforeach; ?>
                </optgroup>
                <?php if ($slotLeftoverRecipes || $currentLeftover !== null): ?>
                  <optgroup label="Leftovers from…">
                    <?php if ($currentLeftover !== null): ?>
                      <option value="l<?= $currentLeftover['id'] ?>" selected>
                        ↩ <?= e($currentLeftover['name']) ?> (current; outside filters)
                      </option>
                    <?php endif; ?>
                    <?php foreach ($slotLeftoverRecipes as $r): ?>
                      <option value="l<?= $r['id'] ?>" <?= $sel === 'l' . $r['id'] ? 'selected' : '' ?>>↩ <?= e($r['name']) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                <?php endif; ?>
              </select>
              <?php
                $menuSlotFields[$w][$dow][(int)$mt['id']] = ob_get_clean();
                echo $menuSlotFields[$w][$dow][(int)$mt['id']];
              ?>
            </td>
            <?php endfor; ?>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <p class="menu-week-actions">
    <button type="submit" data-unsaved-save>Save selected weeks</button>
  </p>
</form>

<form method="post" class="menu-week-mobile" data-menu-week data-track-unsaved>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_weeks">
  <?php foreach ($reviewParams as $name => $value): ?>
    <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
  <?php endforeach; ?>
  <?php foreach ($selectedWeeks as $w): ?>
    <input type="hidden" name="weeks[]" value="<?= $w ?>" data-menu-selected-week>
  <?php endforeach; ?>
  <?php foreach ($dayNames as $dow => $dayName): ?>
    <details class="menu-day" <?= $dow === 1 ? 'open' : '' ?>>
      <summary><?= e($dayName) ?></summary>
      <div class="menu-day-meals">
        <?php foreach ($mealTimes as $mt): ?>
          <fieldset class="menu-day-meal-group">
            <legend><?= e($mt['name']) ?></legend>
            <?php for ($w = 1; $w <= ROTATION_WEEKS; $w++): ?>
              <label data-menu-week-column="<?= $w ?>" <?= !in_array($w, $selectedWeeks, true) ? 'hidden' : '' ?>>
                Week <?= $w ?>
                <?= $menuSlotFields[$w][$dow][(int)$mt['id']] ?>
              </label>
            <?php endfor; ?>
          </fieldset>
        <?php endforeach; ?>
      </div>
    </details>
  <?php endforeach; ?>
  <p class="menu-week-actions">
    <button type="submit" data-unsaved-save>Save selected weeks</button>
  </p>
</form>

<?php if (!$templateMode): ?>
<div class="card">
  <h2>Menu review (<?= e($reviewStart->format('M j')) ?> – <?= e($reviewEnd->format('M j')) ?>)</h2>
  <?php if ($reviewRangeError): ?>
    <p class="flash flash-error" role="alert">Choose a valid date range from today through the end of week 4.</p>
  <?php endif; ?>
  <form method="get" action="<?= e(url()) ?>" class="form-row" data-menu-selection data-menu-review>
    <input type="hidden" name="p" value="menu">
    <input type="hidden" name="week" value="<?= $week ?>">
    <?php foreach ($menuFilterParams as $name => $values): ?>
      <?php if ($name === 'review_start' || $name === 'review_end') continue; ?>
      <?php foreach ((array)$values as $value): ?>
        <input type="hidden" name="<?= e($name) ?><?= is_array($values) ? '[]' : '' ?>" value="<?= e((string)$value) ?>"
            <?= $name === 'weeks' ? 'data-menu-selected-week' : '' ?>>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <div>
      <label for="review-start">Start date</label>
      <input id="review-start" type="date" name="review_start" value="<?= e($reviewStart->format('Y-m-d')) ?>"
             min="<?= e($today->format('Y-m-d')) ?>" max="<?= e($reviewLastDay->format('Y-m-d')) ?>" required>
    </div>
    <div>
      <label for="review-end">End date</label>
      <input id="review-end" type="date" name="review_end" value="<?= e($reviewEnd->format('Y-m-d')) ?>"
             min="<?= e($today->format('Y-m-d')) ?>" max="<?= e($reviewLastDay->format('Y-m-d')) ?>" required>
    </div>
    <div><button type="submit">Review dates</button></div>
    <p class="flash flash-error" role="alert" data-review-order-error hidden>Start date must be on or before end date.</p>
  </form>
  <p class="small muted">Skip meals you won't cook — skipped meals are left out of shopping suggestions.</p>
  <div class="table-scroll" role="region" aria-label="Menu review" tabindex="0">
  <table class="grid">
    <tr><th>Date</th><th>Meal</th><th>Planned</th><th></th></tr>
    <?php foreach ($reviewEntries as $entry): ?>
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
            <form method="post" class="inline-form" data-menu-selection>
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle_skip">
              <input type="hidden" name="week" value="<?= $week ?>">
              <?php foreach ($reviewParams as $name => $value): ?>
                <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
              <?php endforeach; ?>
              <?php foreach ($selectedWeeks as $w): ?>
                <input type="hidden" name="weeks[]" value="<?= $w ?>" data-menu-selected-week>
              <?php endforeach; ?>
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
</div>
<?php endif; ?>
<?php
page_footer();
