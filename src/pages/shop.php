<?php
declare(strict_types=1);

$db = account_db();

$list = db_row($db, "SELECT * FROM shopping_lists WHERE status <> 'done' ORDER BY id DESC LIMIT 1");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    if ($list !== null && $action === 'toggle_cart') {
        // Called via fetch() from the checkbox — returns JSON.
        db_exec($db,
            "UPDATE shopping_list_items SET state = ? WHERE id = ? AND list_id = ? AND state IN ('needed','in_cart')",
            [
                ($_POST['in_cart'] ?? '0') === '1' ? 'in_cart' : 'needed',
                (int)($_POST['list_item_id'] ?? 0),
                (int)$list['id'],
            ]);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }
    if ($list !== null && $action === 'finish') {
        db_exec($db, "UPDATE shopping_lists SET status = 'done' WHERE id = ?", [(int)$list['id']]);
        flash('ok', 'Shopping done — list closed.');
        redirect('home');
    }
    redirect('shop');
}

$stores = db_all($db, 'SELECT * FROM stores ORDER BY sort_order, name');
$storeId = ($_GET['store'] ?? '') !== '' ? (int)$_GET['store'] : null;
if ($storeId === null && count($stores) === 1) {
    $storeId = (int)$stores[0]['id'];
}
$store = $storeId !== null
    ? db_row($db, 'SELECT * FROM stores WHERE id = ?', [$storeId])
    : null;

$sections = [];
if ($list !== null && $store !== null) {
    $rows = db_all($db,
        'SELECT sli.id, sli.state, sli.qty, sli.unit, sli.qty_text, sli.details,
                COALESCE(i.name, sli.name_text) AS display_name,
                ss.name AS section_name, ss.sort_order AS section_order
         FROM shopping_list_items sli
         LEFT JOIN items i ON i.id = sli.item_id
         LEFT JOIN item_placements ip ON ip.item_id = sli.item_id AND ip.store_id = ?
         LEFT JOIN store_sections ss ON ss.id = ip.section_id
         WHERE sli.list_id = ? AND sli.state IN (\'needed\', \'in_cart\')
         ORDER BY ss.sort_order IS NULL, ss.sort_order, display_name',
        [$storeId, (int)$list['id']]);
    foreach ($rows as $row) {
        $sections[$row['section_name'] ?? '— elsewhere / not placed —'][] = $row;
    }
}

page_header('Shop', 'shop');

if ($list === null): ?>
  <div class="card">
    <p>No open shopping list. <a href="<?= e(url('list')) ?>">Build one first →</a></p>
  </div>
<?php else: ?>

<div class="card">
  <form method="get" class="form-row" data-autosubmit>
    <input type="hidden" name="p" value="shop">
    <div>
      <label for="store">Store</label>
      <select name="store" id="store">
        <option value="">— choose a store —</option>
        <?php foreach ($stores as $s): ?>
          <option value="<?= $s['id'] ?>" <?= $storeId === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </form>
  <?php if (!$stores): ?>
    <p class="muted">No stores defined. <a href="<?= e(url('stores')) ?>">Add a store and its route →</a></p>
  <?php endif; ?>
</div>

<?php if ($store !== null): ?>
  <?php $csrf = csrf_token(); $postUrl = url('shop', ['store' => $storeId]); ?>
  <?php if (!$sections): ?>
    <div class="card"><p class="muted">Nothing to buy — the list is empty.</p></div>
  <?php endif; ?>
  <?php foreach ($sections as $sectionName => $rows): ?>
    <div class="shop-section">
      <h2><?= e((string)$sectionName) ?></h2>
      <?php foreach ($rows as $row): ?>
        <label class="shop-item <?= $row['state'] === 'in_cart' ? 'in-cart' : '' ?>"
               data-id="<?= $row['id'] ?>" data-csrf="<?= e($csrf) ?>" data-url="<?= e($postUrl) ?>">
          <input type="checkbox" <?= $row['state'] === 'in_cart' ? 'checked' : '' ?>>
          <span class="name"><?= e($row['display_name']) ?>
            <?php if ($row['details'] !== null && $row['details'] !== ''): ?>
              <span class="shop-details"><?= e($row['details']) ?></span>
            <?php endif; ?>
          </span>
          <span class="qty"><?= e(format_qty($row['qty'] !== null ? (float)$row['qty'] : null, $row['unit'], $row['qty_text'])) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>

  <?php if ($sections): ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="finish">
      <p><button type="submit" data-confirm="Finish shopping and close this list?">✅ Done shopping</button></p>
    </form>
  <?php endif; ?>
<?php endif; ?>

<?php endif;
page_footer();
