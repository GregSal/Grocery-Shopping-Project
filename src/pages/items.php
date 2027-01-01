<?php
declare(strict_types=1);

$db = $GLOBALS['template_editor_db'] ?? account_db();
$sortColumns = [
    'item' => 'i.name',
    'category' => 'c.name',
    'quantity' => 'i.default_qty',
    'unit' => 'i.default_unit',
    'details' => 'i.details',
    'keeps_for' => 'i.keeps_for',
    'stocked' => 'i.stocked',
    'active' => 'i.active',
];
$sorts = [];
$seenSorts = [];
$requestedSort = $_GET['sort'] ?? null;
if (is_string($requestedSort)) {
    foreach (explode(',', $requestedSort) as $sortToken) {
        $parts = explode(':', $sortToken, 2);
        $column = $parts[0];
        $direction = $parts[1] ?? ($_GET['direction'] ?? 'asc');
        if (array_key_exists($column, $sortColumns) && is_string($direction)
            && in_array(strtolower($direction), ['asc', 'desc'], true) && !isset($seenSorts[$column])) {
            $seenSorts[$column] = true;
            $sorts[] = ['column' => $column, 'direction' => strtolower($direction)];
        }
    }
}
$sortQuery = implode(',', array_map(
    static fn(array $sort): string => $sort['column'] . ':' . $sort['direction'],
    $sorts
));
$filterParams = array_filter(['cat' => $_GET['cat'] ?? null, 'q' => $_GET['q'] ?? null, 'sort' => $sortQuery],
    static fn($value) => $value !== null && $value !== '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add' || $action === 'update') {
            $qtyInput = $_POST['default_qty'] ?? '';
            $unitInput = $_POST['default_unit'] ?? '';
            $detailsInput = $_POST['details'] ?? '';
            $keepsForInput = $_POST['keeps_for'] ?? '';
            if (!is_string($qtyInput) || !is_string($unitInput) || !is_string($detailsInput)
                || !is_string($keepsForInput)) {
                flash('error', 'Invalid default quantity, unit, details, or keeps-for value.');
                redirect('items', $filterParams);
            }
            $qty = trim($qtyInput);
            $unit = trim($unitInput);
            $details = trim($detailsInput);
            $keepsFor = trim($keepsForInput);
            $normalizedKeepsFor = ltrim($keepsFor, '0');
            if ($keepsFor !== '' && (!ctype_digit($keepsFor)
                || strlen($normalizedKeepsFor) > 10
                || (strlen($normalizedKeepsFor) === 10 && strcmp($normalizedKeepsFor, '2147483647') > 0))) {
                flash('error', 'Keeps for must be a whole number of days from 0 to 2147483647, or blank.');
                redirect('items', $filterParams);
            }
            if ($qty !== '' && !preg_match('/^\d{1,7}(?:\.\d{1,3})?$/', $qty)) {
                flash('error', 'Default quantity must be a non-negative number with up to 3 decimal places.');
                redirect('items', $filterParams);
            }
            if (mb_strlen($unit, 'UTF-8') > 30 || mb_strlen($details, 'UTF-8') > 255) {
                flash('error', 'Unit must be 30 characters or fewer and details must be 255 characters or fewer.');
                redirect('items', $filterParams);
            }
            $values = [
                trim($_POST['name'] ?? ''),
                ($_POST['category_id'] ?? '') !== '' ? (int)$_POST['category_id'] : null,
                $qty === '' ? null : $qty,
                $unit === '' ? null : $unit,
                $details === '' ? null : $details,
                $keepsFor === '' ? null : (int)$keepsFor,
            ];
            if ($action === 'add') {
                db_exec($db,
                    'INSERT INTO items (name, category_id, default_qty, default_unit, details, keeps_for, active, stocked)
                     VALUES (?, ?, ?, ?, ?, ?, 1, ?)',
                    [...$values, isset($_POST['stocked']) ? 1 : 0]);
                flash('ok', 'Item added.');
            } else {
                db_exec($db,
                    'UPDATE items SET name = ?, category_id = ?, default_qty = ?, default_unit = ?, details = ?, keeps_for = ?, active = ?, stocked = ?
                     WHERE id = ?',
                    [...$values, isset($_POST['active']) ? 1 : 0, isset($_POST['stocked']) ? 1 : 0, (int)$_POST['id']]);
                flash('ok', 'Item updated.');
            }
        } elseif ($action === 'delete') {
            db_exec($db, 'DELETE FROM items WHERE id = ?', [(int)$_POST['id']]);
            flash('ok', 'Item deleted.');
        }
    } catch (PDOException $ex) {
        flash('error', str_contains($ex->getMessage(), 'Duplicate')
            ? 'An item with that name already exists.'
            : 'Database error: ' . $ex->getMessage());
    }
    redirect('items', $filterParams);
}

