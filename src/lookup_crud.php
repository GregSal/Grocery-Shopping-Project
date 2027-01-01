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
    $reorder = $opts['reorder'] ?? false;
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
                    $params[] = $reorder
                        ? (int)db_val($db, "SELECT COALESCE(MAX(sort_order), 0) FROM $table") + 1
                        : (int)($_POST['sort_order'] ?? 0);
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
                if ($hasSort && !$reorder) {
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
            } elseif ($action === 'reorder' && $reorder) {
                $input = $_POST['ordered_ids'] ?? '';
                $ids = is_string($input) ? json_decode($input, true) : null;
                if (!is_array($ids) || !array_is_list($ids)
                    || array_filter($ids, static fn($id) => !is_string($id) || !ctype_digit($id) || (int)$id < 1)) {
                    flash('error', 'Could not reorder categories. Please try again.');
                } else {
                    $ids = array_map('intval', $ids);
                    $db->beginTransaction();
                    $existing = array_map(
                        static fn(array $row): int => (int)$row['id'],
                        db_all($db, "SELECT id FROM $table FOR UPDATE")
                    );
                    $sortedIds = $ids;
                    sort($sortedIds);
                    sort($existing);
                    if ($sortedIds !== $existing || count($ids) !== count(array_unique($ids))) {
                        $db->rollBack();
                        flash('error', 'Categories changed. Please try reordering again.');
                    } else {
                        foreach ($ids as $position => $id) {
                            db_exec($db, "UPDATE $table SET sort_order = ? WHERE id = ?", [$position + 1, $id]);
                        }
                        $db->commit();
                        flash('ok', 'Category order saved.');
                    }
                }
            }
        } catch (PDOException $ex) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            flash('error', str_contains($ex->getMessage(), 'Duplicate')
                ? 'That name is already in use.'
                : 'Database error: ' . $ex->getMessage());
        }
        redirect($page);
    }

    $order = $hasSort ? 'sort_order, name' : 'name';
    $rows = db_all($db, "SELECT * FROM $table ORDER BY $order");
    $editId = ($_GET['edit'] ?? '') !== '' ? (int)$_GET['edit'] : null;
    $columnCount = 2 + (int)($hasSort && !$reorder) + (int)$reorder + (int)$hasDescription + (int)$hasEnabled;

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
    <?php if ($hasSort && !$reorder): ?>
      <div><label>Sort order</label><input type="number" name="sort_order" value="0" style="max-width:6rem;"></div>
    <?php endif; ?>
    <?php if ($hasEnabled): ?>
      <div><label><input type="checkbox" name="enabled" value="1" checked> Enabled</label></div>
    <?php endif; ?>
    <div><button type="submit">Add</button></div>
  </form>
</div>

<?php if ($reorder && $editId === null && count($rows) > 1): ?>
  <p class="muted small">Drag a handle to reorder categories, or focus it and use the arrow keys.</p>
  <form method="post" id="category-reorder-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="reorder">
    <input type="hidden" name="ordered_ids">
  </form>
<?php endif; ?>
<table class="grid mobile-card-table" style="max-width: <?= $hasDescription ? '52rem' : '36rem' ?>;"<?= $reorder && $editId === null && count($rows) > 1 ? ' data-category-order' : '' ?>>
  <tr class="mobile-card-head"><?php if ($reorder): ?><th>Move</th><?php endif; ?><th>Name</th><?php if ($hasDescription): ?><th>Description</th><?php endif; ?><?php if ($hasSort && !$reorder): ?><th>Sort</th><?php endif; ?><?php if ($hasEnabled): ?><th>Enabled</th><?php endif; ?><th></th></tr>
  <?php foreach ($rows as $row): ?>
    <?php if ($editId === (int)$row['id']): ?>
      <tr>
        <?php if ($reorder): ?><td></td><?php endif; ?>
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
        <?php if ($hasSort && !$reorder): ?>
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
      <tr<?= $reorder ? ' class="category-order-row" data-category-id="' . (int)$row['id'] . '"' : '' ?>>
        <?php if ($reorder): ?>
          <td><?php if ($editId === null && count($rows) > 1): ?>
            <button type="button" class="route-drag-handle btn-small btn-quiet"
                    aria-label="Move <?= e($row['name']) ?>; drag or use arrow keys"
                    title="Drag or use arrow keys to reorder">☰</button>
          <?php endif; ?></td>
        <?php endif; ?>
        <td data-label="Name"><?= e($row['name']) ?></td>
        <?php if ($hasDescription): ?><td data-label="Description"><?= e($row['description'] ?? '') ?></td><?php endif; ?>
        <?php if ($hasSort && !$reorder): ?><td data-label="Sort"><?= (int)$row['sort_order'] ?></td><?php endif; ?>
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
