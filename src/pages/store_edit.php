<?php
declare(strict_types=1);

$db = account_db();
$storeId = (int)($_GET['id'] ?? 0);
$store = db_row($db, 'SELECT * FROM stores WHERE id = ?', [$storeId]);
if ($store === null) {
    flash('error', 'Store not found.');
    redirect('stores');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'rename') {
            db_exec($db, 'UPDATE stores SET name = ? WHERE id = ?', [trim($_POST['name'] ?? ''), $storeId]);
            flash('ok', 'Store renamed.');
        } elseif ($action === 'add_section') {
            $max = (int)db_val($db, 'SELECT COALESCE(MAX(sort_order), 0) FROM store_sections WHERE store_id = ?', [$storeId]);
            db_exec($db, 'INSERT INTO store_sections (store_id, name, sort_order) VALUES (?, ?, ?)',
                [$storeId, trim($_POST['name'] ?? ''), $max + 1]);
            flash('ok', 'Section added.');
        } elseif ($action === 'rename_section') {
            db_exec($db, 'UPDATE store_sections SET name = ? WHERE id = ? AND store_id = ?',
                [trim($_POST['name'] ?? ''), (int)$_POST['section_id'], $storeId]);
            flash('ok', 'Section renamed.');
        } elseif ($action === 'delete_section') {
            db_exec($db, 'DELETE FROM store_sections WHERE id = ? AND store_id = ?',
                [(int)$_POST['section_id'], $storeId]);
            flash('ok', 'Section deleted.');
        } elseif ($action === 'move_section') {
            // Swap sort_order with the neighbour in the chosen direction.
            $sections = db_all($db,
                'SELECT id, sort_order FROM store_sections WHERE store_id = ? ORDER BY sort_order, id', [$storeId]);
            $idx = array_search((int)$_POST['section_id'], array_map(fn($s) => (int)$s['id'], $sections), true);
            $swap = $idx === false ? false : ($_POST['dir'] === 'up' ? $idx - 1 : $idx + 1);
            if ($idx !== false && $swap >= 0 && $swap < count($sections)) {
                // Normalise sort orders to row positions first, then swap.
                foreach ($sections as $i => $s) {
                    db_exec($db, 'UPDATE store_sections SET sort_order = ? WHERE id = ?', [$i + 1, (int)$s['id']]);
                }
                db_exec($db, 'UPDATE store_sections SET sort_order = ? WHERE id = ?', [$swap + 1, (int)$sections[$idx]['id']]);
                db_exec($db, 'UPDATE store_sections SET sort_order = ? WHERE id = ?', [$idx + 1, (int)$sections[$swap]['id']]);
            }
        } elseif ($action === 'place_items') {
            foreach ((array)($_POST['placement'] ?? []) as $itemId => $sectionId) {
                $itemId = (int)$itemId;
                if ($sectionId === '') {
                    db_exec($db, 'DELETE FROM item_placements WHERE store_id = ? AND item_id = ?', [$storeId, $itemId]);
                } else {
                    db_exec($db,
                        'INSERT INTO item_placements (store_id, item_id, section_id) VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE section_id = VALUES(section_id)',
                        [$storeId, $itemId, (int)$sectionId]);
                }
            }
            flash('ok', 'Item placements saved.');
        }
    } catch (PDOException $ex) {
        flash('error', str_contains($ex->getMessage(), 'Duplicate')
            ? 'That name is already in use.' : 'Database error: ' . $ex->getMessage());
    }
    redirect('store', array_filter(['id' => $storeId, 'cat' => $_GET['cat'] ?? null]));
}

$sections = db_all($db,
    'SELECT * FROM store_sections WHERE store_id = ? ORDER BY sort_order, id', [$storeId]);
$categories = db_all($db, 'SELECT * FROM categories ORDER BY sort_order, name');
$filterCat = ($_GET['cat'] ?? '') !== '' ? (int)$_GET['cat'] : null;

$sql = 'SELECT i.id, i.name, c.name AS category_name, ip.section_id
        FROM items i
        LEFT JOIN categories c ON c.id = i.category_id
        LEFT JOIN item_placements ip ON ip.item_id = i.id AND ip.store_id = ?
        WHERE i.active = 1';
$params = [$storeId];
if ($filterCat !== null) { $sql .= ' AND i.category_id = ?'; $params[] = $filterCat; }
$sql .= ' ORDER BY c.sort_order IS NULL, c.sort_order, i.name';
$items = db_all($db, $sql, $params);

page_header('Store route: ' . $store['name'], 'stores');
?>
<p><a href="<?= e(url('stores')) ?>">← All stores</a></p>

<div class="card">
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="rename">
    <div><label>Store name</label><input type="text" name="name" value="<?= e($store['name']) ?>" required></div>
    <div><button type="submit" class="btn-quiet">Rename</button></div>
  </form>
</div>

<div class="card">
  <h2>Route (sections in shopping order)</h2>
  <table class="grid" style="max-width: 36rem;">
    <tr><th>#</th><th>Section / aisle</th><th></th></tr>
    <?php foreach ($sections as $i => $sec): ?>
      <tr>
        <td><?= $i + 1 ?></td>
        <td><?= e($sec['name']) ?></td>
        <td class="actions">
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="move_section">
            <input type="hidden" name="section_id" value="<?= $sec['id'] ?>">
            <button name="dir" value="up" class="btn-small btn-quiet" <?= $i === 0 ? 'disabled' : '' ?>>↑</button>
            <button name="dir" value="down" class="btn-small btn-quiet" <?= $i === count($sections) - 1 ? 'disabled' : '' ?>>↓</button>
          </form>
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_section">
            <input type="hidden" name="section_id" value="<?= $sec['id'] ?>">
            <button type="submit" class="btn-small btn-danger"
                    data-confirm="Delete section '<?= e($sec['name']) ?>'? Items placed there become unplaced.">×</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$sections): ?><tr><td colspan="3" class="muted">No sections yet — add the aisles in the order you walk them.</td></tr><?php endif; ?>
  </table>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_section">
    <div><label>New section</label><input type="text" name="name" required placeholder="e.g. Produce"></div>
    <div><button type="submit">Add section</button></div>
  </form>
</div>

<div class="card">
  <h2>Item placement</h2>
  <form method="get" class="form-row" data-autosubmit>
    <input type="hidden" name="p" value="store">
    <input type="hidden" name="id" value="<?= $storeId ?>">
    <div>
      <label for="cat">Category</label>
      <select name="cat" id="cat">
        <option value="">All</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= $c['id'] ?>" <?= $filterCat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>

  <?php if (!$sections): ?>
    <p class="muted">Add sections first, then place items.</p>
  <?php else: ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="place_items">
      <table class="grid" style="max-width: 44rem;">
        <tr><th>Item</th><th>Category</th><th>Section in this store</th></tr>
        <?php foreach ($items as $item): ?>
          <tr>
            <td><?= e($item['name']) ?></td>
            <td class="small muted"><?= e($item['category_name'] ?? '—') ?></td>
            <td>
              <select name="placement[<?= $item['id'] ?>]">
                <option value="">— not placed —</option>
                <?php foreach ($sections as $sec): ?>
                  <option value="<?= $sec['id'] ?>" <?= (int)$item['section_id'] === (int)$sec['id'] ? 'selected' : '' ?>><?= e($sec['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
      <p><button type="submit">Save placements</button></p>
    </form>
  <?php endif; ?>
</div>
<?php
page_footer();
