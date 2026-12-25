<?php
declare(strict_types=1);

$db = $GLOBALS['template_editor_db'] ?? account_db();
$storeId = (int)($_GET['id'] ?? 0);
$sortColumns = [
    'item' => 'i.name',
    'category' => 'c.name',
    'section' => 'ss.name',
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
$sortQuery = implode(',', array_map(
    static fn(array $sort): string => $sort['column'] . ':' . $sort['direction'],
    $sorts
));
$filterParams = array_filter([
    'id' => $storeId,
    'cat' => $_GET['cat'] ?? null,
    'section' => $_GET['section'] ?? null,
    'sort' => $sortQuery,
], static fn($value) => $value !== null && $value !== '');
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
            $sectionName = trim($_POST['name'] ?? '');
            if ($sectionName === '') {
                flash('error', 'Section name cannot be empty.');
                redirect('store', array_filter([
                    'id' => $storeId,
                    'cat' => $_GET['cat'] ?? null,
                    'section' => $_GET['section'] ?? null,
                    'sort' => $sortQuery,
                ]));
            }
            db_exec($db, 'UPDATE store_sections SET name = ? WHERE id = ? AND store_id = ?',
                [$sectionName, (int)$_POST['section_id'], $storeId]);
            flash('ok', 'Section renamed.');
        } elseif ($action === 'delete_section') {
            db_exec($db, 'DELETE FROM store_sections WHERE id = ? AND store_id = ?',
                [(int)$_POST['section_id'], $storeId]);
            flash('ok', 'Section deleted.');
        } elseif ($action === 'reorder_sections') {
            $orderedIds = json_decode($_POST['section_ids'] ?? '', true);
            if (!is_array($orderedIds)) {
                flash('error', 'Could not reorder sections.');
            } else {
                $orderedIds = array_map('intval', $orderedIds);
                $sections = db_all($db,
                    'SELECT id FROM store_sections WHERE store_id = ?',
                    [$storeId]);
                $existingIds = array_map(fn(array $section): int => (int)$section['id'], $sections);
                $sortedOrdered = $orderedIds;
                $sortedExisting = $existingIds;
                sort($sortedOrdered);
                sort($sortedExisting);
                if (count($orderedIds) !== count(array_unique($orderedIds))
                    || $sortedOrdered !== $sortedExisting) {
                    flash('error', 'Could not reorder sections.');
                } else {
                    $db->beginTransaction();
                    foreach ($orderedIds as $position => $sectionId) {
                        db_exec($db,
                            'UPDATE store_sections SET sort_order = ? WHERE id = ? AND store_id = ?',
                            [$position + 1, $sectionId, $storeId]);
                    }
                    $db->commit();
                }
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
    redirect('store', array_filter([
        'id' => $storeId,
        'cat' => $_GET['cat'] ?? null,
        'section' => $_GET['section'] ?? null,
        'sort' => $sortQuery,
    ]));
}

$sections = db_all($db,
    'SELECT * FROM store_sections WHERE store_id = ? ORDER BY sort_order, id', [$storeId]);
$categories = db_all($db, 'SELECT * FROM categories ORDER BY sort_order, name');
$filterCat = ($_GET['cat'] ?? '') !== '' ? (int)$_GET['cat'] : null;
$filterUnplaced = ($_GET['section'] ?? '') === 'unplaced';
$filterSection = ($_GET['section'] ?? '') !== '' && !$filterUnplaced
    ? (int)$_GET['section'] : null;

$sql = 'SELECT i.id, i.name, c.name AS category_name, ip.section_id
        FROM items i
        LEFT JOIN categories c ON c.id = i.category_id
        LEFT JOIN item_placements ip ON ip.item_id = i.id AND ip.store_id = ?
        LEFT JOIN store_sections ss ON ss.id = ip.section_id AND ss.store_id = ip.store_id
        WHERE i.active = 1';
$params = [$storeId];
if ($filterCat !== null) { $sql .= ' AND i.category_id = ?'; $params[] = $filterCat; }
if ($filterUnplaced) {
    $sql .= ' AND ip.section_id IS NULL';
} elseif ($filterSection !== null) {
    $sql .= ' AND ip.section_id = ?';
    $params[] = $filterSection;
}
$orderClauses = [];
foreach ($sorts as $sort) {
    $orderClauses[] = $sortColumns[$sort['column']] . ' ' . strtoupper($sort['direction']);
}
$orderClauses[] = 'i.name ASC';
if (!$sorts) {
    $orderClauses = ['c.sort_order IS NULL', 'c.sort_order', 'i.name ASC'];
}
$sql .= ' ORDER BY ' . implode(', ', $orderClauses);
$items = db_all($db, $sql, $params);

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
    return '<a data-store-scroll href="' . e(url('store', $query)) . '">' . e($label) . $indicator . '</a>';
};
$sortAria = static fn(string $column): string => ($sorts[0]['column'] ?? '') === $column
    ? (($sorts[0]['direction'] ?? 'asc') === 'asc' ? 'ascending' : 'descending')
    : 'none';

