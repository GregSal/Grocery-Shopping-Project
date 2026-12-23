<?php
declare(strict_types=1);

/** Open a PDO connection to a database (or to the server if $dbname is null). */
function db_connect(?string $dbname, ?string $host = null, ?string $user = null, ?string $pass = null): PDO
{
    $cfg = config();
    $host = $host ?: $cfg['db_host'];
    $user = $user ?: $cfg['db_user'];
    $pass = $pass !== null ? $pass : $cfg['db_pass'];

    $dsn = 'mysql:host=' . $host . ';port=' . $cfg['db_port'] . ';charset=utf8mb4';
    if ($dbname !== null) {
        $dsn .= ';dbname=' . $dbname;
    }
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

/** Connection to the central auth database. */
function auth_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = db_connect(config()['auth_db']);
    }
    return $pdo;
}

/** Connection to the reference database used to provision accounts. */
function template_db(): PDO
{
    $cfg = config();
    return db_connect(
        $cfg['template_db'],
        $cfg['template_db_host'],
        $cfg['template_db_user'],
        $cfg['template_db_pass']
    );
}

/**
 * Connection to the logged-in account's database.
 * Account rows may carry their own host/user/pass (IONOS gives one DB user
 * per database); otherwise the default credentials are used.
 */
function account_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $account = current_account();
        if ($account === null) {
            throw new RuntimeException('No account in session.');
        }
        $pdo = db_connect(
            $account['db_name'],
            $account['db_host'] ?: null,
            $account['db_user'] ?: null,
            $account['db_pass'] !== null && $account['db_pass'] !== '' ? $account['db_pass'] : null
        );
    }
    return $pdo;
}

/** Fetch all rows for a query. */
function db_all(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Fetch one row or null. */
function db_row(PDO $pdo, string $sql, array $params = []): ?array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/** Fetch a single scalar value or null. */
function db_val(PDO $pdo, string $sql, array $params = []): mixed
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    return $value === false ? null : $value;
}

/** Execute a statement; returns affected row count. */
function db_exec(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}
