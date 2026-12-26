<?php
declare(strict_types=1);

if (getenv('GROCERY_TEST_ALLOW_WRITES') !== '1' || !getenv('GROCERY_TEST_SECONDARY_PORT')
    || !getenv('GROCERY_TEST_SECONDARY_PASSWORD_FILE')) {
    echo "Connection port test skipped (two disposable local database servers required).\n";
    exit(0);
}
$localFile = __DIR__ . '/../config.local.php';
$local = is_file($localFile) ? require $localFile : [];
$prefix = 'grocery_port_' . bin2hex(random_bytes(6)) . '_';
$config = array_merge([
    'db_host' => '127.0.0.1', 'db_port' => 3306, 'db_user' => 'root', 'db_pass' => '',
], $local, [
    'auth_db' => $prefix . 'auth', 'template_db' => $prefix . 'template',
    'template_db_host' => null, 'template_db_user' => null, 'template_db_pass' => null,
    'provision_mode' => 'attach',
]);
if (!in_array($config['db_host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Tests require local database servers.');
}
$secondPort = (int)getenv('GROCERY_TEST_SECONDARY_PORT');
$secondPassword = file_get_contents(getenv('GROCERY_TEST_SECONDARY_PASSWORD_FILE'));
if ($secondPassword === false || $secondPassword === '') {
    throw new RuntimeException('The secondary test password is unavailable.');
}
function config(): array { global $config; return $config; }
function check_port(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/provision.php';
require __DIR__ . '/../src/account_lib.php';
require __DIR__ . '/../src/admin_lib.php';

$firstServer = db_connect(null);
$secondServer = db_connect(null, 'localhost', 'porttest', $secondPassword, $secondPort);
check_port((int)$secondServer->query('SELECT @@port')->fetchColumn() === $secondPort,
    'Explicit localhost port must use the requested TCP server.');
$firstCreated = [];
$secondCreated = [];
try {
    foreach (['auth', 'template', 'same'] as $name) {
        $database = $prefix . $name;
        $firstServer->exec('CREATE DATABASE `' . $database . '`');
        $firstCreated[] = $database;
    }
    $same = $prefix . 'same';
    $secondServer->exec('CREATE DATABASE `' . $same . '`');
    $secondCreated[] = $same;
    auth_db()->exec(file_get_contents(__DIR__ . '/../sql/auth_schema.sql'));
    template_db()->exec('CREATE TABLE sample (id INT NOT NULL PRIMARY KEY, label VARCHAR(50) NOT NULL)');
    $first = db_connect($same);
    $second = db_connect($same, 'localhost', 'porttest', $secondPassword, $secondPort);
    foreach ([$first, $second] as $db) {
        $db->exec('CREATE TABLE sample (id INT NOT NULL PRIMARY KEY, label VARCHAR(50) NOT NULL)');
    }
    $first->exec("INSERT INTO sample VALUES (1, 'first server')");
    $second->exec("INSERT INTO sample VALUES (1, 'second server')");
    db_exec(auth_db(), 'INSERT INTO accounts (name, password_hash, db_name, created_at) VALUES (?, ?, ?, NOW())',
        ['First fixture', password_hash('first password', PASSWORD_DEFAULT), $same]);
    $id = (int)auth_db()->lastInsertId();
    db_exec(auth_db(), 'INSERT INTO accounts (name, password_hash, db_name, db_host, db_user, db_pass, db_port, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())', [
        'Second fixture', password_hash('second password', PASSWORD_DEFAULT), $same, 'localhost',
        'porttest', $secondPassword, $secondPort,
    ]);
    check_port(database_identity($first) !== database_identity($second)
        && count(registered_database_rows($first)) === 1 && count(registered_database_rows($second)) === 1,
        'Identical database names on different ports must be separate households.');
    check_port(count(admin_database_inventory()) === 2, 'Administration must show separate port identities.');
    account_change_database($id, [
        'action' => 'connect', 'current_password' => 'first password', 'confirm_database' => 'yes',
        'db_name' => $same, 'db_host' => 'localhost', 'db_port' => (string)$secondPort,
        'db_user' => 'porttest', 'db_pass' => $secondPassword, 'password_choice' => 'replace',
    ]);
    check_port((int)db_val(auth_db(), 'SELECT db_port FROM accounts WHERE id = ?', [$id]) === $secondPort
        && db_val($first, 'SELECT label FROM sample WHERE id = 1') === 'first server'
        && db_val($second, 'SELECT label FROM sample WHERE id = 1') === 'second server',
        'Switching ports must preserve both databases and store the requested port.');
    check_port(db_row(auth_db(), 'SELECT id FROM accounts WHERE name IS NULL AND db_name = ? AND db_port IS NULL', [$same]) !== null,
        'The old default-port connection must remain registered.');
    echo "Connection port tests passed.\n";
} finally {
    foreach (array_reverse($secondCreated) as $database) {
        $secondServer->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
    foreach (array_reverse($firstCreated) as $database) {
        $firstServer->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
}
