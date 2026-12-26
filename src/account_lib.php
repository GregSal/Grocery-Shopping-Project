<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function account_input(array $input, string $key): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value)) {
        throw new DomainException('Invalid form input.');
    }
    return $value;
}

function account_verified_row(int $id, string $password): array
{
    $account = db_row(auth_db(), 'SELECT * FROM accounts WHERE id = ? AND name IS NOT NULL AND password_hash IS NOT NULL', [$id]);
    if ($account === null || !account_password_verify($password, $account['password_hash'])) {
        throw new DomainException('Current account password is incorrect.');
    }
    return $account;
}

function account_change_identity(int $id, array $input): void
{
    with_database_lock(static function () use ($id, $input): void {
        account_verified_row($id, account_input($input, 'current_password'));
        $action = account_input($input, 'action');
        if ($action === 'name') {
            $name = trim(account_input($input, 'name'));
            if (!preg_match('/^[\w .\'-]{2,80}$/u', $name)) {
                throw new DomainException('Please choose an account name (2–80 characters).');
            }
            if (db_row(auth_db(), 'SELECT id FROM accounts WHERE name = ? AND id <> ?', [$name, $id])) {
                throw new DomainException('An account with that name already exists.');
            }
            db_exec(auth_db(), 'UPDATE accounts SET name = ? WHERE id = ?', [$name, $id]);
        } elseif ($action === 'password') {
            $password = account_input($input, 'new_password');
            if ($password === '' || $password !== account_input($input, 'password_confirm')) {
                throw new DomainException('Enter a nonempty new password and matching confirmation.');
            }
            db_exec(auth_db(), 'UPDATE accounts SET password_hash = ? WHERE id = ?', [
                account_password_hash($password), $id,
            ]);
        } else {
            throw new DomainException('Unknown account action.');
        }
    });
}

function account_connection_details(array $account, array $input): array
{
    $name = trim(account_input($input, 'db_name'));
    $host = trim(account_input($input, 'db_host')) ?: null;
    $port = db_optional_port(account_input($input, 'db_port'));
    $user = trim(account_input($input, 'db_user')) ?: null;
    $replace = account_input($input, 'password_choice');
    if (!in_array($replace, ['keep', 'replace'], true) || ($replace === 'keep' && $account['db_name'] === '')) {
        throw new DomainException('Choose how to supply the database password.');
    }
    $pass = $replace === 'keep' ? $account['db_pass'] : account_input($input, 'db_pass');
    if ($name === '' || strlen($name) > 64 || preg_match('/[;=\x00-\x1f\x7f]/', $name)
        || ($host !== null && (strlen($host) > 255 || preg_match('/[;=\x00-\x20\x7f]/', $host)))
        || ($user !== null && (strlen($user) > 64 || preg_match('/[\x00-\x1f\x7f]/', $user)))
        || ($pass !== null && strlen($pass) > 255)) {
        throw new DomainException('Invalid database connection details.');
    }
    return ['db_name' => $name, 'db_host' => $host, 'db_user' => $user, 'db_pass' => $pass, 'db_port' => $port];
}

/** Ignore only the current account's stale connection when repairing its settings. */
function account_target_rows(PDO $target, int $accountId): array
{
    $identity = database_identity($target);
    $name = $target->query('SELECT DATABASE()')->fetchColumn();
    $related = [];
    foreach (db_all(auth_db(), 'SELECT * FROM accounts WHERE db_name = ?', [$name]) as $row) {
        try {
            if (database_identity(registered_database_connection($row)) === $identity) {
                $related[] = $row;
            }
        } catch (PDOException $ex) {
            if ((int)$row['id'] !== $accountId) {
                throw $ex;
            }
            error_log('Current account database connection could not be inspected (SQLSTATE ' . $ex->getCode() . ').');
        }
    }
    return $related;
}

