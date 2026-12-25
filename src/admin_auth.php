<?php
declare(strict_types=1);

function admin_configured(): bool
{
    $cfg = config();
    return is_string($cfg['admin_username']) && $cfg['admin_username'] !== ''
        && is_string($cfg['admin_password_hash'])
        && (password_get_info($cfg['admin_password_hash'])['algo'] ?? null) !== null
        && $cfg['admin_session_name'] !== $cfg['session_name'];
}

function admin_session_boot(): void
{
    $cfg = config();
    session_name($cfg['admin_session_name']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => rtrim($cfg['base_url'], '/') . '/admin.php',
        'httponly' => true,
        'samesite' => 'Strict',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
}

function admin_authenticated(): bool
{
    $cfg = config();
    $identity = hash('sha256', $cfg['admin_username'] . "\0" . $cfg['admin_password_hash']);
    return admin_configured() && isset($_SESSION['admin_identity'])
        && is_string($_SESSION['admin_identity'])
        && hash_equals($identity, $_SESSION['admin_identity']);
}

function require_admin(): void
{
    if (!admin_authenticated()) {
        redirect('login');
    }
}

function admin_login(string $username, string $password): bool
{
    if (!admin_configured()) {
        return false;
    }
    $db = auth_db();
    $key = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    db_exec($db, 'DELETE FROM admin_login_attempts WHERE expires_at <= NOW()');
    // The upsert serializes concurrent attempts from the same client.
    db_exec($db, 'INSERT INTO admin_login_attempts (client_key, failures, expires_at)
        VALUES (?, 0, DATE_ADD(NOW(), INTERVAL 15 MINUTE))
        ON DUPLICATE KEY UPDATE client_key = VALUES(client_key)', [$key]);
    $db->beginTransaction();
    try {
        $attempt = db_row($db, 'SELECT failures FROM admin_login_attempts WHERE client_key = ? FOR UPDATE', [$key]);
        if ((int)$attempt['failures'] >= 5) {
            $db->commit();
            return false;
        }
        $cfg = config();
        $validPassword = password_verify($password, $cfg['admin_password_hash']);
        if (!hash_equals($cfg['admin_username'], $username) || !$validPassword) {
            db_exec($db, 'UPDATE admin_login_attempts SET failures = failures + 1 WHERE client_key = ?', [$key]);
            $db->commit();
            return false;
        }
        db_exec($db, 'DELETE FROM admin_login_attempts WHERE client_key = ?', [$key]);
        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $ex;
    }
    session_regenerate_id(true);
    $_SESSION = ['admin_identity' => hash('sha256', $cfg['admin_username'] . "\0" . $cfg['admin_password_hash'])];
    return true;
}

function admin_page_header(string $title, string $active = ''): void
{
    $management = ['databases' => 'Databases', 'accounts' => 'Accounts', 'shopping-lists' => 'Shopping lists'];
    $template = [
        'items' => 'Items', 'recipes' => 'Recipes', 'stores' => 'Stores',
        'categories' => 'Categories', 'tags' => 'Meal tags', 'people' => 'People',
        'seasons' => 'Seasons', 'complexity' => 'Meal complexity',
        'meal-times' => 'Meal times', 'menu' => 'Menu/settings',
    ];
    if (isset($template[$GLOBALS['page'] ?? ''])) {
        $active = $GLOBALS['page'];
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> - Grocery administration</title>
<link rel="stylesheet" href="<?= e(rtrim(config()['base_url'], '/')) ?>/assets/css/app.css?v=<?= (int)filemtime(__DIR__ . '/../public/assets/css/app.css') ?>">
</head>
<body>
<header class="topbar"><a class="brand" href="<?= e(url('databases')) ?>">Grocery administration</a>
<?php if (admin_authenticated()): ?>
<form method="post" action="<?= e(url('logout')) ?>" class="inline-form"><?= csrf_field() ?><button>Log out</button></form>
<?php endif; ?>
</header>
<main class="content">
<?php if (admin_authenticated()): ?>
<?php foreach (['Household administration' => $management, 'Template database' => $template] as $label => $links): ?>
<nav aria-label="<?= e($label) ?>"><strong><?= e($label) ?></strong><div class="week-tabs">
<?php foreach ($links as $page => $text): ?>
<a href="<?= e(url($page)) ?>" class="<?= $active === $page ? 'active' : '' ?>" <?= $active === $page ? 'aria-current="page"' : '' ?>><?= e($text) ?></a>
<?php endforeach; ?>
</div></nav>
<?php endforeach; ?>
<?php endif; ?>
<?php foreach (take_flashes() as $f): ?>
<div class="flash flash-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
<?php endforeach; ?>
<h1><?= e($title) ?></h1>
<?php if (isset($GLOBALS['template_editor_db'])): ?>
<p class="flash">Editing the template database. Changes affect future accounts only, not existing households.</p>
<?php endif; ?>
<?php
}
