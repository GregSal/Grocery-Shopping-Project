<?php
declare(strict_types=1);

require_once __DIR__ . '/../store_lib.php';

$db = $GLOBALS['template_editor_db'] ?? account_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add') {
            db_exec($db, 'INSERT INTO stores (name, sort_order) VALUES (?, ?)',
                [trim($_POST['name'] ?? ''), (int)($_POST['sort_order'] ?? 0)]);
            flash('ok', 'Store added.');
        } elseif ($action === 'duplicate') {
            $storeId = (int)($_POST['id'] ?? 0);
            $name = $_POST['name'] ?? '';
            if (!is_string($name)) {
                throw new DomainException('Invalid store name.');
            }
            $_SESSION['duplicate_store'] = ['id' => $storeId, 'name' => $name];
            duplicate_store($db, $storeId, $name);
            unset($_SESSION['duplicate_store']);
            flash('ok', 'Store duplicated.');
        } elseif ($action === 'delete') {
            db_exec($db, 'DELETE FROM stores WHERE id = ?', [(int)$_POST['id']]);
            flash('ok', 'Store deleted.');
        }
    } catch (DomainException $ex) {
        flash('error', $ex->getMessage());
    } catch (PDOException $ex) {
        flash('error', str_contains($ex->getMessage(), 'Duplicate') || ($ex->errorInfo[1] ?? null) === 1062
            ? 'A store with that name already exists.' : 'Database error: ' . $ex->getMessage());
    }
    redirect('stores');
}

$duplicateStore = $_SESSION['duplicate_store'] ?? null;
unset($_SESSION['duplicate_store']);
$stores = db_all($db,
    'SELECT s.*,
            (SELECT COUNT(*) FROM store_sections ss WHERE ss.store_id = s.id) AS section_count,
            (SELECT COUNT(*) FROM item_placements ip WHERE ip.store_id = s.id) AS placed_count
     FROM stores s ORDER BY s.sort_order, s.name');

page_header('Stores', 'stores');
?>
<div class="card">
  <h2>Add store</h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div><label>Name</label><input type="text" name="name" required></div>
    <div><button type="submit">Add</button></div>
  </form>
</div>

<table class="grid mobile-card-table" style="max-width: 44rem;">
  <tr class="mobile-card-head"><th>Store</th><th>Sections</th><th>Items placed</th><th></th></tr>
  <?php foreach ($stores as $s): ?>
    <tr>
      <td data-label="Store"><a href="<?= e(url('store', ['id' => $s['id']])) ?>"><?= e($s['name']) ?></a></td>
      <td data-label="Sections"><?= (int)$s['section_count'] ?></td>
      <td data-label="Items placed"><?= (int)$s['placed_count'] ?></td>
      <td class="actions">
        <a class="btn btn-small btn-quiet" href="<?= e(url('store', ['id' => $s['id']])) ?>">Edit route</a>
        <form method="post" class="inline-form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= $s['id'] ?>">
          <button type="submit" class="btn-small btn-danger"
                  data-confirm="Delete store '<?= e($s['name']) ?>' with its sections and item placements?">Delete</button>
        </form>
        <details <?= (int)($duplicateStore['id'] ?? 0) === (int)$s['id'] ? 'open' : '' ?>>
          <summary class="btn btn-small btn-quiet">Duplicate</summary>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="duplicate">
            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <label for="duplicate-name-<?= (int)$s['id'] ?>">New store name</label>
            <input id="duplicate-name-<?= (int)$s['id'] ?>" type="text" name="name" maxlength="80" required
                   value="<?= e((int)($duplicateStore['id'] ?? 0) === (int)$s['id'] ? $duplicateStore['name'] : '') ?>">
            <button type="submit" class="btn-small">Duplicate store</button>
          </form>
        </details>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$stores): ?><tr><td colspan="4" class="muted">No stores yet.</td></tr><?php endif; ?>
</table>
<?php
page_footer();