$categories = db_all($db, 'SELECT * FROM categories ORDER BY sort_order, name');
$filterCat  = ($_GET['cat'] ?? '') !== '' ? (int)$_GET['cat'] : null;
$search     = trim($_GET['q'] ?? '');
$editId     = ($_GET['edit'] ?? '') !== '' ? (int)$_GET['edit'] : null;

$sql = 'SELECT i.*, c.name AS category_name
        FROM items i LEFT JOIN categories c ON c.id = i.category_id WHERE 1=1';
$params = [];
if ($filterCat !== null) { $sql .= ' AND i.category_id = ?'; $params[] = $filterCat; }
if ($search !== '')      { $sql .= ' AND i.name LIKE ?';     $params[] = '%' . $search . '%'; }
$orderClauses = [];
foreach ($sorts as $sort) {
    $orderClauses[] = $sortColumns[$sort['column']] . ' ' . strtoupper($sort['direction']);
}
if (!$sorts) {
    $orderClauses = ['c.sort_order IS NULL', 'c.sort_order', 'c.name'];
}
$orderClauses[] = 'i.name ASC';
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
    return '<a href="' . e(url('items', $query)) . '">' . e($label) . $indicator . '</a>';
};
$sortAria = static fn(string $column): string => ($sorts[0]['column'] ?? '') === $column
    ? (($sorts[0]['direction'] ?? 'asc') === 'asc' ? 'ascending' : 'descending')
    : 'none';

page_header('Grocery items', 'items');
?>
<div class="card">
  <form method="get" class="form-row" data-autosubmit>
    <input type="hidden" name="p" value="items">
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
      <label for="q">Search</label>
      <input type="text" name="q" id="q" value="<?= e($search) ?>">
    </div>
    <div><button type="submit" class="btn-quiet">Filter</button></div>
  </form>
  <p class="small"><a href="<?= e(url('categories')) ?>">Manage categories →</a></p>
</div>

<div class="card">
  <h2>Add item</h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div>
      <label>Name</label>
      <input type="text" name="name" required>
    </div>
    <div>
      <label>Category</label>
      <select name="category_id">
        <option value="">—</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label>Default quantity</label>
      <input type="number" name="default_qty" min="0" max="9999999.999" step="0.001">
    </div>
    <div>
      <label>Default unit</label>
      <input type="text" name="default_unit" maxlength="30">
    </div>
    <div>
      <label>Details</label>
      <input type="text" name="details" maxlength="255">
    </div>
    <div>
      <label>Keeps for (days)</label>
      <input type="number" name="keeps_for" min="0" max="2147483647" step="1">
      <span class="muted small">Blank means unlimited.</span>
    </div>
    <div>
      <label style="font-weight: normal;"><input type="checkbox" name="stocked"> keep stocked <span class="muted small">(suggest on every list)</span></label>
    </div>
    <div><button type="submit">Add</button></div>
  </form>
</div>

