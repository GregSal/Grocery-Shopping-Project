<?php
declare(strict_types=1);

require __DIR__ . '/../menu_lib.php';

$db = account_db();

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
        if ($list === null) {
            db_exec($db, "INSERT INTO shopping_lists (name, status, created_at) VALUES (?, 'building', NOW())",
                ['List ' . date('M j')]);
            flash('ok', 'New shopping list started.');
        }
        redirect('list');
    }

    if ($list !== null) {
        $listId = (int)$list['id'];
        if ($action === 'accept' || $action === 'dismiss') {
            // A menu suggestion becomes a list line: needed or skipped.
            $itemId = (int)$_POST['item_id'];
            [$qty, $unit] = parse_qty($_POST['qty'] ?? '');
            $recipeId = ($_POST['recipe_id'] ?? '') !== '' ? (int)$_POST['recipe_id'] : null;
            $exists = db_val($db,
                'SELECT id FROM shopping_list_items WHERE list_id = ? AND item_id = ?', [$listId, $itemId]);
            if ($exists === null) {
                db_exec($db,
                    'INSERT INTO shopping_list_items (list_id, item_id, qty, unit, qty_text, source, state, recipe_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $listId, $itemId, $qty, $unit,
                        $qty === null ? (trim($_POST['qty'] ?? '') ?: null) : null,
                        'menu',
                        $action === 'accept' ? 'needed' : 'skipped',
                        $recipeId,
                    ]);
            }
        } elseif ($action === 'add_manual') {
            $name = trim($_POST['item'] ?? '');
            if ($name !== '') {
                $itemId = db_val($db, 'SELECT id FROM items WHERE name = ?', [$name]);
                if ($itemId === null && isset($_POST['create_item'])) {
                    db_exec($db, 'INSERT INTO items (name, active) VALUES (?, 1)', [$name]);
                    $itemId = (int)$db->lastInsertId();
                }
                [$qty, $unit] = parse_qty($_POST['qty'] ?? '');
                db_exec($db,
                    "INSERT INTO shopping_list_items (list_id, item_id, name_text, qty, unit, qty_text, source, state)
                     VALUES (?, ?, ?, ?, ?, ?, 'manual', 'needed')",
                    [
                        $listId,
                        $itemId !== null ? (int)$itemId : null,
                        $itemId === null ? $name : null,
                        $qty, $unit,
                        $qty === null ? (trim($_POST['qty'] ?? '') ?: null) : null,
                    ]);
                flash('ok', 'Added to the list.');
            }
        } elseif ($action === 'remove_line') {
            db_exec($db, 'DELETE FROM shopping_list_items WHERE id = ? AND list_id = ?',
                [(int)$_POST['line_id'], $listId]);
        } elseif ($action === 'unskip_line') {
            db_exec($db, "UPDATE shopping_list_items SET state = 'needed' WHERE id = ? AND list_id = ?",
                [(int)$_POST['line_id'], $listId]);
        } elseif ($action === 'finish_list') {
            db_exec($db, "UPDATE shopping_lists SET status = 'done' WHERE id = ?", [$listId]);
            flash('ok', 'Shopping list closed.');
        }
    }
    redirect('list', array_filter(['start' => $_GET['start'] ?? null, 'days' => $_GET['days'] ?? null]));
}

$list = open_list($db);

$startRaw = $_GET['start'] ?? '';
$start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startRaw)
    ? new DateTimeImmutable($startRaw)
    : new DateTimeImmutable('today');
$days = max(1, min(28, (int)($_GET['days'] ?? 7)));

