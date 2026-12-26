<?php
declare(strict_types=1);

require_once __DIR__ . '/database_objects.php';

function admin_text(array $input, string $key): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value)) {
        throw new DomainException('Invalid ' . str_replace('_', ' ', $key) . '.');
    }
    return $value;
}

function admin_id(mixed $value): int
{
    $id = is_string($value) || is_int($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
    if ($id === false || $id < 1) {
        throw new DomainException('Choose a valid record.');
    }
    return $id;
}

function admin_registry_row(int $id): array
{
    $row = db_row(auth_db(), 'SELECT * FROM accounts WHERE id = ?', [$id]);
    if ($row === null) {
        throw new DomainException('This account or registered database no longer exists.');
    }
    return $row;
}

function admin_database_target(int $id, bool $allowMaintenance = false): PDO
{
    $row = admin_registry_row($id);
    $target = registered_database_connection($row);
    if (database_protected($target)) {
        throw new DomainException('The authentication, template and system databases are protected.');
    }
    if (!$allowMaintenance) {
        foreach (registered_database_rows($target) as $related) {
            if ($related['database_state'] !== 'ready') {
                throw new DomainException('This database is unavailable pending administrator recovery.');
            }
        }
    }
    return $target;
}

function admin_database_inventory(): array
{
    $groups = [];
    foreach (db_all(auth_db(), "SELECT * FROM accounts WHERE db_name <> '' ORDER BY id") as $row) {
        $key = strtolower($row['db_host'] ?: config()['db_host']) . ':' . ($row['db_port'] ?? config()['db_port']) . '/' . $row['db_name'];
        $status = 'Unreachable';
        $blank = false;
        try {
            $db = registered_database_connection($row);
            $key = database_identity($db);
            registered_database_rows($db);
            if (database_protected($db)) {
                $status = 'Protected';
            } else {
                $blank = admin_database_empty($db);
                $status = $blank ? 'Blank' : 'Nonempty';
            }
        } catch (PDOException $ex) {
            error_log('Admin inventory connection/inspection failed for registry ID ' . (int)$row['id']
                . ' (SQLSTATE ' . $ex->getCode() . ').');
        }
        if (!isset($groups[$key])) {
            $groups[$key] = ['row' => $row, 'rows' => [], 'status' => $status, 'blank' => $blank];
        }
        $groups[$key]['rows'][] = $row;
        if ($status === 'Unreachable') {
            $groups[$key]['status'] = $status;
            $groups[$key]['blank'] = false;
        }
    }
    foreach ($groups as &$group) {
        $group['accounts'] = array_values(array_filter($group['rows'], 'database_has_login'));
        $maintenance = array_filter($group['rows'], static fn(array $r): bool => $r['database_state'] !== 'ready');
        $group['available'] = !$group['accounts'] && !$maintenance && $group['blank']
            && $group['status'] !== 'Protected';
        if ($maintenance && $group['status'] !== 'Protected') {
            $group['status'] = 'Maintenance/error';
        } elseif ($group['available']) {
            $group['status'] = 'Blank / available';
        }
    }
    unset($group);
    return array_values($groups);
}

function admin_register_database(array $input): int
{
    return with_database_lock(static function () use ($input): int {
        $name = trim(admin_text($input, 'db_name'));
        $host = trim(admin_text($input, 'db_host')) ?: null;
        $user = trim(admin_text($input, 'db_user')) ?: null;
        $port = db_optional_port(admin_text($input, 'db_port'));
        $pass = admin_text($input, 'db_pass');
        if ($name === '' || strlen($name) > 64 || preg_match('/[;=\x00-\x1f\x7f]/', $name)
            || ($host !== null && (strlen($host) > 255 || preg_match('/[;=\x00-\x20\x7f]/', $host)))
            || ($user !== null && (strlen($user) > 64 || preg_match('/[\x00-\x1f\x7f]/', $user)))
            || strlen($pass) > 255) {
            throw new DomainException('Invalid database connection details.');
        }
        $target = db_connect($name, $host, $user, $pass, $port);
        if (database_protected($target)) {
            throw new DomainException('This database is protected.');
        }
        if (registered_database_rows($target)) {
            throw new DomainException('This database is already registered. Inspect its existing entry.');
        }
        if (!admin_database_empty($target)) {
            throw new DomainException('The database must be completely blank before registration.');
        }
        db_exec(auth_db(), 'INSERT INTO accounts (db_name, db_host, db_user, db_pass, db_port, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())', [$name, $host, $user, $pass, $port]);
        return (int)auth_db()->lastInsertId();
    });
}

function admin_confirm(string $expected, string $confirmation): void
{
    if (!hash_equals($expected, $confirmation)) {
        throw new DomainException('Confirmation does not match. Type the exact displayed name.');
    }
}

function admin_reset_account_password(int $id, string $confirmation, string $password, string $passwordConfirm): void
{
    with_database_lock(static function () use ($id, $confirmation, $password, $passwordConfirm): void {
        $account = admin_registry_row($id);
        if ($account['name'] === null || $account['password_hash'] === null) {
            throw new DomainException('Choose an active account to reset its password.');
        }
        admin_confirm($account['name'], $confirmation);
        if ($password === '' || $password !== $passwordConfirm) {
            throw new DomainException('Enter a nonempty new password and matching confirmation.');
        }
        db_exec(auth_db(), 'UPDATE accounts SET password_hash = ? WHERE id = ?', [
            account_password_hash($password), $id,
        ]);
    });
}

/** Caller holds the lifecycle lock; DDL cannot be rolled back across databases. */
function admin_clear_database(int $id): void
{
    $target = admin_database_target($id, true);
    $related = registered_database_rows($target);
    if (array_filter($related, 'database_has_login')) {
        throw new DomainException('A linked database cannot be reset. Remove its accounts first.');
    }
    foreach ($related as $row) {
        db_exec(auth_db(), "UPDATE accounts SET database_state = 'maintenance' WHERE id = ?", [$row['id']]);
    }
    try {
        $objects = admin_database_objects($target);
        foreach ($objects['events'] as $event) {
            $target->exec('DROP EVENT ' . admin_quote_identifier($event['EVENT_NAME']));
        }
        foreach ($objects['routines'] as $routine) {
            $type = $routine['ROUTINE_TYPE'] === 'PROCEDURE' ? 'PROCEDURE' : 'FUNCTION';
            $target->exec('DROP ' . $type . ' ' . admin_quote_identifier($routine['ROUTINE_NAME']));
        }
        $previousChecks = (int)$target->query('SELECT @@FOREIGN_KEY_CHECKS')->fetchColumn();
        $target->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($objects['tables'] as [$name, $type]) {
                if ($type === 'VIEW') {
                    $target->exec('DROP VIEW ' . admin_quote_identifier($name));
                }
            }
            foreach ($objects['tables'] as [$name, $type]) {
                if ($type !== 'VIEW') {
                    $target->exec('DROP TABLE ' . admin_quote_identifier($name));
                }
            }
        } finally {
            $target->exec('SET FOREIGN_KEY_CHECKS = ' . $previousChecks);
        }
        if (!admin_database_empty($target)) {
            throw new RuntimeException('Database clearing was incomplete. Retry the reset.');
        }
    } catch (Throwable $ex) {
        foreach ($related as $row) {
            db_exec(auth_db(), "UPDATE accounts SET database_state = 'error' WHERE id = ?", [$row['id']]);
        }
        throw $ex;
    }
    foreach ($related as $row) {
        db_exec(auth_db(), "UPDATE accounts SET database_state = 'ready' WHERE id = ?", [$row['id']]);
    }
}

