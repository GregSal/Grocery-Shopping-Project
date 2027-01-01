<?php
declare(strict_types=1);

/** Render the page header. Call page_footer() after the page body. */
function page_header(string $title, string $active = ''): void
{
    if (defined('GROCERY_ADMIN') && GROCERY_ADMIN) {
        admin_page_header($title, $active);
        return;
    }
    $account = current_account();
    $nav = [
        'menu'    => 'Menu',
        'list'    => 'List',
        'preview' => 'Preview',
        'shop'    => 'Shop',
        'recipes' => 'Recipes',
        'items'   => 'Items',
        'stores'  => 'Stores',
    ];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> — Grocery</title>
<link rel="stylesheet" href="<?= e(rtrim(config()['base_url'], '/')) ?>/assets/css/app.css?v=<?= (int)filemtime(__DIR__ . '/../public/assets/css/app.css') ?>">
</head>
<body>
<header class="topbar">
  <a class="brand" href="<?= e(url('')) ?>">🛒 Grocery</a>
  <?php if ($account !== null): ?>
  <nav class="mainnav" aria-label="Main navigation">
    <?php foreach ($nav as $page => $label): ?>
      <a href="<?= e(url($page)) ?>" class="<?= $page === $active ? 'active' : '' ?>"
         <?= $page === $active ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="account">
    <a href="<?= e(url('account')) ?>" <?= $active === 'account' ? 'aria-current="page"' : '' ?>>Account: <span class="account-name"><?= e($account['name']) ?></span></a>
    <a href="<?= e(url('logout')) ?>">Log out</a>
  </div>
  <details class="mobile-menu">
    <summary>&#9776; Menu</summary>
    <nav class="mainnav mobile-nav" aria-label="Main navigation">
      <?php foreach ($nav as $page => $label): ?>
        <a href="<?= e(url($page)) ?>" class="<?= $page === $active ? 'active' : '' ?>"
           <?= $page === $active ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
      <a href="<?= e(url('account')) ?>" <?= $active === 'account' ? 'aria-current="page"' : '' ?>>Account: <?= e($account['name']) ?></a>
      <a href="<?= e(url('logout')) ?>">Log out</a>
    </nav>
  </details>
  <?php endif; ?>
</header>
<main class="content">
<?php foreach (take_flashes() as $f): ?>
  <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
<?php endforeach; ?>
<h1><?= e($title) ?></h1>
<?php
}

function page_footer(): void
{
    ?>
</main>
<script src="<?= e(rtrim(config()['base_url'], '/')) ?>/assets/js/app.js?v=<?= (int)filemtime(__DIR__ . '/../public/assets/js/app.js') ?>"></script>
</body>
</html>
<?php
}