function account_verify_household_schema(PDO $target): void
{
    $template = template_db();
    $normalize = static fn(string $type): string => strtolower((string)preg_replace(
        '/\b(tinyint|smallint|mediumint|int|bigint)\(\d+\)/i', '$1', $type
    ));
    $targetTables = [];
    foreach ($target->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
        if (strcasecmp($row[1], 'BASE TABLE') === 0) {
            $targetTables[$row[0]] = true;
        }
    }
    $tableCount = 0;
    foreach ($template->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
        if (strcasecmp($row[1], 'BASE TABLE') !== 0) {
            continue;
        }
        $tableCount++;
        $table = $row[0];
        if (!isset($targetTables[$table])) {
            throw new DomainException('The database does not have the required household schema.');
        }
        $quoted = admin_quote_identifier($table);
        $expected = $template->query('SHOW COLUMNS FROM ' . $quoted)->fetchAll();
        $actual = array_column($target->query('SHOW COLUMNS FROM ' . $quoted)->fetchAll(), 'Type', 'Field');
        foreach ($expected as $column) {
            if (!isset($actual[$column['Field']]) || $normalize($actual[$column['Field']]) !== $normalize($column['Type'])) {
                throw new DomainException('The database does not have the required household schema. Apply any outstanding migrations first.');
            }
        }
    }
    if ($tableCount === 0) {
        throw new RuntimeException('Template database has no tables.');
    }
}

/** Preserve the last known connection even if it is currently unreachable. */
function account_preserve_old_database(array $account, ?PDO $target): void
{
    if ($account['db_name'] === '') {
        return;
    }
    if ($target !== null) {
        try {
            if (database_identity(registered_database_connection($account)) === database_identity($target)) {
                return;
            }
        } catch (PDOException $ex) {
            $targetName = $target->query('SELECT DATABASE()')->fetchColumn();
            $targetHost = $target->getAttribute(PDO::ATTR_CONNECTION_STATUS);
            if ($account['db_name'] === $targetName
                && strtolower(explode(' via ', $targetHost, 2)[0]) === strtolower($account['db_host'] ?: config()['db_host'])
                && (int)($account['db_port'] ?? config()['db_port']) === (int)$target->query('SELECT @@port')->fetchColumn()) {
                return;
            }
        }
    }
    try {
        $oldTarget = registered_database_connection($account);
        $otherRows = array_filter(registered_database_rows($oldTarget),
            static fn(array $row): bool => (int)$row['id'] !== (int)$account['id']);
        if ($otherRows) {
            return;
        }
    } catch (PDOException $ex) {
        error_log('Previous account database connection could not be inspected (SQLSTATE ' . $ex->getCode() . ').');
    }
    $other = db_row(auth_db(), 'SELECT id FROM accounts WHERE id <> ? AND db_name = ?
        AND db_host <=> ? AND db_user <=> ? AND db_pass <=> ? AND db_port <=> ? LIMIT 1', [
        $account['id'], $account['db_name'], $account['db_host'], $account['db_user'], $account['db_pass'], $account['db_port'],
    ]);
    if ($other === null) {
        db_exec(auth_db(), 'INSERT INTO accounts (db_name, db_host, db_user, db_pass, db_port, database_state, created_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())', [
            $account['db_name'], $account['db_host'], $account['db_user'], $account['db_pass'], $account['db_port'], $account['database_state'],
        ]);
    }
}