<div class="items-table">
<table class="grid mobile-card-table items-mobile-table">
  <tr class="mobile-sort-row">
    <th aria-sort="<?= e($sortAria('item')) ?>"><?= $sortHeader('item', 'Item') ?></th>
    <th aria-sort="<?= e($sortAria('category')) ?>"><?= $sortHeader('category', 'Category') ?></th>
    <th aria-sort="<?= e($sortAria('quantity')) ?>"><?= $sortHeader('quantity', 'Default quantity') ?></th>
    <th aria-sort="<?= e($sortAria('unit')) ?>"><?= $sortHeader('unit', 'Unit') ?></th>
    <th aria-sort="<?= e($sortAria('details')) ?>"><?= $sortHeader('details', 'Details') ?></th>
    <th aria-sort="<?= e($sortAria('keeps_for')) ?>"><?= $sortHeader('keeps_for', 'Keeps for (days)') ?></th>
    <th aria-sort="<?= e($sortAria('stocked')) ?>"><?= $sortHeader('stocked', 'Stocked') ?></th>
    <th aria-sort="<?= e($sortAria('active')) ?>"><?= $sortHeader('active', 'Active') ?></th>
    <th></th>
  </tr>
  <?php foreach ($items as $i): ?>
    <?php if ($editId === (int)$i['id']): ?>
      <tr data-item-row-id="<?= (int)$i['id'] ?>">
        <td data-label="Item">
          <form method="post" id="item-edit-<?= (int)$i['id'] ?>" data-item-row-save>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
          </form>
          <input form="item-edit-<?= (int)$i['id'] ?>" type="text" name="name" value="<?= e($i['name']) ?>" aria-label="Item name" title="Item" required>
        </td>
        <td data-label="Category">
          <select form="item-edit-<?= (int)$i['id'] ?>" name="category_id" aria-label="Category" title="Category">
            <option value="">—</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?= $c['id'] ?>" <?= (int)$i['category_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </td>
        <td data-label="Default quantity"><input form="item-edit-<?= (int)$i['id'] ?>" type="number" name="default_qty" min="0" max="9999999.999" step="0.001" value="<?= e($i['default_qty'] !== null ? (string)$i['default_qty'] : '') ?>" aria-label="Default quantity" title="Default quantity" style="max-width: 8rem;"></td>
        <td data-label="Unit"><input form="item-edit-<?= (int)$i['id'] ?>" type="text" name="default_unit" maxlength="30" value="<?= e($i['default_unit'] ?? '') ?>" aria-label="Unit" title="Unit" style="max-width: 8rem;"></td>
        <td data-label="Details"><input form="item-edit-<?= (int)$i['id'] ?>" type="text" name="details" maxlength="255" value="<?= e($i['details'] ?? '') ?>" aria-label="Details" title="Details"></td>
        <td data-label="Keeps for (days)"><input form="item-edit-<?= (int)$i['id'] ?>" type="number" name="keeps_for" min="0" max="2147483647" step="1" value="<?= e($i['keeps_for'] !== null ? (string)$i['keeps_for'] : '') ?>" aria-label="Keeps for (days)" title="Keeps for (days)" style="max-width: 8rem;"></td>
        <td data-label="Stocked"><input form="item-edit-<?= (int)$i['id'] ?>" type="checkbox" name="stocked" aria-label="Stocked" title="Stocked" <?= $i['stocked'] ? 'checked' : '' ?>></td>
        <td data-label="Active"><input form="item-edit-<?= (int)$i['id'] ?>" type="checkbox" name="active" aria-label="Active" title="Active" <?= $i['active'] ? 'checked' : '' ?>></td>
        <td>
          <div class="item-actions">
            <button form="item-edit-<?= (int)$i['id'] ?>" type="submit" class="btn-small">Save</button>
            <a class="btn btn-small btn-quiet" data-item-row-link href="<?= e(url('items', $filterParams)) ?>">Cancel</a>
          </div>
        </td>
      </tr>
    <?php else: ?>
      <tr data-item-row-id="<?= (int)$i['id'] ?>">
        <td data-label="Item"><?= e($i['name']) ?></td>
        <td data-label="Category"><?= e($i['category_name'] ?? '—') ?></td>
        <td data-label="Default quantity"><?= e(format_default_qty($i['default_qty'] !== null ? (float)$i['default_qty'] : null, null)) ?></td>
        <td data-label="Unit"><?= e($i['default_unit'] ?? '') ?></td>
        <td data-label="Details"><?= e($i['details'] ?? '') ?></td>
        <td data-label="Keeps for (days)"><?= e($i['keeps_for'] !== null ? (string)$i['keeps_for'] : '') ?></td>
        <td data-label="Stocked"><?= $i['stocked'] ? 'yes' : '<span class="muted">—</span>' ?></td>
        <td data-label="Active"><?= $i['active'] ? 'yes' : '<span class="muted">no</span>' ?></td>
        <td>
          <div class="item-actions">
            <a class="btn btn-small btn-quiet" data-item-row-link href="<?= e(url('items', ['edit' => $i['id']] + $filterParams)) ?>">Edit</a>
            <form method="post" class="inline-form" data-item-row-delete>
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $i['id'] ?>">
              <button type="submit" class="btn-small btn-danger" data-confirm="Delete item '<?= e($i['name']) ?>'? Recipe lines using it will also be removed.">Delete</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if (!$items): ?><tr><td colspan="9" class="muted">No items yet.</td></tr><?php endif; ?>
</table>
</div>
<?php
page_footer();