function admin_reset_database(int $id, string $confirmation): void
{
    with_database_lock(static function () use ($id, $confirmation): void {
        admin_confirm(admin_registry_row($id)['db_name'], $confirmation);
        admin_clear_database($id);
    });
}

/** Returns true when the final account was deleted and its database cleared. */
function admin_delete_account(int $id, string $confirmation): bool
{
    return with_database_lock(static function () use ($id, $confirmation): bool {
        $account = admin_registry_row($id);
        if (!database_has_login($account) || $account['name'] === null) {
            throw new DomainException('Choose a named account to delete.');
        }
        admin_confirm($account['name'], $confirmation);
        if ($account['db_name'] === '') {
            db_exec(auth_db(), 'DELETE FROM accounts WHERE id = ?', [$id]);
            return false;
        }
        $target = admin_database_target($id);
        $related = registered_database_rows($target);
        $others = array_filter($related, static fn(array $r): bool => (int)$r['id'] !== $id && database_has_login($r));
        if ($others) {
            db_exec(auth_db(), 'DELETE FROM accounts WHERE id = ?', [$id]);
            return false;
        }
        $auth = auth_db();
        $auth->beginTransaction();
        try {
            db_exec($auth, "INSERT INTO accounts
                (db_name, db_host, db_user, db_pass, db_port, database_state, created_at)
                VALUES (?, ?, ?, ?, ?, 'maintenance', NOW())",
                [$account['db_name'], $account['db_host'], $account['db_user'], $account['db_pass'], $account['db_port']]);
            $reservation = (int)$auth->lastInsertId();
            foreach ($related as $row) {
                db_exec($auth, "UPDATE accounts SET database_state = 'maintenance' WHERE id = ?", [$row['id']]);
            }
            db_exec($auth, 'DELETE FROM accounts WHERE id = ?', [$id]);
            $auth->commit();
        } catch (Throwable $ex) {
            if ($auth->inTransaction()) {
                $auth->rollBack();
            }
            throw $ex;
        }
        admin_clear_database($reservation);
        return true;
    });
}

function admin_list_ids(mixed $input): array
{
    if (!is_array($input) || !$input || count($input) > 500) {
        throw new DomainException('Select between 1 and 500 completed lists.');
    }
    return array_values(array_unique(array_map('admin_id', $input)));
}

function admin_selected_lists(PDO $db, array $ids, bool $lock = false): array
{
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $rows = db_all($db, 'SELECT * FROM shopping_lists WHERE id IN (' . $marks . ') ORDER BY id'
        . ($lock ? ' FOR UPDATE' : ''), $ids);
    if (count($rows) !== count($ids) || array_filter($rows, static fn(array $r): bool => $r['status'] !== 'done')) {
        throw new DomainException('A selected list is missing or not completed. Reload and select completed lists only.');
    }
    return $rows;
}

function admin_delete_shopping_lists(int $id, array $ids, string $confirmation): int
{
    return with_database_lock(static function () use ($id, $ids, $confirmation): int {
        $ids = admin_list_ids($ids);
        admin_confirm(admin_registry_row($id)['db_name'], $confirmation);
        $db = admin_database_target($id);
        $db->beginTransaction();
        try {
            admin_selected_lists($db, $ids, true);
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $count = db_exec($db, "DELETE FROM shopping_lists WHERE status = 'done' AND id IN ($marks)", $ids);
            if ($count !== count($ids)) {
                throw new RuntimeException('The selected lists changed. Nothing was removed.');
            }
            $db->commit();
            return $count;
        } catch (Throwable $ex) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $ex;
        }
    });
}