// ---- Build menu suggestions: expand rotation, aggregate ingredients. ----
$suggestions = [];
if ($list !== null) {
    $entries = expand_menu($db, $start, $days);
    $recipeUses = []; // recipe_id => [dates...]
    foreach ($entries as $entry) {
        if ($entry['skipped'] || $entry['is_leftover'] || $entry['recipe_id'] === null) {
            continue;
        }
        $recipeUses[$entry['recipe_id']][] = $entry['date']->format('D M j') . ' ' . $entry['meal_time_name'];
    }

    $onList = [];
    foreach (db_all($db,
        'SELECT item_id FROM shopping_list_items WHERE list_id = ? AND item_id IS NOT NULL',
        [(int)$list['id']]) as $row) {
        $onList[(int)$row['item_id']] = true;
    }

    if ($recipeUses) {
        $recipeIds = array_keys($recipeUses);
        $ph = rtrim(str_repeat('?,', count($recipeIds)), ',');
        $lines = db_all($db,
            "SELECT ri.item_id, ri.qty, ri.unit, ri.qty_text, ri.recipe_id,
                    i.name AS item_name, r.name AS recipe_name
             FROM recipe_items ri
             JOIN items i ON i.id = ri.item_id
             JOIN recipes r ON r.id = ri.recipe_id
             WHERE ri.recipe_id IN ($ph)", $recipeIds);

        foreach ($lines as $line) {
            $itemId = (int)$line['item_id'];
            if (isset($onList[$itemId])) {
                continue; // already handled on this list
            }
            $timesUsed = count($recipeUses[(int)$line['recipe_id']]);
            if (!isset($suggestions[$itemId])) {
                $suggestions[$itemId] = [
                    'item_id'   => $itemId,
                    'item_name' => $line['item_name'],
                    'qty_by_unit' => [],   // unit => summed qty
                    'texts'     => [],     // unparseable quantity texts
                    'recipes'   => [],
                    'recipe_id' => (int)$line['recipe_id'],
                ];
            }
            $s = &$suggestions[$itemId];
            if ($line['qty'] !== null) {
                $unit = (string)$line['unit'];
                $s['qty_by_unit'][$unit] = ($s['qty_by_unit'][$unit] ?? 0.0) + (float)$line['qty'] * $timesUsed;
            } elseif ($line['qty_text'] !== null && $line['qty_text'] !== '') {
                $s['texts'][] = $line['qty_text'] . ($timesUsed > 1 ? ' ×' . $timesUsed : '');
            }
            $s['recipes'][$line['recipe_name']] = true;
            unset($s);
        }
        ksort($suggestions);
    }
}

/** Human-readable aggregated quantity for a suggestion. */
function suggestion_qty(array $s): string
{
    $parts = [];
    foreach ($s['qty_by_unit'] as $unit => $qty) {
        $parts[] = format_qty($qty, $unit !== '' ? $unit : null, null);
    }
    foreach ($s['texts'] as $t) {
        $parts[] = $t;
    }
    return implode(' + ', $parts);
}

$listLines = $list === null ? [] : db_all($db,
    'SELECT sli.*, i.name AS item_name, r.name AS recipe_name
     FROM shopping_list_items sli
     LEFT JOIN items i ON i.id = sli.item_id
     LEFT JOIN recipes r ON r.id = sli.recipe_id
     WHERE sli.list_id = ?
     ORDER BY COALESCE(i.name, sli.name_text)', [(int)$list['id']]);
$needed  = array_values(array_filter($listLines, fn($l) => in_array($l['state'], ['needed', 'in_cart'], true)));
$skipped = array_values(array_filter($listLines, fn($l) => $l['state'] === 'skipped'));

$itemNames = db_all($db, 'SELECT name FROM items WHERE active = 1 ORDER BY name');

page_header('Shopping list', 'list');

if ($list === null): ?>
  <div class="card">
    <p>No open shopping list.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="new_list">
      <button type="submit">Start a new list</button>
    </form>
  </div>
<?php else: ?>

<div class="card">
  <h2>Suggestions from the menu</h2>
  <form method="get" class="form-row" data-autosubmit>
    <input type="hidden" name="p" value="list">
    <div>
      <label for="start">From</label>
      <input type="date" id="start" name="start" value="<?= e($start->format('Y-m-d')) ?>">
    </div>
    <div>
      <label for="days">Days</label>
      <select name="days" id="days">
        <?php foreach ([3, 5, 7, 10, 14, 21, 28] as $d): ?>
          <option value="<?= $d ?>" <?= $d === $days ? 'selected' : '' ?>><?= $d ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>
  <p class="small muted">The menu only <em>suggests</em> — nothing is added until you choose.
     “Have it” hides the item for this list.</p>

  <?php if (!$suggestions): ?>
    <p class="muted">No new suggestions for this period<?= $list ? ' (items already on the list are not repeated)' : '' ?>.</p>
  <?php endif; ?>

  <?php foreach ($suggestions as $s): ?>
    <div class="suggestion">
      <div class="what">
        <strong><?= e($s['item_name']) ?></strong>
        <?php $q = suggestion_qty($s); if ($q !== ''): ?> — <?= e($q) ?><?php endif; ?>
        <div class="from">for <?= e(implode(', ', array_keys($s['recipes']))) ?></div>
      </div>
      <form method="post" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="accept">
        <input type="hidden" name="item_id" value="<?= $s['item_id'] ?>">
        <input type="hidden" name="recipe_id" value="<?= $s['recipe_id'] ?>">
        <input type="hidden" name="qty" value="<?= e(suggestion_qty($s)) ?>">
        <button type="submit" class="btn-small">Need it</button>
      </form>
      <form method="post" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="dismiss">
        <input type="hidden" name="item_id" value="<?= $s['item_id'] ?>">
        <input type="hidden" name="recipe_id" value="<?= $s['recipe_id'] ?>">
        <button type="submit" class="btn-small btn-quiet">Have it</button>
      </form>
    </div>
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
      <label>Quantity</label>
      <input type="text" name="qty" placeholder="e.g. 2 bags" style="max-width: 8rem;">
    </div>
    <div>
      <label style="font-weight: normal;"><input type="checkbox" name="create_item" checked> save as new item if unknown</label>
    </div>
    <div><button type="submit">Add</button></div>
  </form>
</div>

<div class="card">
  <h2><?= e($list['name']) ?> — <?= count($needed) ?> item<?= count($needed) === 1 ? '' : 's' ?></h2>
  <table class="grid">
    <tr><th>Item</th><th>Qty</th><th>Source</th><th></th></tr>
    <?php foreach ($needed as $line): ?>
      <tr>
        <td><?= e($line['item_name'] ?? $line['name_text']) ?><?= $line['state'] === 'in_cart' ? ' <span class="tag-chip">in cart</span>' : '' ?></td>
        <td><?= e(format_qty($line['qty'] !== null ? (float)$line['qty'] : null, $line['unit'], $line['qty_text'])) ?></td>
        <td class="small muted"><?= $line['source'] === 'menu' ? 'menu' . ($line['recipe_name'] ? ': ' . e($line['recipe_name']) : '') : 'manual' ?></td>
        <td>
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="remove_line">
            <input type="hidden" name="line_id" value="<?= $line['id'] ?>">
            <button type="submit" class="btn-small btn-danger">Remove</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$needed): ?><tr><td colspan="4" class="muted">Nothing on the list yet.</td></tr><?php endif; ?>
  </table>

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
<?php endif;
page_footer();
