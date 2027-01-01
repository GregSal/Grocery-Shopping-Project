<?php
declare(strict_types=1);

require __DIR__ . '/../menu_lib.php';

$db = account_db();
$isPreviewPage = ($_GET['p'] ?? 'list') === 'preview';
$pageId = $isPreviewPage ? 'preview' : 'list';
$showAll = ($_GET['show_all'] ?? '') === '1';
$showNeedIt = ($_GET['show_need_it'] ?? '1') === '1';
$showHaveIt = ($_GET['show_have_it'] ?? '1') === '1';
$today = new DateTimeImmutable('today');
$reviewLastDay = menu_rotation_end($today, rotation_week_for($db, $today));
[$reviewStart, $reviewEnd] = menu_review_default_range($today, $reviewLastDay);
$reviewDays = (int)$reviewStart->diff($reviewEnd)->format('%a') + 1;
$listParams = array_filter([
    'start' => $_GET['start'] ?? null,
    'days' => $_GET['days'] ?? null,
    'show_all' => $showAll ? '1' : null,
    'show_need_it' => $showNeedIt ? '1' : '0',
    'show_have_it' => $showHaveIt ? '1' : '0',
], static fn($value) => $value !== null);
$startRaw = $_GET['start'] ?? $reviewStart->format('Y-m-d');
$start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startRaw)
    ? new DateTimeImmutable($startRaw)
    : $reviewStart;
$daysRaw = $_GET['days'] ?? (string)$reviewDays;
$invalidDays = !is_string($daysRaw) || !ctype_digit($daysRaw) || (int)$daysRaw < 1 || (int)$daysRaw > 28;
$days = $invalidDays ? $reviewDays : (int)$daysRaw;
$end = $start->modify('+' . ($days - 1) . ' days');
$listDateRange = $start->format('M j, Y') . ' – ' . $end->format('M j, Y');

