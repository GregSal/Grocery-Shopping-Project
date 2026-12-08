<?php
declare(strict_types=1);

$db = account_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add') {
            db_exec($db, 'INSERT INTO stores (name, sort_order) VALUES (?, ?)',
                [trim($_POST['name'] ?? ''), (int)($_POST['sort_order'] ?? 0)]);
            flash('ok', 'Store added.');
        } elseif ($action === 'delete') {
            db_exec($db, 'DELETE FROM stores WHERE id = ?', [(int)$_POST['id']]);
            flash('ok', 'Store deleted.');
        }
    } catch (PDOException $ex) {
        flash('error', str_contains($ex->getMessage(), 'Duplicate')
            ? 'A store with that name already exists.' : 'Database error: ' . $ex->getMessage());
    }
    redirect('stores');
}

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

<table class="grid" style="max-width: 44rem;">
  <tr><th>Store</th><th>Sections</th><th>Items placed</th><th></th></tr>
  <?php foreach ($stores as $s): ?>
    <tr>
      <td><a href="<?= e(url('store', ['id' => $s['id']])) ?>"><?= e($s['name']) ?></a></td>
      <td><?= (int)$s['section_count'] ?></td>
      <td><?= (int)$s['placed_count'] ?></td>
      <td class="actions">
        <a class="btn btn-small btn-quiet" href="<?= e(url('store', ['id' => $s['id']])) ?>">Edit route</a>
        <form method="post" class="inline-form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= $s['id'] ?>">
          <button type="submit" class="btn-small btn-danger"
                  data-confirm="Delete store '<?= e($s['name']) ?>' with its sections and item placements?">Delete</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$stores): ?><tr><td colspan="4" class="muted">No stores yet.</td></tr><?php endif; ?>
</table>
<?php
page_footer();
