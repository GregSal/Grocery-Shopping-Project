<?php
declare(strict_types=1);

require_once __DIR__ . '/../shop_lib.php';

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
    if ($action === 'move_item') {
        header('Content-Type: application/json');
        $storeInput = $_GET['store'] ?? '';
        $lineInput = $_POST['list_item_id'] ?? '';
        $destination = $_POST['destination'] ?? '';
        $newSectionName = $_POST['new_section_name'] ?? '';
        if ($list === null || !is_string($storeInput) || !ctype_digit($storeInput)
            || !is_string($lineInput) || !ctype_digit($lineInput)
            || !is_string($destination) || !is_string($newSectionName)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'Invalid location request.']);
            exit;
        }
        try {
            shop_move_item($db, (int)$list['id'], (int)$storeInput, (int)$lineInput,
                $destination, $newSectionName, ($_POST['create_item'] ?? '') === '1',
                ($_POST['use_existing'] ?? '') === '1');
            echo json_encode(['ok' => true]);
        } catch (DomainException $ex) {
            http_response_code(400);
            $existingItem = $ex->getMessage() === 'existing_item';
            echo json_encode([
                'ok' => false,
                'code' => $existingItem ? 'existing_item' : 'invalid',
                'message' => $existingItem ? 'An item with that name already exists.' : $ex->getMessage(),
            ]);
        } catch (PDOException $ex) {
            error_log('Shop location update failed: ' . $ex->getMessage());
            http_response_code(500);
            echo json_encode(['ok' => false, 'message' => 'Could not save the location. Please try again.']);
        }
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
$showUnplaced = ($_GET['show_unplaced'] ?? '1') === '1';
$showChecked = ($_GET['show_checked'] ?? '1') === '1';
if ($storeId === null && count($stores) === 1) {
    $storeId = (int)$stores[0]['id'];
}
$store = $storeId !== null
    ? db_row($db, 'SELECT * FROM stores WHERE id = ?', [$storeId])
    : null;
$storeSections = $store !== null
    ? db_all($db, 'SELECT id, name FROM store_sections WHERE store_id = ? ORDER BY sort_order, id', [$storeId])
    : [];

$sections = [];
$remainingItemCount = 0;
if ($list !== null && $store !== null) {
    $rows = db_all($db,
        'SELECT sli.id, sli.item_id, sli.state, sli.qty_text, sli.details,
                COALESCE(i.name, sli.name_text) AS display_name,
                ss.id AS section_id, ss.name AS section_name, ss.sort_order AS section_order
         FROM shopping_list_items sli
         LEFT JOIN items i ON i.id = sli.item_id
         LEFT JOIN item_placements ip ON ip.item_id = sli.item_id AND ip.store_id = ?
         LEFT JOIN store_sections ss ON ss.id = ip.section_id
         WHERE sli.list_id = ? AND sli.state IN (\'needed\', \'in_cart\')
         ORDER BY ss.sort_order IS NULL, ss.sort_order, display_name',
        [$storeId, (int)$list['id']]);
    $remainingItemCount = count($rows);
    foreach ($rows as $row) {
        if ((!$showUnplaced && $row['section_name'] === null)
            || (!$showChecked && $row['state'] === 'in_cart')) {
            continue;
        }
        $sectionKey = $row['section_id'] !== null ? (string)$row['section_id'] : 'unplaced';
        if (!isset($sections[$sectionKey])) {
            $sections[$sectionKey] = [
                'name' => $row['section_name'] ?? '— elsewhere / not placed —',
                'rows' => [],
            ];
        }
        $sections[$sectionKey]['rows'][] = $row;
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
    <div>
      <input type="hidden" name="show_unplaced" value="0">
      <label>
        <input type="checkbox" name="show_unplaced" value="1" <?= $showUnplaced ? 'checked' : '' ?>>
        Display items not placed
      </label>
    </div>
    <div>
      <input type="hidden" name="show_checked" value="0">
      <label>
        <input type="checkbox" id="shop-show-checked" name="show_checked" value="1" <?= $showChecked ? 'checked' : '' ?>>
        Display checked items
      </label>
    </div>
  </form>
  <?php if (!$stores): ?>
    <p class="muted">No stores defined. <a href="<?= e(url('stores')) ?>">Add a store and its route →</a></p>
  <?php endif; ?>
</div>

<?php if ($store !== null): ?>
  <?php $csrf = csrf_token(); $postUrl = url('shop', ['store' => $storeId]); ?>
  <div class="card" id="shop-no-visible-items" <?= $sections ? 'hidden' : '' ?>>
    <p class="muted">
      <?= $remainingItemCount > 0
        ? 'No items match the current display options.'
        : 'Nothing to buy — the list is empty.' ?>
    </p>
  </div>
  <?php foreach ($sections as $sectionKey => $section): ?>
    <div class="shop-section" data-section-id="<?= e((string)$sectionKey) ?>">
      <h2><?= e($section['name']) ?></h2>
      <?php foreach ($section['rows'] as $row): ?>
        <div class="shop-item <?= $row['state'] === 'in_cart' ? 'in-cart' : '' ?>"
             data-id="<?= (int)$row['id'] ?>" data-csrf="<?= e($csrf) ?>" data-url="<?= e($postUrl) ?>"
             data-ad-hoc="<?= $row['item_id'] === null ? '1' : '0' ?>">
          <button type="button" class="shop-drag-handle btn-quiet" aria-label="Drag <?= e($row['display_name']) ?> to another location" title="Drag to another visible location">☰</button>
          <label class="shop-item-label">
            <input type="checkbox" <?= $row['state'] === 'in_cart' ? 'checked' : '' ?>>
            <span class="name"><?= e($row['display_name']) ?>
              <?php if ($row['details'] !== null && $row['details'] !== ''): ?>
                <span class="shop-details"><?= e($row['details']) ?></span>
              <?php endif; ?>
            </span>
          </label>
          <span class="qty"><?= e($row['qty_text'] ?? '') ?></span>
          <details class="shop-location">
            <summary aria-label="Change location for <?= e($row['display_name']) ?>">Location</summary>
            <div class="shop-location-menu">
              <label for="shop-location-<?= (int)$row['id'] ?>">Move to</label>
              <select id="shop-location-<?= (int)$row['id'] ?>" data-shop-destination>
                <option value="unplaced" <?= $sectionKey === 'unplaced' ? 'selected' : '' ?>>Not placed</option>
                <?php foreach ($storeSections as $storeSection): ?>
                  <option value="<?= (int)$storeSection['id'] ?>" <?= (string)$sectionKey === (string)$storeSection['id'] ? 'selected' : '' ?>><?= e($storeSection['name']) ?></option>
                <?php endforeach; ?>
                <option value="new">Create new location…</option>
              </select>
              <div data-shop-new-location hidden>
                <label for="shop-new-location-<?= (int)$row['id'] ?>">New location name</label>
                <input type="text" id="shop-new-location-<?= (int)$row['id'] ?>" maxlength="80">
              </div>
              <button type="button" data-shop-move>Move</button>
            </div>
          </details>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>

  <?php if ($remainingItemCount > 0): ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="finish">
      <p><button type="submit" data-confirm="Finish shopping and close this list?">✅ Done shopping</button></p>
    </form>
  <?php endif; ?>
<?php endif; ?>

<?php endif;
page_footer();
