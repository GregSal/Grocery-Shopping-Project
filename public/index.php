<?php
declare(strict_types=1);

/**
 * Front controller. All requests go through index.php?p=<page>.
 */

require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/provision.php';
require __DIR__ . '/../src/layout.php';

session_boot();

$pages = [
    // page id => [file, requires login]
    'home'          => ['home.php', true],
    'login'         => ['login.php', false],
    'logout'        => ['logout.php', false],
    'signup'        => ['signup.php', false],
    'account'       => ['account.php', true],
    'menu'          => ['menu.php', true],
    'list'          => ['list.php', true],
    'preview'       => ['list.php', true],
    'shop'          => ['shop.php', true],
    'recipes'       => ['recipes.php', true],
    'recipe'        => ['recipe_edit.php', true],
    'items'         => ['items.php', true],
    'categories'    => ['categories.php', true],
    'tags'          => ['tags.php', true],
    'stores'        => ['stores.php', true],
    'store'         => ['store_edit.php', true],
    'people'        => ['people.php', true],
];

$page = $_GET['p'] ?? 'home';
if ($page !== 'account') {
    unset($_SESSION['account_access']);
}
if (!isset($pages[$page])) {
    http_response_code(404);
    $page = 'home';
    if (current_account() === null) {
        redirect('login');
    }
}

[$file, $needsLogin] = $pages[$page];
if ($needsLogin) {
    $account = require_login();
    if ($page !== 'account' && $account['db_name'] === '') {
        flash('error', 'Connect a household database before using the app.');
        redirect('account');
    }
}

require __DIR__ . '/../src/pages/' . $file;
