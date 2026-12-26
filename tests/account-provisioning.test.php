<?php
declare(strict_types=1);

// Creates and drops only uniquely named test databases on a local server.
if (getenv('GROCERY_TEST_ALLOW_WRITES') !== '1') {
    echo "Account provisioning test skipped (local test databases required).\n";
    exit(0);
}

$localFile = __DIR__ . '/../config.local.php';
$local = is_file($localFile) ? require $localFile : [];
$suffix = bin2hex(random_bytes(6));
$prefix = 'grocery_test_' . $suffix . '_';
$config = array_merge([
    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    'db_user' => 'root',
    'db_pass' => '',
    'template_db_host' => null,
    'template_db_user' => null,
    'template_db_pass' => null,
], $local, [
    'auth_db' => $prefix . 'auth',
    'template_db' => $prefix . 'template',
    'template_db_host' => null,
    'template_db_user' => null,
    'template_db_pass' => null,
    'provision_mode' => 'attach',
]);
if (!in_array($config['db_host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Tests require a local database server.');
}

function config(): array
{
    global $config;
    return $config;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/provision.php';

$server = db_connect(null);
$created = [];
try {
    foreach (['auth', 'template', 'pool', 'manual', 'broken'] as $name) {
        $database = $prefix . $name;
        $server->exec('CREATE DATABASE `' . $database . '`');
        $created[] = $database;
    }
    $auth = auth_db();
    $auth->exec(file_get_contents(__DIR__ . '/../sql/auth_schema.sql'));
    $columns = db_all($auth, 'SHOW COLUMNS FROM accounts');
    $nullable = array_column($columns, 'Null', 'Field');
    check($nullable['name'] === 'YES' && $nullable['password_hash'] === 'YES',
        'Fresh auth schema must allow reserved rows.');

    $auth->exec('DROP TABLE accounts');
    $auth->exec('DROP TABLE admin_login_attempts');
    $auth->exec('CREATE TABLE accounts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        db_name VARCHAR(64) NOT NULL,
        db_host VARCHAR(255) NULL,
        db_user VARCHAR(64) NULL,
        db_pass VARCHAR(255) NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_accounts_name (name),
        UNIQUE KEY uq_accounts_db (db_name)
    ) ENGINE=InnoDB');
    $auth->exec(file_get_contents(__DIR__ . '/../sql/migrations/008_auth_database_pool.sql'));
    $auth->exec(file_get_contents(__DIR__ . '/../sql/migrations/009_admin_console.sql'));
    db_exec($auth, 'INSERT INTO accounts (name, password_hash, db_name, created_at) VALUES (?, ?, ?, NOW())',
        ['Migration fixture', 'fixture hash', 'migration_fixture']);
    $auth->exec(file_get_contents(__DIR__ . '/../sql/migrations/010_account_database_port.sql'));
    check(db_val($auth, 'SELECT db_port FROM accounts WHERE name = ?', ['Migration fixture']) === null,
        'Existing database connections must inherit the configured port after migration.');
    db_exec($auth, 'DELETE FROM accounts WHERE name = ?', ['Migration fixture']);

    $template = template_db();
    $template->exec('CREATE TABLE sample (id INT NOT NULL PRIMARY KEY, label VARCHAR(50) NOT NULL)');
    $template->exec("INSERT INTO sample VALUES (1, 'reference')");

    $poolDb = $prefix . 'pool';
    db_exec($auth, 'INSERT INTO accounts (name, password_hash, db_name, created_at) VALUES (NULL, NULL, ?, NOW())', [$poolDb]);
    $reservedId = (int)$auth->lastInsertId();
    db_exec($auth, 'INSERT INTO accounts (name, password_hash, db_name, created_at) VALUES (NULL, NULL, ?, NOW())', [$poolDb]);
    db_exec($auth, 'INSERT INTO accounts (name, password_hash, db_name, created_at) VALUES (NULL, ?, ?, NOW())', ['incomplete', $prefix . 'manual']);

    $id = create_account('First household', 'first password');
    check($id === $reservedId, 'Signup must claim the reserved row.');
    $account = db_row($auth, 'SELECT * FROM accounts WHERE id = ?', [$id]);
    check($account !== null && password_verify('first password', $account['password_hash']),
        'Claimed row must contain the login.');
    check(db_val(db_connect($poolDb), 'SELECT label FROM sample WHERE id = 1') === 'reference',
        'Reserved database must be initialized from the template.');

    try {
        create_account('No available database', 'password');
        throw new RuntimeException('Duplicate and incomplete pool entries must not be assigned.');
    } catch (RuntimeException $ex) {
        check(str_contains($ex->getMessage(), 'No reserved databases'), 'Expected an exhausted pool.');
    }

    db_exec(db_connect($poolDb), "UPDATE sample SET label = 'shared' WHERE id = 1");
    try {
        create_account('Missing database password', 'login password', ['db_name' => $poolDb]);
        throw new RuntimeException('Manual signup must not inherit the configured database password.');
    } catch (RuntimeException $ex) {
        check($ex->getMessage() === 'A database password must be supplied for manual signup.',
            'Expected an explicit database password requirement.');
    }
    $sharedId = create_account('Shared household', 'shared password', [
        'db_name' => $poolDb,
        'db_pass' => $config['db_pass'],
    ]);
    check($sharedId !== $id && db_val($auth, 'SELECT db_name FROM accounts WHERE id = ?', [$sharedId]) === $poolDb,
        'Manual signup must allow another login to share the database.');
    check(db_val(db_connect($poolDb), 'SELECT label FROM sample WHERE id = 1') === 'shared',
        'Shared database data must remain unchanged during signup.');

    $manualDb = $prefix . 'manual';
    create_account('Manual household', 'manual password', [
        'db_name' => $manualDb,
        'db_pass' => $config['db_pass'],
    ]);
    check(db_val(db_connect($manualDb), 'SELECT label FROM sample WHERE id = 1') === 'reference',
        'A manually entered empty database must be initialized.');

    $brokenDb = $prefix . 'broken';
    db_connect($brokenDb)->exec('CREATE TABLE existing_data (id INT NOT NULL)');
    db_exec($auth, 'INSERT INTO accounts (name, password_hash, db_name, created_at) VALUES (NULL, NULL, ?, NOW())', [$brokenDb]);
    try {
        create_account('Failed household', 'failed password');
        throw new RuntimeException('A nonempty reserved database must not be overwritten.');
    } catch (RuntimeException $ex) {
        check(str_contains($ex->getMessage(), 'No reserved databases'), 'Nonempty registered databases must be skipped.');
    }
    check(db_val($auth, 'SELECT name FROM accounts WHERE db_name = ?', [$brokenDb]) === null,
        'A failed provisioning attempt must leave the pool row unassigned.');
    check(db_val($auth, 'SELECT id FROM accounts WHERE name = ?', ['Failed household']) === null,
        'A failed provisioning attempt must not create a login.');

    $config['provision_mode'] = 'auto';
    $config['account_db_prefix'] = $prefix . 'auto_';
    $autoDb = account_db_name('Local household');
    check(db_val($server, 'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$autoDb]) === null,
        'The auto-mode test database must not already exist.');
    $created[] = $autoDb;
    $autoId = create_account('Local household', 'local password');
    check(db_val($auth, 'SELECT db_name FROM accounts WHERE id = ?', [$autoId]) === $autoDb
        && db_val(db_connect($autoDb), 'SELECT label FROM sample WHERE id = 1') === 'reference',
        'Auto mode must still create and initialize a separate database.');

    echo "Account provisioning tests passed.\n";
} finally {
    foreach (array_reverse($created) as $database) {
        $server->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
}
