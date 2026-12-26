<?php
declare(strict_types=1);

require_once __DIR__ . '/database_objects.php';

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
    if (!$tables) {
        throw new RuntimeException('Template database has no tables.');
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

function with_database_lock(callable $operation): mixed
{
    $auth = auth_db();
    $lock = 'grocery_attach_' . substr(hash('sha256', config()['auth_db']), 0, 40);
    if ((int)db_val($auth, 'SELECT GET_LOCK(?, 30)', [$lock]) !== 1) {
        throw new RuntimeException('Database management is busy. Please try again.');
    }
    try {
        return $operation();
    } finally {
        if ((int)db_val($auth, 'SELECT RELEASE_LOCK(?)', [$lock]) !== 1) {
            error_log('Could not release the database management lock.');
        }
    }
}

function database_identity(PDO $db): string
{
    $row = $db->query('SELECT @@hostname AS host, @@port AS port, DATABASE() AS name')->fetch();
    $connection = strtolower((string)$db->getAttribute(PDO::ATTR_CONNECTION_STATUS));
    $host = rtrim(explode(' via ', $connection, 2)[0], '.');
    $address = gethostbyname($host);
    if (in_array($address, ['localhost', '127.0.0.1', '::1'], true)) {
        $address = 'loopback';
    }
    // The endpoint distinguishes separate servers with identical @@hostname values.
    return $address . '/' . strtolower($row['host']) . ':' . $row['port'] . '/' . $row['name'];
}

function registered_database_connection(array $row): PDO
{
    return db_connect($row['db_name'], $row['db_host'], $row['db_user'], $row['db_pass'],
        isset($row['db_port']) ? (int)$row['db_port'] : null);
}

/** Resolve aliases through the server, so different credentials still identify one database. */
function registered_database_rows(PDO $target): array
{
    $name = $target->query('SELECT DATABASE()')->fetchColumn();
    $identity = database_identity($target);
    $rows = db_all(auth_db(), 'SELECT * FROM accounts WHERE db_name = ?', [$name]);
    return array_values(array_filter($rows, static function (array $row) use ($identity): bool {
        return database_identity(registered_database_connection($row)) === $identity;
    }));
}

function database_protected(PDO $target): bool
{
    $name = strtolower((string)$target->query('SELECT DATABASE()')->fetchColumn());
    if (in_array($name, ['mysql', 'information_schema', 'performance_schema', 'sys'], true)) {
        return true;
    }
    $identity = database_identity($target);
    return $identity === database_identity(auth_db()) || $identity === database_identity(template_db());
}

function database_has_login(array $row): bool
{
    return $row['name'] !== null || $row['password_hash'] !== null;
}

/**
 * Create a new account. In attach mode, an empty $dbOverrides claims a
 * reserved database; otherwise it supplies db_name/db_host/db_user/db_pass.
 * Returns the new account id.
 */
function create_account(string $name, string $password, array $dbOverrides = [], bool $imported = false): int
{
    return with_database_lock(static fn(): int => create_account_with_lock($name, $password, $dbOverrides, $imported));
}

function create_account_with_lock(string $name, string $password, array $dbOverrides, bool $imported = false): int
{
    $cfg = config();
    $auth = auth_db();

    if (db_row($auth, 'SELECT id FROM accounts WHERE name = ?', [$name]) !== null) {
        throw new RuntimeException('An account with that name already exists.');
    }

    if (!in_array($cfg['provision_mode'], ['auto', 'attach'], true)) {
        throw new RuntimeException('Invalid database provisioning mode.');
    }

    if ($dbOverrides === []) {
        $reserved = null;
        foreach (db_all($auth,
            "SELECT * FROM accounts WHERE name IS NULL AND password_hash IS NULL
             AND db_name <> '' AND database_state = 'ready' ORDER BY id") as $candidate) {
            try {
                $connection = registered_database_connection($candidate);
                $related = registered_database_rows($connection);
                $protected = database_protected($connection);
                $blank = admin_database_empty($connection);
            } catch (PDOException $ex) {
                error_log('Reserved database inspection failed for registry ID ' . (int)$candidate['id']
                    . ' (SQLSTATE ' . $ex->getCode() . ').');
                db_exec($auth, "UPDATE accounts SET database_state = 'error' WHERE id = ?", [$candidate['id']]);
                continue;
            }
            if ($protected || !$blank || array_filter($related, 'database_has_login')
                || array_filter($related, static fn(array $r): bool => $r['database_state'] !== 'ready')) {
                continue;
            }
            $reserved = $candidate;
            break;
        }
        if ($reserved === null && $cfg['provision_mode'] === 'attach') {
            throw new RuntimeException('No reserved databases are available. Please contact the administrator.');
        }
    }

    if (isset($reserved)) {
        $auth->beginTransaction();
        try {
            db_exec($auth,
                'UPDATE accounts SET name = ?, password_hash = ?, created_at = NOW() WHERE id = ?',
                [$name, password_hash($password, PASSWORD_DEFAULT), $reserved['id']]);
            $target = registered_database_connection($reserved);
            provision_account_db($target);
            $auth->commit();
            return (int)$reserved['id'];
        } catch (Throwable $ex) {
            if ($auth->inTransaction()) {
                $auth->rollBack();
            }
            db_exec($auth, "UPDATE accounts SET database_state = 'error' WHERE id = ?", [$reserved['id']]);
            throw $ex;
        }
    }

    if ($cfg['provision_mode'] === 'auto' && !$imported) {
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
        $host = $user = $pass = $port = null;
    } elseif ($cfg['provision_mode'] === 'attach' || $imported) {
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
        $port = db_optional_port($dbOverrides['db_port'] ?? null);
        $target = db_connect($dbName, $host, $user, $pass, $port);
    } else {
        throw new RuntimeException('Invalid database provisioning mode.');
    }

    if (database_protected($target)) {
        throw new RuntimeException('This database is protected.');
    }
    $related = registered_database_rows($target);
    if (array_filter($related, static fn(array $r): bool => $r['database_state'] !== 'ready')) {
        throw new RuntimeException('This database is unavailable pending administrator recovery.');
    }
    if ($imported) {
        $blank = admin_database_empty($target);
        if ($blank && array_filter($related, 'database_has_login')) {
            throw new RuntimeException('A database linked to an account cannot be initialized.');
        }
        if (!$blank) {
            require_once __DIR__ . '/account_lib.php';
            account_verify_household_schema($target);
        }
    }

    $copying = false;
    try {
        if ($imported ? $blank : ($cfg['provision_mode'] === 'auto' || !$target->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN))) {
            $copying = true;
            provision_account_db($target);
        }
        db_exec($auth,
            'INSERT INTO accounts (name, password_hash, db_name, db_host, db_user, db_pass, db_port, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
            [$name, password_hash($password, PASSWORD_DEFAULT), $dbName, $host, $user, $pass, $port]);
    } catch (Throwable $ex) {
        if ($copying) {
            db_exec($auth, "INSERT INTO accounts
                (db_name, db_host, db_user, db_pass, db_port, database_state, created_at)
                VALUES (?, ?, ?, ?, ?, 'error', NOW())", [$dbName, $host, $user, $pass, $port]);
        }
        throw $ex;
    }
    return (int)$auth->lastInsertId();
}
