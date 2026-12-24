<?php
declare(strict_types=1);

/**
 * Account database provisioning: copy the template database's schema and
 * seed rows into a new per-account database.
 *
 * Works in two modes (config 'provision_mode'):
 *  - 'auto':   the target database is created here (local LAMPP, or any host
 *              whose DB user may CREATE DATABASE).
 *  - 'attach': use a reserved empty database or attach an explicitly supplied
 *              database (which can already contain another account's data).
 *
 * Schema and data are streamed through PHP (SHOW CREATE TABLE + row copies)
 * so the template and target may live on different hosts/credentials.
 */

/** Tables are copied in dependency order; SHOW TABLES order is alphabetical,
 *  so FK checks are disabled on the target during the copy instead. */
function provision_account_db(PDO $target, ?PDO $template = null): void
{
    $template = $template ?: template_db();

    $tables = [];
    foreach ($template->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
        if (strcasecmp($row[1], 'BASE TABLE') === 0) {
            $tables[] = $row[0];
        }
    }

    $existing = $target->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    if ($existing) {
        throw new RuntimeException('Target database is not empty.');
    }

    $target->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ($tables as $table) {
            $create = $template->query('SHOW CREATE TABLE `' . str_replace('`', '', $table) . '`')
                               ->fetch(PDO::FETCH_NUM)[1];
            $target->exec($create);
            provision_copy_rows($template, $target, $table);
        }
    } finally {
        $target->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}

function provision_copy_rows(PDO $template, PDO $target, string $table): void
{
    $quoted = '`' . str_replace('`', '', $table) . '`';
    $select = $template->query('SELECT * FROM ' . $quoted);
    $insert = null;
    while ($row = $select->fetch(PDO::FETCH_ASSOC)) {
        if ($insert === null) {
            $cols = array_map(fn($c) => '`' . str_replace('`', '', $c) . '`', array_keys($row));
            $placeholders = rtrim(str_repeat('?,', count($cols)), ',');
            $insert = $target->prepare(
                'INSERT INTO ' . $quoted . ' (' . implode(',', $cols) . ') VALUES (' . $placeholders . ')'
            );
        }
        $insert->execute(array_values($row));
    }
}

/** Derive a safe database name slug from an account name (auto mode). */
function account_db_name(string $accountName): string
{
    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $accountName));
    $slug = trim($slug, '_');
    $slug = substr($slug !== '' ? $slug : 'account', 0, 40);
    return config()['account_db_prefix'] . $slug;
}

/**
 * Create a new account. In attach mode, an empty $dbOverrides claims a
 * reserved database; otherwise it supplies db_name/db_host/db_user/db_pass.
 * Returns the new account id.
 */
function create_account(string $name, string $password, array $dbOverrides = []): int
{
    $cfg  = config();
    $auth = auth_db();

    if ($cfg['provision_mode'] === 'attach') {
        $lock = 'grocery_attach_' . substr(hash('sha256', $cfg['auth_db']), 0, 40);
        if ((int)db_val($auth, 'SELECT GET_LOCK(?, 30)', [$lock]) !== 1) {
            throw new RuntimeException('Account creation is busy. Please try again.');
        }
        try {
            return create_account_with_lock($name, $password, $dbOverrides);
        } finally {
            if ((int)db_val($auth, 'SELECT RELEASE_LOCK(?)', [$lock]) !== 1) {
                error_log('Could not release the account provisioning lock.');
            }
        }
    }

    return create_account_with_lock($name, $password, $dbOverrides);
}

function create_account_with_lock(string $name, string $password, array $dbOverrides): int
{
    $cfg = config();
    $auth = auth_db();

    if (db_row($auth, 'SELECT id FROM accounts WHERE name = ?', [$name]) !== null) {
        throw new RuntimeException('An account with that name already exists.');
    }

    if ($cfg['provision_mode'] === 'attach' && $dbOverrides === []) {
        $auth->beginTransaction();
        try {
            $reserved = db_row($auth,
                'SELECT a.* FROM accounts a
                 WHERE a.name IS NULL AND a.password_hash IS NULL AND a.db_name <> \'\'
                   AND NOT EXISTS (
                       SELECT 1 FROM accounts used
                       WHERE used.db_name = a.db_name
                         AND (used.name IS NOT NULL OR used.password_hash IS NOT NULL)
                   )
                 ORDER BY a.id LIMIT 1 FOR UPDATE');
            if ($reserved === null) {
                throw new RuntimeException('No reserved databases are available. Please contact the administrator.');
            }
            db_exec($auth,
                'UPDATE accounts SET name = ?, password_hash = ?, created_at = NOW() WHERE id = ?',
                [$name, password_hash($password, PASSWORD_DEFAULT), $reserved['id']]);
            $target = db_connect($reserved['db_name'], $reserved['db_host'], $reserved['db_user'], $reserved['db_pass']);
            provision_account_db($target);
            $auth->commit();
            return (int)$reserved['id'];
        } catch (Throwable $ex) {
            if ($auth->inTransaction()) {
                $auth->rollBack();
            }
            throw $ex;
        }
    }

    if ($cfg['provision_mode'] === 'auto') {
        $dbName = $dbOverrides['db_name'] ?? account_db_name($name);
        if (!preg_match('/^[a-z0-9_]+$/', $dbName)) {
            throw new RuntimeException('Invalid database name.');
        }
        $server = db_connect(null);
        $exists = db_val($server,
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$dbName]);
        if ($exists !== null) {
            throw new RuntimeException('Database ' . $dbName . ' already exists.');
        }
        $server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $target = db_connect($dbName);
        $host = $user = $pass = null;
    } elseif ($cfg['provision_mode'] === 'attach') {
        $dbName = trim((string)($dbOverrides['db_name'] ?? ''));
        if ($dbName === '') {
            throw new RuntimeException('A pre-created database name is required.');
        }
        if (!array_key_exists('db_pass', $dbOverrides) || $dbOverrides['db_pass'] === null) {
            throw new RuntimeException('A database password must be supplied for manual signup.');
        }
        $host = $dbOverrides['db_host'] ?? null;
        $user = $dbOverrides['db_user'] ?? null;
        $pass = $dbOverrides['db_pass'];
        $target = db_connect($dbName, $host, $user, $pass);
    } else {
        throw new RuntimeException('Invalid database provisioning mode.');
    }

    if ($cfg['provision_mode'] === 'auto' || !$target->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)) {
        provision_account_db($target);
    }

    $stmt = $auth->prepare(
        'INSERT INTO accounts (name, password_hash, db_name, db_host, db_user, db_pass, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())'
    );
    $stmt->execute([$name, password_hash($password, PASSWORD_DEFAULT), $dbName, $host, $user, $pass]);
    return (int)$auth->lastInsertId();
}
