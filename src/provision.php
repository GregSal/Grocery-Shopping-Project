<?php
declare(strict_types=1);

/**
 * Account database provisioning: copy the template database's schema and
 * seed rows into a new per-account database.
 *
 * Works in two modes (config 'provision_mode'):
 *  - 'auto':   the target database is created here (local LAMPP, or any host
 *              whose DB user may CREATE DATABASE).
 *  - 'attach': the target database already exists and is empty (IONOS:
 *              databases are created in the control panel, each with its own
 *              credentials, which are stored on the account row).
 *
 * Schema and data are streamed through PHP (SHOW CREATE TABLE + row copies)
 * so the template and target may live on different hosts/credentials.
 */

/** Tables are copied in dependency order; SHOW TABLES order is alphabetical,
 *  so FK checks are disabled on the target during the copy instead. */
function provision_account_db(PDO $target, ?PDO $template = null): void
{
    $cfg = config();
    $template = $template ?: db_connect($cfg['template_db']);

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
 * Create a new account: provisions its database and inserts the auth row.
 * $dbOverrides supplies db_name/db_host/db_user/db_pass in attach mode.
 * Returns the new account id.
 */
function create_account(string $name, string $password, array $dbOverrides = []): int
{
    $cfg  = config();
    $auth = auth_db();

    if (db_row($auth, 'SELECT id FROM accounts WHERE name = ?', [$name]) !== null) {
        throw new RuntimeException('An account with that name already exists.');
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
    } else {
        // attach mode: database pre-created externally (IONOS control panel)
        $dbName = trim((string)($dbOverrides['db_name'] ?? ''));
        if ($dbName === '') {
            throw new RuntimeException('A pre-created database name is required.');
        }
        $host = $dbOverrides['db_host'] ?? null;
        $user = $dbOverrides['db_user'] ?? null;
        $pass = $dbOverrides['db_pass'] ?? null;
        $target = db_connect($dbName, $host, $user, $pass);
    }

    provision_account_db($target);

    $stmt = $auth->prepare(
        'INSERT INTO accounts (name, password_hash, db_name, db_host, db_user, db_pass, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())'
    );
    $stmt->execute([$name, password_hash($password, PASSWORD_DEFAULT), $dbName, $host, $user, $pass]);
    return (int)$auth->lastInsertId();
}
