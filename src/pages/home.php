<?php
declare(strict_types=1);

$db = account_db();

$recipeCount = (int)db_val($db, 'SELECT COUNT(*) FROM recipes WHERE active = 1');
$itemCount   = (int)db_val($db, 'SELECT COUNT(*) FROM items WHERE active = 1');
$storeCount  = (int)db_val($db, 'SELECT COUNT(*) FROM stores');
$openList    = db_row($db, "SELECT * FROM shopping_lists WHERE status <> 'done' ORDER BY id DESC LIMIT 1");

page_header('Home', 'home');
?>
<div class="card">
  <h2>Quick start</h2>
  <div class="actions">
    <a class="btn" href="<?= e(url('menu')) ?>">📅 Plan the menu</a>
    <a class="btn" href="<?= e(url('list')) ?>">📝 Build a shopping list</a>
    <a class="btn" href="<?= e(url('shop')) ?>">🛒 Go shopping</a>
  </div>
</div>

<div class="card">
  <h2>At a glance</h2>
  <ul>
    <li><a href="<?= e(url('recipes')) ?>"><?= $recipeCount ?> active recipe<?= $recipeCount === 1 ? '' : 's' ?></a></li>
    <li><a href="<?= e(url('items')) ?>"><?= $itemCount ?> grocery item<?= $itemCount === 1 ? '' : 's' ?></a></li>
    <li><a href="<?= e(url('stores')) ?>"><?= $storeCount ?> store<?= $storeCount === 1 ? '' : 's' ?></a></li>
    <?php if ($openList): ?>
      <li>Open shopping list: <a href="<?= e(url('list', ['id' => $openList['id']])) ?>"><?= e($openList['name']) ?></a>
          (<?= e($openList['status']) ?>)</li>
    <?php else: ?>
      <li class="muted">No open shopping list.</li>
    <?php endif; ?>
  </ul>
</div>

<div class="card">
  <h2>Account settings</h2>
  <div class="actions">
    <a class="btn btn-quiet" href="<?= e(url('categories')) ?>">Categories</a>
    <a class="btn btn-quiet" href="<?= e(url('tags')) ?>">Meal tags</a>
    <a class="btn btn-quiet" href="<?= e(url('people')) ?>">People</a>
  </div>
</div>
<?php
page_footer();
