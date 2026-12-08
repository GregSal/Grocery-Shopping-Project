<?php
declare(strict_types=1);

/**
 * Shared renderer for simple lookup tables (categories, meal tags, people):
 * name column, optional sort_order, add/rename/delete.
 */
function lookup_crud_page(array $opts): void
{
    $db       = account_db();
    $table    = $opts['table'];              // whitelisted by callers
    $page     = $opts['page'];
    $title    = $opts['title'];
    $hasSort  = $opts['has_sort'] ?? true;
    $deleteNote = $opts['delete_note'] ?? '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'add') {
                $cols = $hasSort ? '(name, sort_order)' : '(name)';
                $vals = $hasSort ? '(?, ?)' : '(?)';
                $params = [trim($_POST['name'] ?? '')];
                if ($hasSort) { $params[] = (int)($_POST['sort_order'] ?? 0); }
                db_exec($db, "INSERT INTO $table $cols VALUES $vals", $params);
                flash('ok', 'Added.');
            } elseif ($action === 'update') {
                $set = $hasSort ? 'name = ?, sort_order = ?' : 'name = ?';
                $params = [trim($_POST['name'] ?? '')];
                if ($hasSort) { $params[] = (int)($_POST['sort_order'] ?? 0); }
                $params[] = (int)$_POST['id'];
                db_exec($db, "UPDATE $table SET $set WHERE id = ?", $params);
                flash('ok', 'Updated.');
            } elseif ($action === 'delete') {
                db_exec($db, "DELETE FROM $table WHERE id = ?", [(int)$_POST['id']]);
                flash('ok', 'Deleted.');
            }
        } catch (PDOException $ex) {
            flash('error', str_contains($ex->getMessage(), 'Duplicate')
                ? 'That name is already in use.'
                : 'Database error: ' . $ex->getMessage());
        }
        redirect($page);
    }

    $order = $hasSort ? 'sort_order, name' : 'name';
    $rows = db_all($db, "SELECT * FROM $table ORDER BY $order");
    $editId = ($_GET['edit'] ?? '') !== '' ? (int)$_GET['edit'] : null;

    page_header($title, $opts['nav'] ?? '');
    ?>
<div class="card">
  <h2>Add</h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div><label>Name</label><input type="text" name="name" required></div>
    <?php if ($hasSort): ?>
      <div><label>Sort order</label><input type="number" name="sort_order" value="0" style="max-width:6rem;"></div>
    <?php endif; ?>
    <div><button type="submit">Add</button></div>
  </form>
</div>

<table class="grid" style="max-width: 36rem;">
  <tr><th>Name</th><?php if ($hasSort): ?><th>Sort</th><?php endif; ?><th></th></tr>
  <?php foreach ($rows as $row): ?>
    <?php if ($editId === (int)$row['id']): ?>
      <tr>
        <form method="post">
        <td>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="id" value="<?= $row['id'] ?>">
          <input type="text" name="name" value="<?= e($row['name']) ?>" required>
        </td>
        <?php if ($hasSort): ?>
          <td><input type="number" name="sort_order" value="<?= (int)$row['sort_order'] ?>" style="max-width:5rem;"></td>
        <?php endif; ?>
        <td class="actions">
          <button type="submit" class="btn-small">Save</button>
          <a class="btn btn-small btn-quiet" href="<?= e(url($page)) ?>">Cancel</a>
        </td>
        </form>
      </tr>
    <?php else: ?>
      <tr>
        <td><?= e($row['name']) ?></td>
        <?php if ($hasSort): ?><td><?= (int)$row['sort_order'] ?></td><?php endif; ?>
        <td class="actions">
          <a class="btn btn-small btn-quiet" href="<?= e(url($page, ['edit' => $row['id']])) ?>">Rename</a>
          <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= $row['id'] ?>">
            <button type="submit" class="btn-small btn-danger"
                    data-confirm="Delete '<?= e($row['name']) ?>'?<?= e($deleteNote ? ' ' . $deleteNote : '') ?>">Delete</button>
          </form>
        </td>
      </tr>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="3" class="muted">Nothing here yet.</td></tr><?php endif; ?>
</table>
    <?php
    page_footer();
}