function account_reserved_database(): ?array
{
    foreach (db_all(auth_db(), "SELECT * FROM accounts WHERE name IS NULL AND password_hash IS NULL
        AND db_name <> '' AND database_state = 'ready' ORDER BY id") as $candidate) {
        try {
            $target = registered_database_connection($candidate);
            $related = registered_database_rows($target);
            if (!database_protected($target) && admin_database_empty($target)
                && !array_filter($related, 'database_has_login')
                && !array_filter($related, static fn(array $row): bool => $row['database_state'] !== 'ready')) {
                return $candidate;
            }
        } catch (PDOException $ex) {
            error_log('Reserved database inspection failed for registry ID ' . (int)$candidate['id']
                . ' (SQLSTATE ' . $ex->getCode() . ').');
            db_exec(auth_db(), "UPDATE accounts SET database_state = 'error' WHERE id = ?", [$candidate['id']]);
        }
    }
    return null;
}

function account_change_database(int $id, array $input, ?array $importedDetails = null): void
{
    with_database_lock(static function () use ($id, $input, $importedDetails): void {
        $account = account_verified_row($id, account_input($input, 'current_password'));
        if (account_input($input, 'confirm_database') !== 'yes') {
            throw new DomainException('Confirm the database change first.');
        }
        $action = account_input($input, 'action');
        $target = null;
        $details = ['db_name' => '', 'db_host' => null, 'db_user' => null, 'db_pass' => null, 'db_port' => null];
        $initialize = false;
        $related = [];
        if ($action === 'fresh') {
            if (!in_array(config()['provision_mode'], ['auto', 'attach'], true)) {
                throw new DomainException('Invalid database provisioning mode.');
            }
            $reserved = account_reserved_database();
            if ($reserved !== null) {
                $details = array_replace($details, array_intersect_key($reserved, $details));
                $target = registered_database_connection($reserved);
            } elseif (config()['provision_mode'] === 'auto') {
                $server = db_connect(null);
                $details['db_name'] = substr(account_db_name($account['name']), 0, 49) . '_' . bin2hex(random_bytes(6));
                $server->exec('CREATE DATABASE ' . admin_quote_identifier($details['db_name'])
                    . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $registryId = null;
                try {
                    db_exec(auth_db(), 'INSERT INTO accounts (db_name, db_host, db_user, db_pass, db_port, created_at)
                        VALUES (?, ?, ?, ?, ?, NOW())', array_values($details));
                    $registryId = (int)auth_db()->lastInsertId();
                    $target = registered_database_connection($details);
                } catch (Throwable $ex) {
                    if ($registryId !== null) {
                        db_exec(auth_db(), "UPDATE accounts SET database_state = 'error' WHERE id = ?", [$registryId]);
                    } else {
                        error_log('Could not register newly created database ' . $details['db_name'] . '.');
                    }
                    throw $ex;
                }
            } else {
                throw new DomainException('No reserved databases are available. Enter an empty pre-created database instead.');
            }
            $initialize = true;
        } elseif (in_array($action, ['connect', 'fresh_manual', 'import'], true)) {
            $details = $action === 'import'
                ? ($importedDetails ?? throw new DomainException('A connection file is required.'))
                : account_connection_details($account, $input);
            $target = registered_database_connection($details);
        } elseif ($action !== 'disconnect') {
            throw new DomainException('Unknown database action.');
        }

        if ($target !== null) {
            if (database_protected($target)) {
                throw new DomainException('This database is protected.');
            }
            $related = account_target_rows($target, $id);
            if (array_filter($related, static fn(array $row): bool => $row['database_state'] !== 'ready')) {
                throw new DomainException('This database is unavailable pending administrator recovery.');
            }
            $blank = admin_database_empty($target);
            if (($initialize || $action === 'fresh_manual') && !$blank) {
                throw new DomainException('A new household requires a completely blank database.');
            }
            if ($blank) {
                $sameEndpoint = $account['db_name'] === $details['db_name']
                    && strtolower($account['db_host'] ?: config()['db_host']) === strtolower($details['db_host'] ?: config()['db_host'])
                    && (int)($account['db_port'] ?? config()['db_port']) === (int)($details['db_port'] ?? config()['db_port']);
                if ($sameEndpoint || array_filter($related, 'database_has_login')) {
                    throw new DomainException('A database linked to an account cannot be initialized.');
                }
                $initialize = true;
            } else {
                account_verify_household_schema($target);
            }
        }

        $recoveryIds = [];
        if ($initialize) {
            if (!$related) {
                db_exec(auth_db(), "INSERT INTO accounts (db_name, db_host, db_user, db_pass, db_port, database_state, created_at)
                    VALUES (?, ?, ?, ?, ?, 'maintenance', NOW())", array_values($details));
                $recoveryIds[] = (int)auth_db()->lastInsertId();
            } else {
                foreach ($related as $row) {
                    $recoveryIds[] = (int)$row['id'];
                    db_exec(auth_db(), "UPDATE accounts SET database_state = 'maintenance' WHERE id = ?", [$row['id']]);
                }
            }
        }
        try {
            if ($initialize) {
                provision_account_db($target);
            }
            $auth = auth_db();
            $auth->beginTransaction();
            account_preserve_old_database($account, $target);
            db_exec($auth, "UPDATE accounts SET db_name = ?, db_host = ?, db_user = ?, db_pass = ?, db_port = ?, database_state = 'ready' WHERE id = ?",
                [...array_values($details), $id]);
            foreach ($recoveryIds as $recoveryId) {
                db_exec($auth, "UPDATE accounts SET database_state = 'ready' WHERE id = ?", [$recoveryId]);
            }
            $auth->commit();
        } catch (Throwable $ex) {
            if (auth_db()->inTransaction()) {
                auth_db()->rollBack();
            }
            foreach ($recoveryIds as $recoveryId) {
                db_exec(auth_db(), "UPDATE accounts SET database_state = 'error' WHERE id = ?", [$recoveryId]);
            }
            throw $ex;
        }
    });
}
