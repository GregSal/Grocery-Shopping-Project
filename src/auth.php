<?php
declare(strict_types=1);

function account_password_hash(string $password): string
{
    // Prehash before bcrypt so passwords longer than 72 bytes remain distinct.
    return '$grocery-sha256$' . password_hash(base64_encode(hash('sha256', $password, true)), PASSWORD_DEFAULT);
}

function account_password_verify(string $password, string $hash): bool
{
    $prefix = '$grocery-sha256$';
    if (str_starts_with($hash, $prefix)) {
        return password_verify(base64_encode(hash('sha256', $password, true)), substr($hash, strlen($prefix)));
    }
    return password_verify($password, $hash);
}

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $cfg = config();
    session_name($cfg['session_name']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => ($cfg['base_url'] === '' ? '/' : $cfg['base_url']),
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

/** The logged-in account row, or null. Cached per request. */
function current_account(): ?array
{
    static $account = false;
    if ($account === false) {
        $id = $_SESSION['account_id'] ?? null;
        $account = $id === null
            ? null
            : db_row(auth_db(), 'SELECT * FROM accounts WHERE id = ? AND name IS NOT NULL AND password_hash IS NOT NULL', [$id]);
    }
    return $account;
}

/** Require a logged-in account; redirects to login otherwise. */
function require_login(): array
{
    $account = current_account();
    if ($account === null) {
        redirect('login');
    }
    return $account;
}

/** Attempt login; returns true on success. */
function login(string $name, string $password): bool
{
    $account = db_row(auth_db(), 'SELECT * FROM accounts WHERE name = ?', [$name]);
    if ($account === null || $account['password_hash'] === null || !account_password_verify($password, $account['password_hash'])) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['account_id'] = (int)$account['id'];
    return true;
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}
