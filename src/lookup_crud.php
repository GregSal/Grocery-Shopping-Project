<?php
declare(strict_types=1);

/**
 * Shared renderer for simple lookup tables (categories, meal tags, people):
 * name column, optional description/sort_order, add/edit/delete.
 */
function lookup_crud_page(array $opts): void
{
    $db       = $GLOBALS['template_editor_db'] ?? account_db();
    $table    = $opts['table'];              // whitelisted by callers
    $page     = $opts['page'];
    $title    = $opts['title'];
    $hasSort  = $opts['has_sort'] ?? true;
    $hasDescription = $opts['has_description'] ?? false;
    $hasEnabled = $opts['has_enabled'] ?? false;
    $deleteNote = $opts['delete_note'] ?? '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'add') {
                $cols = ['name'];
                $values = ['?'];
                $params = [trim($_POST['name'] ?? '')];
                if ($hasDescription) {
                    $cols[] = 'description';
                    $values[] = '?';
                    $params[] = trim($_POST['description'] ?? '') ?: null;
                }
                if ($hasSort) {
                    $cols[] = 'sort_order';
                    $values[] = '?';
                    $params[] = (int)($_POST['sort_order'] ?? 0);
                }
                if ($hasEnabled) {
                    $cols[] = 'enabled';
                    $values[] = '?';
                    $params[] = isset($_POST['enabled']) ? 1 : 0;
                }
                db_exec($db, "INSERT INTO $table (" . implode(', ', $cols) . ')
                    VALUES (' . implode(', ', $values) . ')', $params);
                flash('ok', 'Added.');
            } elseif ($action === 'update') {
                $set = ['name = ?'];
                $params = [trim($_POST['name'] ?? '')];
                if ($hasDescription) {
                    $set[] = 'description = ?';
                    $params[] = trim($_POST['description'] ?? '') ?: null;
                }
                if ($hasSort) {
                    $set[] = 'sort_order = ?';
                    $params[] = (int)($_POST['sort_order'] ?? 0);
                }
                if ($hasEnabled) {
                    $set[] = 'enabled = ?';
                    $params[] = isset($_POST['enabled']) ? 1 : 0;
                }
                $params[] = (int)$_POST['id'];
                db_exec($db, "UPDATE $table SET " . implode(', ', $set) . ' WHERE id = ?', $params);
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
    $columnCount = 2 + (int)$hasSort + (int)$hasDescription + (int)$hasEnabled;

    page_header($title, $opts['nav'] ?? '');
    ?>
<div class="card">
  <h2>Add</h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div><label>Name</label><input type="text" name="name" required></div>
    <?php if ($hasDescription): ?>
      <div><label>Description</label><textarea name="description" maxlength="255" rows="2"></textarea></div>
    <?php endif; ?>
    <?php if ($hasSort): ?>
      <div><label>Sort order</label><input type="number" name="sort_order" value="0" style="max-width:6rem;"></div>
    <?php endif; ?>
    <?php if ($hasEnabled): ?>
      <div><label><input type="checkbox" name="enabled" value="1" checked> Enabled</label></div>
    <?php endif; ?>
    <div><button type="submit">Add</button></div>
  </form>
</div>

<table class="grid mobile-card-table" style="max-width: <?= $hasDescription ? '52rem' : '36rem' ?>;">
  <tr class="mobile-card-head"><th>Name</th><?php if ($hasDescription): ?><th>Description</th><?php endif; ?><?php if ($hasSort): ?><th>Sort</th><?php endif; ?><?php if ($hasEnabled): ?><th>Enabled</th><?php endif; ?><th></th></tr>
  <?php foreach ($rows as $row): ?>
    <?php if ($editId === (int)$row['id']): ?>
      <tr>
        <td data-label="Name">
          <form method="post" id="lookup-edit-<?= (int)$row['id'] ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
          </form>
          <input form="lookup-edit-<?= (int)$row['id'] ?>" type="text" name="name" value="<?= e($row['name']) ?>" aria-label="Name" required>
        </td>
        <?php if ($hasDescription): ?>
          <td data-label="Description"><textarea form="lookup-edit-<?= (int)$row['id'] ?>" name="description" maxlength="255" rows="2" aria-label="Description"><?= e($row['description'] ?? '') ?></textarea></td>
        <?php endif; ?>
        <?php if ($hasSort): ?>
          <td data-label="Sort"><input form="lookup-edit-<?= (int)$row['id'] ?>" type="number" name="sort_order" value="<?= (int)$row['sort_order'] ?>" aria-label="Sort order" style="max-width:5rem;"></td>
        <?php endif; ?>
        <?php if ($hasEnabled): ?>
          <td data-label="Enabled"><input form="lookup-edit-<?= (int)$row['id'] ?>" type="checkbox" name="enabled" value="1" aria-label="Enabled" <?= $row['enabled'] ? 'checked' : '' ?>></td>
        <?php endif; ?>
        <td class="actions">
          <button form="lookup-edit-<?= (int)$row['id'] ?>" type="submit" class="btn-small">Save</button>
          <a class="btn btn-small btn-quiet" href="<?= e(url($page)) ?>">Cancel</a>
        </td>
      </tr>
    <?php else: ?>
      <tr>
        <td data-label="Name"><?= e($row['name']) ?></td>
        <?php if ($hasDescription): ?><td data-label="Description"><?= e($row['description'] ?? '') ?></td><?php endif; ?>
        <?php if ($hasSort): ?><td data-label="Sort"><?= (int)$row['sort_order'] ?></td><?php endif; ?>
        <?php if ($hasEnabled): ?><td data-label="Enabled"><?= $row['enabled'] ? 'Yes' : 'No' ?></td><?php endif; ?>
        <td class="actions">
          <a class="btn btn-small btn-quiet" href="<?= e(url($page, ['edit' => $row['id']])) ?>"><?= $hasDescription ? 'Edit' : 'Rename' ?></a>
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
  <?php if (!$rows): ?><tr><td colspan="<?= $columnCount ?>" class="muted">Nothing here yet.</td></tr><?php endif; ?>
</table>
    <?php
    page_footer();
}