page_header('Store route: ' . $store['name'], 'stores');
?>
<p><a href="<?= e(url('stores')) ?>">← All stores</a></p>

<div class="card">
  <form method="post" class="form-row" data-store-scroll>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="rename">
    <div><label>Store name</label><input type="text" name="name" value="<?= e($store['name']) ?>" required></div>
    <div><button type="submit" class="btn-quiet">Rename</button></div>
  </form>
</div>

<div class="card">
  <h2>Route (sections in shopping order)</h2>
  <div class="table-scroll" role="region" aria-label="Store route" tabindex="0">
  <table class="grid mobile-card-table" style="max-width: 44rem;" data-store-route
         data-url="<?= e(url('store', ['id' => $storeId])) ?>"
         data-csrf="<?= e(csrf_token()) ?>">
    <tr class="mobile-card-head"><th>#</th><th>Section / aisle</th><th></th></tr>
    <?php foreach ($sections as $i => $sec): ?>
      <tr class="store-route-row" data-section-id="<?= (int)$sec['id'] ?>">
        <td data-label="Order">
          <button type="button" class="route-drag-handle btn-small btn-quiet"
                  aria-label="Drag <?= e($sec['name']) ?> to reorder"
                  title="Drag to reorder">☰</button>
          <span class="route-number"><?= $i + 1 ?></span>
        </td>
        <td data-label="Section / aisle">
          <input type="text" name="name" value="<?= e($sec['name']) ?>" required
                 form="rename-section-<?= (int)$sec['id'] ?>"
                 aria-label="Section / aisle name">
        </td>
        <td class="actions route-actions">
          <form method="post" id="rename-section-<?= (int)$sec['id'] ?>" class="inline-form" data-store-scroll>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="rename_section">
            <input type="hidden" name="section_id" value="<?= (int)$sec['id'] ?>">
            <button type="submit" class="btn-small btn-quiet">Rename</button>
          </form>
          <form method="post" class="inline-form" data-store-scroll>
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
  </div>
  <form method="post" class="form-row" data-store-scroll>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_section">
    <div><label>New section</label><input type="text" name="name" required placeholder="e.g. Produce"></div>
    <div><button type="submit">Add section</button></div>
  </form>
</div>

<div class="card">
  <h2>Item placement</h2>
<p class="muted small">Select multiple items, then change one selected item's section to update them together.</p>
  <form method="get" class="form-row" data-autosubmit data-store-scroll>
    <input type="hidden" name="p" value="store">
    <input type="hidden" name="id" value="<?= $storeId ?>">
    <input type="hidden" name="sort" value="<?= e($sortQuery) ?>">
    <div>
      <label for="cat">Category</label>
      <select name="cat" id="cat">
        <option value="">All</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= $c['id'] ?>" <?= $filterCat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label for="section">Store section</label>
      <select name="section" id="section">
        <option value="">All</option>
        <option value="unplaced" <?= $filterUnplaced ? 'selected' : '' ?>>Not Placed</option>
        <?php foreach ($sections as $section): ?>
          <option value="<?= (int)$section['id'] ?>" <?= $filterSection === (int)$section['id'] ? 'selected' : '' ?>><?= e($section['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>

  <?php if (!$sections): ?>
    <p class="muted">Add sections first, then place items.</p>
  <?php else: ?>
    <form method="post" data-store-scroll data-track-unsaved>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="place_items">
      <div class="table-scroll" role="region" aria-label="Item placement" tabindex="0">
      <table class="grid mobile-card-table" style="max-width: 44rem;" data-placement-table>
        <tr class="mobile-sort-row">
          <th scope="col" class="placement-select-column" aria-label="Select items" title="Select items">Sel.</th>
          <th aria-sort="<?= e($sortAria('item')) ?>"><?= $sortHeader('item', 'Item') ?></th>
          <th aria-sort="<?= e($sortAria('category')) ?>"><?= $sortHeader('category', 'Category') ?></th>
          <th aria-sort="<?= e($sortAria('section')) ?>"><?= $sortHeader('section', 'Section in this store') ?></th>
        </tr>
        <?php foreach ($items as $item): ?>
          <tr data-placement-row>
            <td class="placement-select-column">
              <input type="checkbox" data-placement-item-select data-unsaved-ignore
                     aria-label="Select <?= e($item['name']) ?>">
            </td>
            <td data-label="Item"><?= e($item['name']) ?></td>
            <td class="small muted" data-label="Category"><?= e($item['category_name'] ?? '—') ?></td>
            <td data-label="Section">
              <select name="placement[<?= $item['id'] ?>]" data-placement-section
                      aria-label="Section for <?= e($item['name']) ?>">
                <option value="">— not placed —</option>
                <?php foreach ($sections as $sec): ?>
                  <option value="<?= $sec['id'] ?>" <?= (int)$item['section_id'] === (int)$sec['id'] ? 'selected' : '' ?>><?= e($sec['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
      </div>
      <p><button type="submit" data-unsaved-save>Save placements</button></p>
    </form>
  <?php endif; ?>
</div>
<?php
page_footer();
