<?php
declare(strict_types=1);

require __DIR__ . '/../src/admin_lib.php';

function db_all(PDO $db, string $sql, array $params = []): array
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}
function db_row(PDO $db, string $sql, array $params = []): ?array
{
    return db_all($db, $sql, $params)[0] ?? null;
}
function db_val(PDO $db, string $sql): mixed
{
    return $db->query($sql)->fetchColumn();
}
function db_exec(PDO $db, string $sql, array $params = []): int
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->rowCount();
}

class ResetFixturePDO extends PDO
{
    public bool $fail = true;
    public int $checks = 1;

    public function __construct()
    {
        parent::__construct('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->exec('CREATE TABLE first_table (id INTEGER)');
        $this->exec('CREATE TABLE second_table (id INTEGER)');
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query === 'SHOW FULL TABLES') {
            return parent::query("SELECT name, 'BASE TABLE' FROM sqlite_master WHERE type = 'table' ORDER BY name");
        }
        if ($query === 'SELECT @@FOREIGN_KEY_CHECKS') {
            return parent::query('SELECT ' . $this->checks);
        }
        return parent::query($query);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'information_schema.ROUTINES')) {
            $query = "SELECT '' AS ROUTINE_NAME, '' AS ROUTINE_TYPE WHERE 0";
        } elseif (str_contains($query, 'information_schema.EVENTS')) {
            $query = "SELECT '' AS EVENT_NAME WHERE 0";
        }
        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'SET FOREIGN_KEY_CHECKS = ')) {
            $this->checks = (int)substr($statement, strlen('SET FOREIGN_KEY_CHECKS = '));
            return 0;
        }
        if ($this->fail && $statement === 'DROP TABLE `second_table`') {
            throw new PDOException('Injected DDL failure.');
        }
        return parent::exec($statement);
    }
}

$auth = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$auth->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, name TEXT, password_hash TEXT, db_name TEXT, database_state TEXT)');
$auth->exec("INSERT INTO accounts VALUES (1, NULL, NULL, 'fixture', 'ready')");
$target = new ResetFixturePDO();
function auth_db(): PDO { global $auth; return $auth; }
function registered_database_connection(array $row): PDO { global $target; return $target; }
function registered_database_rows(PDO $db): array { return db_all(auth_db(), 'SELECT * FROM accounts'); }
function database_protected(PDO $db): bool { return false; }
function database_has_login(array $row): bool { return $row['name'] !== null || $row['password_hash'] !== null; }
function with_database_lock(callable $operation): mixed { return $operation(); }
function check_reset(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

try {
    admin_reset_database(1, 'fixture');
    throw new RuntimeException('Expected reset failure.');
} catch (PDOException $ex) {
    check_reset($ex->getMessage() === 'Injected DDL failure.', 'Unexpected DDL failure.');
}
check_reset(db_val($auth, 'SELECT database_state FROM accounts') === 'error', 'Failed reset must persist error state.');
check_reset($target->checks === 1, 'Failed reset must restore foreign-key checks.');
check_reset($target->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_COLUMN) === ['second_table'],
    'Fixture must demonstrate an actual partial clear.');
try {
    admin_database_target(1);
    throw new RuntimeException('Expected maintenance exclusion.');
} catch (DomainException $ex) {
    check_reset(str_contains($ex->getMessage(), 'unavailable'), 'Failed reset must exclude normal database operations.');
}
$target->fail = false;
admin_reset_database(1, 'fixture');
check_reset(admin_database_empty($target), 'Retry must clear the remaining objects.');
check_reset(db_val($auth, 'SELECT database_state FROM accounts') === 'ready', 'Successful retry must restore readiness.');
check_reset($target->checks === 1, 'Successful reset must restore foreign-key checks.');
echo "Admin reset failure tests passed.\n";