/** The newest list that isn't done, or null. */
function open_list(PDO $db): ?array
{
    return db_row($db, "SELECT * FROM shopping_lists WHERE status <> 'done' ORDER BY id DESC LIMIT 1");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    $list = open_list($db);

    if ($action === 'new_list') {
        $db->beginTransaction();
        try {
            if ($list !== null) {
                db_exec($db, "UPDATE shopping_lists SET status = 'done' WHERE id = ?",
                    [(int)$list['id']]);
            }
            db_exec($db, "INSERT INTO shopping_lists (name, status, created_at) VALUES (?, 'building', NOW())",
                ['List ' . date('M j')]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        flash('ok', $list === null
            ? 'New shopping list started.'
            : 'Current shopping list closed and a new list started.');
        redirect($pageId, $pageId === 'list' ? $listParams : []);
    }

    if ($list !== null) {
        $listId = (int)$list['id'];
        if ($action === 'unselect') {
            db_exec($db,
                "UPDATE shopping_list_items
                 SET state = 'suggested'
                 WHERE id = ? AND list_id = ? AND state IN ('needed', 'skipped', 'in_cart')",
                [(int)($_POST['line_id'] ?? 0), $listId]);
        } elseif ($action === 'accept' || $action === 'dismiss') {
            $itemId = (int)$_POST['item_id'];
            $recipeId = ($_POST['recipe_id'] ?? '') !== '' ? (int)$_POST['recipe_id'] : null;
            $source = in_array($_POST['source'] ?? '', ['menu', 'stocked', 'manual'], true) ? $_POST['source'] : 'menu';
            $item = db_row($db, 'SELECT default_qty, default_unit FROM items WHERE id = ?', [$itemId]);
            if ($item === null) {
                flash('error', 'Item not found.');
                redirect($pageId, $pageId === 'list' ? $listParams : []);
            }
            $qtyText = format_default_qty(
                $item['default_qty'] !== null ? (float)$item['default_qty'] : null,
                $item['default_unit']
            );
            $details = $_POST['details'] ?? '';
            if (!is_string($details) || mb_strlen($details, 'UTF-8') > 255) {
                flash('error', 'Details must be 255 characters or fewer.');
                redirect($pageId, $pageId === 'list' ? $listParams : []);
            }
            $details = trim($details);
            $existing = db_row($db,
                "SELECT id, state FROM shopping_list_items WHERE list_id = ? AND item_id = ?
                 ORDER BY CASE WHEN state IN ('needed', 'in_cart') THEN 0 ELSE 1 END, id LIMIT 1",
                [$listId, $itemId]);
            if ($existing === null) {
                db_exec($db,
                    'INSERT INTO shopping_list_items (list_id, item_id, qty_text, details, source, state, recipe_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $listId, $itemId, $qtyText === '' ? null : $qtyText,
                        $details === '' ? null : $details,
                        $source,
                        $action === 'accept' ? 'needed' : 'skipped',
                        $recipeId,
                    ]);
            } else {
                $state = $action === 'dismiss' ? 'skipped'
                    : ($existing['state'] === 'in_cart' ? 'in_cart' : 'needed');
                db_exec($db, 'UPDATE shopping_list_items SET details = ?, state = ? WHERE id = ? AND list_id = ?',
                    [$details === '' ? null : $details, $state, (int)$existing['id'], $listId]);
            }
        } elseif ($action === 'add_manual') {
            $name = trim($_POST['item'] ?? '');
            if ($name !== '') {
                $details = $_POST['details'] ?? '';
                if (!is_string($details) || mb_strlen($details, 'UTF-8') > 255) {
                    flash('error', 'Details must be 255 characters or fewer.');
                    redirect($pageId, $pageId === 'list' ? $listParams : []);
                }
                $details = trim($details);
                $itemId = db_val($db, 'SELECT id FROM items WHERE name = ?', [$name]);
                if ($itemId === null && isset($_POST['create_item'])) {
                    db_exec($db, 'INSERT INTO items (name, active) VALUES (?, 1)', [$name]);
                    $itemId = (int)$db->lastInsertId();
                }
                db_exec($db,
                    "INSERT INTO shopping_list_items (list_id, item_id, name_text, details, source, state)
                     VALUES (?, ?, ?, ?, 'manual', 'needed')",
                    [
                        $listId,
                        $itemId !== null ? (int)$itemId : null,
                        $itemId === null ? $name : null,
                        $details === '' ? null : $details,
                    ]);
                flash('ok', 'Added to the list.');
            }
        } elseif ($action === 'remove_line') {
            db_exec($db, 'DELETE FROM shopping_list_items WHERE id = ? AND list_id = ?',
                [(int)$_POST['line_id'], $listId]);
        } elseif ($action === 'remove_all_lines') {
            db_exec($db, "DELETE FROM shopping_list_items WHERE list_id = ? AND state IN ('needed', 'in_cart')",
                [$listId]);
            flash('ok', 'All items removed from the list.');
        } elseif ($action === 'reset_selections') {
            $recipeIds = [];
            foreach (expand_menu($db, $start, $days) as $entry) {
                if (!$entry['skipped'] && !$entry['is_leftover'] && $entry['recipe_id'] !== null) {
                    $recipeIds[(int)$entry['recipe_id']] = true;
                }
            }

            $db->beginTransaction();
            try {
                $menuItemClause = '';
                $deleteParams = [$listId];
                if ($recipeIds) {
                    $menuItemClause = ' AND sli.item_id NOT IN (
                        SELECT ri.item_id
                        FROM recipe_items ri
                        WHERE ri.recipe_id IN (' . implode(',', array_fill(0, count($recipeIds), '?')) . ')
                    )';
                    $deleteParams = array_merge(
                        $deleteParams,
                        array_map('intval', array_keys($recipeIds))
                    );
                }
                db_exec($db,
                    'DELETE sli
                     FROM shopping_list_items sli
                     LEFT JOIN items i ON i.id = sli.item_id
                     WHERE sli.list_id = ?
                       AND sli.item_id IS NOT NULL
                       AND (i.id IS NULL OR i.stocked = 0)' . $menuItemClause,
                    $deleteParams);
                db_exec($db,
                    'UPDATE shopping_list_items
                     SET state = ?, details = NULL
                     WHERE list_id = ? AND item_id IS NOT NULL',
                    ['suggested', $listId]);
                db_exec($db,
                    'DELETE FROM shopping_list_items
                     WHERE list_id = ? AND item_id IS NULL',
                    [$listId]);
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            flash('ok', 'Selections and item details reset.');
        } elseif ($action === 'save_details') {
            $details = $_POST['details'] ?? '';
            if (!is_string($details) || mb_strlen($details, 'UTF-8') > 255) {
                flash('error', 'Details must be 255 characters or fewer.');
            } elseif (db_val($db, "SELECT id FROM shopping_list_items WHERE id = ? AND list_id = ?
                                  AND state IN ('needed', 'in_cart')",
                [(int)($_POST['line_id'] ?? 0), $listId]) === null) {
                flash('error', 'Item not found on the open list.');
            } else {
                $details = trim($details);
                db_exec($db, "UPDATE shopping_list_items SET details = ? WHERE id = ? AND list_id = ?
                              AND state IN ('needed', 'in_cart')",
                    [$details === '' ? null : $details, (int)($_POST['line_id'] ?? 0), $listId]);
                flash('ok', 'Item details saved.');
            }
        } elseif ($action === 'set_stocked') {
            $itemId = (int)($_POST['item_id'] ?? 0);
            if (db_val($db, 'SELECT id FROM items WHERE id = ?', [$itemId]) === null) {
                flash('error', 'Item not found.');
            } else {
                $stocked = ($_POST['stocked'] ?? '0') === '1' ? 1 : 0;
                db_exec($db, 'UPDATE items SET stocked = ? WHERE id = ?', [$stocked, $itemId]);
                flash('ok', 'Keep-in-stock setting updated.');
            }
        } elseif ($action === 'unskip_line') {
            db_exec($db, "UPDATE shopping_list_items SET state = 'needed' WHERE id = ? AND list_id = ?",
                [(int)$_POST['line_id'], $listId]);
        } elseif ($action === 'finish_list') {
            db_exec($db, "UPDATE shopping_lists SET status = 'done' WHERE id = ?", [$listId]);
            flash('ok', 'Shopping list closed.');
        }
    }
    redirect($pageId, $pageId === 'list' ? $listParams : []);
}

$list = open_list($db);

// ---- Build menu suggestions: expand rotation, aggregate ingredients. ----
$suggestions = [];
$suggestionGroups = [];
if ($list !== null) {
    $entries = expand_menu($db, $start, $days);
    $recipeUses = []; // recipe_id => [meal dates...]
    foreach ($entries as $entry) {
        if ($entry['skipped'] || $entry['is_leftover'] || $entry['recipe_id'] === null) {
            continue;
        }
        $recipeUses[$entry['recipe_id']][] = $entry['date'];
    }

    $onList = [];
    foreach (db_all($db,
        "SELECT id, item_id, state, details FROM shopping_list_items
         WHERE list_id = ? AND item_id IS NOT NULL
         ORDER BY CASE WHEN state IN ('needed', 'in_cart') THEN 0 ELSE 1 END, id",
        [(int)$list['id']]) as $row) {
        $onList[(int)$row['item_id']] ??= $row;
    }

    if ($recipeUses) {
        $recipeIds = array_keys($recipeUses);
        $ph = rtrim(str_repeat('?,', count($recipeIds)), ',');
        $lines = db_all($db,
            "SELECT ri.item_id, ri.details, ri.recipe_id,
                    i.name AS item_name, i.keeps_for, r.name AS recipe_name
             FROM recipe_items ri
             JOIN items i ON i.id = ri.item_id
             JOIN recipes r ON r.id = ri.recipe_id
             WHERE ri.recipe_id IN ($ph)", $recipeIds);

        $today = new DateTimeImmutable('today');
        foreach ($lines as $line) {
            $itemId = (int)$line['item_id'];
            $keepsFor = $line['keeps_for'] !== null ? (int)$line['keeps_for'] : null;
            $eligibleDates = array_filter($recipeUses[(int)$line['recipe_id']],
                static fn(DateTimeImmutable $date): bool => menu_date_within_keep_window($date, $today, $keepsFor));
            if (!$eligibleDates) {
                continue;
            }
            $recipeUsesForItem = array_values(array_unique(array_map(
                static fn(DateTimeImmutable $date): string => $date->format('l'), $eligibleDates
            )));
            if (!isset($suggestions[$itemId])) {
                $suggestions[$itemId] = [
                    'item_id'   => $itemId,
                    'item_name' => $line['item_name'],
                    'recipe_details' => [],
                    'recipes'   => [],
                    'recipe_id' => (int)$line['recipe_id'],
                    'source'    => 'menu',
                ];
            }
            $s = &$suggestions[$itemId];
            if ($line['details'] !== null && $line['details'] !== '') {
                for ($use = 0; $use < count($recipeUsesForItem); $use++) {
                    $s['recipe_details'][] = $line['details'];
                }
            }
            foreach ($recipeUsesForItem as $dayName) {
                $s['recipes'][$line['recipe_name'] . ' [' . $dayName . ']'] = true;
            }
            unset($s);
        }
        foreach ($suggestions as &$s) {
            $s['recipe_details'] = implode('; ', $s['recipe_details']);
        }
        unset($s);
    }

    // ---- Keep-in-stock staples, or the full item catalog. ----
    foreach (db_all($db,
        'SELECT id, name, default_qty, default_unit, details, stocked FROM items'
        . ($showAll ? '' : " WHERE (stocked = 1 AND active = 1)
            OR EXISTS (SELECT 1 FROM shopping_list_items sli
                       WHERE sli.item_id = items.id AND sli.list_id = ?)")
        . ' ORDER BY name', $showAll ? [] : [(int)$list['id']]) as $row) {
        $itemId = (int)$row['id'];
        if (!isset($suggestions[$itemId])) {
            $suggestions[$itemId] = [
                'item_id'   => $itemId,
                'item_name' => $row['name'],
                'qty'      => format_default_qty($row['default_qty'] !== null ? (float)$row['default_qty'] : null,
                    $row['default_unit']),
                'recipe_details' => '',
                'item_details' => $row['details'],
                'recipes'  => [],
                'recipe_id' => null,
                'source'   => $row['stocked'] ? 'stocked' : 'manual',
            ];
        }
        if ($row['stocked']) {
            $suggestions[$itemId]['recipes']['Keep In stock'] = true;
        }
    }

    if ($suggestions) {
        $itemIds = array_keys($suggestions);
        $ph = rtrim(str_repeat('?,', count($itemIds)), ',');
        foreach (db_all($db,
            "SELECT i.id, i.stocked, i.default_qty, i.default_unit, i.details,
                    c.id AS category_id, c.name AS category_name
             FROM items i LEFT JOIN categories c ON c.id = i.category_id
             WHERE i.id IN ($ph)
             ORDER BY c.sort_order IS NULL, c.sort_order, c.name, i.name", $itemIds) as $row) {
            $suggestion = $suggestions[(int)$row['id']];
            $suggestion['qty'] = format_default_qty(
                $row['default_qty'] !== null ? (float)$row['default_qty'] : null,
                $row['default_unit']
            );
            $suggestion['item_details'] = $row['details'];
            $line = $onList[(int)$row['id']] ?? null;
            $state = match ($line['state'] ?? null) {
                'needed', 'in_cart' => 'needed',
                'skipped' => 'have-it',
                default => 'unselected',
            };
            if (!$showAll && (($state === 'needed' && !$showNeedIt) || ($state === 'have-it' && !$showHaveIt))) {
                continue;
            }
            $categoryId = $row['category_id'] ?? 'uncategorized';
            if (!isset($suggestionGroups[$categoryId])) {
                $suggestionGroups[$categoryId] = [
                    'name' => $row['category_name'] ?? 'Uncategorized',
                    'items' => [],
                ];
            }
            $suggestion['stocked'] = (bool)$row['stocked'];
            $suggestion['state'] = $state;
            $suggestion['list_line'] = $line;
            $suggestion['details_value'] = $line !== null && $line['details'] !== null
                ? (string)$line['details']
                : implode('; ', array_filter(
                    [$suggestion['item_details'], $suggestion['recipe_details']],
                    static fn($details) => is_string($details) && trim($details) !== ''
                ));
            $suggestionGroups[$categoryId]['items'][] = $suggestion;
        }
    }
}

$listLines = $list === null ? [] : db_all($db,
    'SELECT sli.*, i.name AS item_name, i.keeps_for, r.name AS recipe_name
     FROM shopping_list_items sli
     LEFT JOIN items i ON i.id = sli.item_id
     LEFT JOIN recipes r ON r.id = sli.recipe_id
     WHERE sli.list_id = ?
     ORDER BY COALESCE(i.name, sli.name_text)', [(int)$list['id']]);
$needed  = array_values(array_filter($listLines, fn($l) => in_array($l['state'], ['needed', 'in_cart'], true)));
$skipped = array_values(array_filter($listLines, fn($l) => $l['state'] === 'skipped'));

$itemNames = db_all($db, 'SELECT name FROM items WHERE active = 1 ORDER BY name');

page_header($isPreviewPage ? 'List preview' : 'Shopping list', $pageId);

if ($list === null): ?>
  <div class="card">
    <?php if ($isPreviewPage): ?>
      <p>No open shopping list. Start one from the List page.</p>
      <a class="btn" href="<?= e(url('list')) ?>">Go to List</a>
    <?php else: ?>
      <p>No open shopping list.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="new_list">
      <button type="submit">Start a new list</button>
    </form>
    <?php endif; ?>
  </div>
<?php else: ?>

<?php if (!$isPreviewPage): ?>
<div class="card">
  <h2>Suggestions</h2>
  <?php if ($invalidDays): ?>
    <p class="flash flash-error" role="alert">Days must be a whole number from 1 to 28.</p>
  <?php endif; ?>
  <div class="form-row">
    <form method="get" class="form-row" data-autosubmit>
      <input type="hidden" name="p" value="list">
      <div>
        <label for="start">From</label>
        <input type="date" id="start" name="start" value="<?= e($start->format('Y-m-d')) ?>">
      </div>
      <div>
        <label for="days">Days</label>
        <input type="number" name="days" id="days" value="<?= $days ?>" min="1" max="28" step="1"
               list="day-options" required>
        <datalist id="day-options">
          <?php foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 12, 14] as $d): ?>
            <option value="<?= $d ?>">
          <?php endforeach; ?>
        </datalist>
      </div>
      <fieldset class="suggestion-show">
        <legend>Show</legend>
        <label><input type="checkbox" name="show_all" value="1" <?= $showAll ? 'checked' : '' ?>> Show all items</label>
        <input type="hidden" name="show_need_it" value="0">
        <label><input type="checkbox" name="show_need_it" value="1" <?= $showNeedIt ? 'checked' : '' ?>> Show Need It</label>
        <input type="hidden" name="show_have_it" value="0">
        <label><input type="checkbox" name="show_have_it" value="1" <?= $showHaveIt ? 'checked' : '' ?>> Show Have It</label>
      </fieldset>
    </form>
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reset_selections">
      <button type="submit" class="btn-quiet"
              data-confirm="Clear all Have It and Need It selections and restore original item details?">Reset</button>
    </form>
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="new_list">
      <button type="submit" class="btn-quiet"
              data-confirm="Close the current list and start a new empty list?">New List</button>
    </form>
  </div>
  <p class="small muted">The menu and keep-in-stock staples only <em>suggest</em> — nothing is added until you choose.
     Editing details marks an item as needed. Use Show to hide needed items or items you already have.
     Show all items overrides the other Show choices and includes the full catalog.</p>

  <?php if (!$suggestionGroups): ?>
    <p class="muted">No suggestions match the Show choices for this period.</p>
  <?php else: ?>
    <div class="suggestion-column-heading"><span>Keep In Stock</span></div>
  <?php endif; ?>

  <?php foreach ($suggestionGroups as $groupId => $group): ?>
    <details class="suggestion-group" data-suggestion-group="<?= e((string)$groupId) ?>" open>
    <summary><h3><?= e($group['name']) ?></h3> <span class="small muted">(<?= count($group['items']) ?>)</span></summary>
    <?php foreach ($group['items'] as $s): ?>
    <div class="suggestion suggestion-<?= e($s['state']) ?><?= !$s['stocked'] ? ' suggestion-not-stocked' : '' ?>"
         data-suggestion-item-id="<?= (int)$s['item_id'] ?>">
      <form method="post" class="suggestion-main" data-suggestion>
        <?= csrf_field() ?>
        <input type="hidden" name="item_id" value="<?= $s['item_id'] ?>">
        <input type="hidden" name="recipe_id" value="<?= $s['recipe_id'] ?? '' ?>">
        <input type="hidden" name="source" value="<?= e($s['source']) ?>">
        <div class="what">
          <strong><?= e($s['item_name']) ?></strong>
          <?php if ($s['qty'] !== ''): ?> — <?= e($s['qty']) ?><?php endif; ?>
          <?php if ($s['state'] === 'needed'): ?>
            <button type="submit" name="action" value="unselect" class="tag-chip tag-chip-action"
                    aria-label="Undo Needed selection for <?= e($s['item_name']) ?>">
              Needed
            </button>
            <input type="hidden" name="line_id" value="<?= (int)$s['list_line']['id'] ?>">
          <?php elseif ($s['state'] === 'have-it'): ?>
            <button type="submit" name="action" value="unselect" class="tag-chip tag-chip-action"
                    aria-label="Undo Have It selection for <?= e($s['item_name']) ?>">
              Have It
            </button>
            <input type="hidden" name="line_id" value="<?= (int)$s['list_line']['id'] ?>">
          <?php else: ?>
            <span class="tag-chip">Unselected</span>
          <?php endif; ?>
          <?php if (!$s['stocked']): ?><span class="suggestion-not-stocked-label">Not kept in stock</span><?php endif; ?>
          <?php if ($s['recipes']): ?>
            <div class="from">for <?= e(implode(', ', array_keys($s['recipes']))) ?></div>
          <?php endif; ?>
        </div>
        <input type="text" name="details" class="suggestion-details" size="25" maxlength="255"
               value="<?= e($s['details_value']) ?>"
               aria-label="Details for <?= e($s['item_name']) ?>" placeholder="Amount, brand, or specifics">
        <button type="submit" name="action" value="accept" class="btn-small" data-need-it>Need it</button>
        <button type="submit" name="action" value="dismiss" class="btn-small btn-quiet">Have it</button>
      </form>
      <form method="post" class="suggestion-stocked" data-autosubmit>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="set_stocked">
        <input type="hidden" name="item_id" value="<?= $s['item_id'] ?>">
        <input type="hidden" name="stocked" value="0">
        <label>
          <input type="checkbox" name="stocked" value="1" aria-label="Keep <?= e($s['item_name']) ?> in stock"
                 <?= $s['stocked'] ? 'checked' : '' ?>>
          <span class="suggestion-stocked-label">Stock</span>
        </label>
      </form>
    </div>
    <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
</div>

<div class="card">
  <h2>Add item</h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_manual">
    <div>
      <label>Item</label>
      <input type="text" name="item" list="item-names" required placeholder="Start typing…">
      <datalist id="item-names">
        <?php foreach ($itemNames as $n): ?><option value="<?= e($n['name']) ?>"><?php endforeach; ?>
      </datalist>
    </div>
    <div>
      <label>Details</label>
      <input type="text" name="details" maxlength="255" placeholder="Amount, brand, or specifics" style="max-width: 16rem;">
    </div>
    <div>
      <label style="font-weight: normal;"><input type="checkbox" name="create_item" checked> save as new item if unknown</label>
    </div>
    <div><button type="submit">Add</button></div>
  </form>
</div>
<?php endif; ?>

<?php if ($isPreviewPage): ?>
<div class="card">
  <h2>
    Review List
    <span class="heading-meta"><?= e($listDateRange) ?> — <?= count($needed) ?> item<?= count($needed) === 1 ? '' : 's' ?></span>
  </h2>
  <div class="table-scroll" role="region" aria-label="Review List" tabindex="0">
  <table class="grid review-list-table">
    <tr>
      <th>Item</th><th>Default Quantity</th><th>Details</th><th>Keeps for (days)</th><th>Source</th>
      <th>
        <form method="post" class="inline-form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="remove_all_lines">
          <button type="submit" class="btn-small btn-danger"
                  data-confirm="Remove all needed items from this list?">Remove all</button>
        </form>
      </th>
    </tr>
    <?php foreach ($needed as $line): ?>
      <tr data-list-line-id="<?= (int)$line['id'] ?>">
        <td><span class="review-label">Item: </span><?= e($line['item_name'] ?? $line['name_text']) ?><?= $line['state'] === 'in_cart' ? ' <span class="tag-chip">in cart</span>' : '' ?></td>
        <td><span class="review-label">Default quantity: </span><?= e($line['qty_text'] ?? '') ?></td>
        <td>
          <span class="review-label">Details:</span>
          <form method="post" class="form-row" data-list-line-details data-autosubmit>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_details">
            <input type="hidden" name="line_id" value="<?= $line['id'] ?>">
            <input type="text" name="details" maxlength="255" value="<?= e($line['details']) ?>"
                   aria-label="Details for <?= e($line['item_name'] ?? $line['name_text']) ?>" placeholder="Amount, brand, or specifics">
          </form>
        </td>
        <td><span class="review-label">Keeps for (days): </span><?= e($line['keeps_for'] !== null ? (string)$line['keeps_for'] : '') ?></td>
        <td class="small muted"><span class="review-label">Source: </span><?php
          if ($line['source'] === 'menu') {
              echo 'menu' . ($line['recipe_name'] ? ': ' . e($line['recipe_name']) : '');
          } else {
              echo $line['source'] === 'stocked' ? 'stocked' : 'manual';
          }
        ?></td>
        <td>
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="remove_line">
            <input type="hidden" name="line_id" value="<?= $line['id'] ?>">
            <button type="submit" class="btn-small btn-danger"
                    aria-label="Remove <?= e($line['item_name'] ?? $line['name_text']) ?> from list">Remove</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$needed): ?><tr><td colspan="6" class="muted">Nothing on the list yet.</td></tr><?php endif; ?>
  </table>
  </div>

  <?php if ($skipped): ?>
    <details style="margin-top: 0.75rem;">
      <summary class="muted small"><?= count($skipped) ?> suggestion<?= count($skipped) === 1 ? '' : 's' ?> marked “have it at home”</summary>
      <table class="grid" style="margin-top: 0.5rem;">
        <?php foreach ($skipped as $line): ?>
          <tr>
            <td><?= e($line['item_name'] ?? $line['name_text']) ?></td>
            <td>
              <form method="post" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="unskip_line">
                <input type="hidden" name="line_id" value="<?= $line['id'] ?>">
                <button type="submit" class="btn-small btn-quiet">Need it after all</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
    </details>
  <?php endif; ?>

  <p class="actions" style="margin-top: 1rem;">
    <a class="btn" href="<?= e(url('shop')) ?>">🛒 Go shopping with this list</a>
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="finish_list">
      <button type="submit" class="btn-quiet" data-confirm="Close this list? A new empty list can be started afterwards.">Close list</button>
    </form>
  </p>
</div>
<?php else: ?>
<p class="actions">
  <a class="btn" href="<?= e(url('preview')) ?>">Review list (<?= count($needed) ?> item<?= count($needed) === 1 ? '' : 's' ?>)</a>
</p>
<?php endif; ?>
<?php endif;
page_footer();
