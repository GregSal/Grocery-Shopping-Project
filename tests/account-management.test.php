<?php
declare(strict_types=1);

if (getenv('GROCERY_TEST_ALLOW_WRITES') !== '1') {
    echo "Account management test skipped (disposable local databases required).\n";
    exit(0);
}
$localFile = __DIR__ . '/../config.local.php';
$local = is_file($localFile) ? require $localFile : [];
$prefix = 'grocery_test_' . bin2hex(random_bytes(6)) . '_';
$config = array_merge([
    'db_host' => '127.0.0.1', 'db_port' => 3306, 'db_user' => 'root', 'db_pass' => '',
], $local, [
    'auth_db' => $prefix . 'auth', 'template_db' => $prefix . 'template',
    'template_db_host' => null, 'template_db_user' => null, 'template_db_pass' => null,
    'account_db_prefix' => $prefix . 'auto_', 'provision_mode' => 'attach',
]);
if (!in_array($config['db_host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Tests require a local database server.');
}
function config(): array { global $config; return $config; }
function check_account(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
function reject_account(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (DomainException | RuntimeException $ex) {
        check_account(str_contains($ex->getMessage(), $message), 'Unexpected rejection: ' . $ex->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $message);
}
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/provision.php';
require __DIR__ . '/../src/admin_lib.php';
require __DIR__ . '/../src/account_lib.php';

$server = db_connect(null);
$created = [];
$testUser = 'grocery_' . bin2hex(random_bytes(6));
$userCreated = false;
try {
    foreach (['auth', 'template', 'first', 'second', 'bad', 'pool', 'limited', 'manual'] as $name) {
        $database = $prefix . $name;
        $server->exec('CREATE DATABASE `' . $database . '`');
        $created[] = $database;
    }
    auth_db()->exec(file_get_contents(__DIR__ . '/../sql/auth_schema.sql'));
    template_db()->exec(file_get_contents(__DIR__ . '/../sql/template_schema.sql'));
    template_db()->exec("INSERT INTO items (id, name) VALUES (1, 'Starter')");
    $first = $prefix . 'first';
    $second = $prefix . 'second';
    $manual = static fn(string $name): array => [
        'action' => 'connect', 'current_password' => 'first password', 'confirm_database' => 'yes',
        'db_name' => $name, 'db_host' => '', 'db_user' => '', 'password_choice' => 'replace',
        'db_pass' => $config['db_pass'],
    ];
    $id = create_account('First account', 'first password', ['db_name' => $first, 'db_pass' => $config['db_pass']]);
    $sharedId = create_account('Shared account', 'shared password', ['db_name' => $first, 'db_pass' => $config['db_pass']]);
    db_connect($first)->exec("UPDATE items SET name = 'Shared data' WHERE id = 1");
    reject_account(static fn() => account_change_identity($id, [
        'action' => 'name', 'name' => 'Wrong', 'current_password' => 'bad',
    ]), 'Current account password');
    reject_account(static fn() => account_change_identity($id, [
        'action' => 'name', 'name' => 'Shared account', 'current_password' => 'first password',
    ]), 'already exists');
    account_change_identity($id, ['action' => 'name', 'name' => 'Renamed', 'current_password' => 'first password']);
    check_account(db_val(auth_db(), 'SELECT name FROM accounts WHERE id = ?', [$id]) === 'Renamed', 'Name change failed.');
    reject_account(static fn() => account_change_identity($id, [
        'action' => 'password', 'current_password' => 'first password', 'new_password' => '', 'password_confirm' => '',
    ]), 'nonempty');
    reject_account(static fn() => account_change_identity($id, [
        'action' => 'password', 'current_password' => 'first password', 'new_password' => 'a', 'password_confirm' => 'b',
    ]), 'matching');
    account_change_identity($id, [
        'action' => 'password', 'current_password' => 'first password', 'new_password' => 'x', 'password_confirm' => 'x',
    ]);
    check_account(account_password_verify('x', db_val(auth_db(), 'SELECT password_hash FROM accounts WHERE id = ?', [$id])),
        'Nonempty short account password must be accepted.');
    $longPassword = str_repeat('x', 80) . 'end';
    account_change_identity($id, [
        'action' => 'password', 'current_password' => 'x', 'new_password' => $longPassword, 'password_confirm' => $longPassword,
    ]);
    $longHash = db_val(auth_db(), 'SELECT password_hash FROM accounts WHERE id = ?', [$id]);
    check_account(account_password_verify($longPassword, $longHash)
        && !account_password_verify(str_repeat('x', 80) . 'wrong', $longHash),
        'Long passwords must not be silently truncated.');
    account_change_identity($id, [
        'action' => 'password', 'current_password' => $longPassword, 'new_password' => 'first password', 'password_confirm' => 'first password',
    ]);
    reject_account(static fn() => account_change_database($id, array_replace($manual($second), ['current_password' => 'bad'])), 'Current account password');
    reject_account(static fn() => account_change_database($id, array_replace($manual($second), ['confirm_database' => ''])), 'Confirm');
    reject_account(static fn() => account_change_database($id, $manual($config['auth_db'])), 'protected');
    reject_account(static fn() => account_change_database($id, $manual('name;dbname=other')), 'Invalid database');
    db_connect($prefix . 'bad')->exec('CREATE TABLE unrelated (id INT)');
    reject_account(static fn() => account_change_database($id, $manual($prefix . 'bad')), 'required household schema');
    check_account(db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$id]) === $first,
        'Failed changes must retain the original connection.');
    $testPassword = bin2hex(random_bytes(12));
    $server->exec("CREATE USER '$testUser'@'localhost' IDENTIFIED BY " . $server->quote($testPassword));
    $userCreated = true;
    $server->exec('GRANT SELECT, CREATE ON `' . $prefix . "limited`.* TO '$testUser'@'localhost'");
    try {
        account_change_database($id, array_replace($manual($prefix . 'limited'), [
            'db_user' => $testUser, 'db_pass' => $testPassword,
        ]));
        throw new RuntimeException('Expected provisioning to fail without INSERT permission.');
    } catch (PDOException $ex) {
        check_account(db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$id]) === $first
            && db_val(auth_db(), 'SELECT database_state FROM accounts WHERE db_name = ?', [$prefix . 'limited']) === 'error'
            && db_connect($prefix . 'limited')->query('SHOW TABLES')->fetchAll() !== [],
            'Failed initialization must retain the connection and register the target for recovery.');
    }
    account_change_database($id, $manual($second));
    check_account(db_val(db_connect($second), 'SELECT name FROM items WHERE id = 1') === 'Starter',
        'An empty database must be initialized from the template.');
    check_account(db_val(db_connect($first), 'SELECT name FROM items WHERE id = 1') === 'Shared data'
        && db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$sharedId]) === $first,
        'Switching must preserve other accounts and their data.');
    $settings = array_replace($manual($second), ['password_choice' => 'keep', 'db_pass' => 'wrong']);
    account_change_database($id, $settings);
    check_account(db_val(auth_db(), 'SELECT db_pass FROM accounts WHERE id = ?', [$id]) === $config['db_pass'],
        'Keeping a database password must ignore the posted password.');
    reject_account(static fn() => account_change_database($id, array_replace($manual($first), ['action' => 'fresh_manual'])),
        'completely blank');
    account_change_database($id, ['action' => 'disconnect', 'current_password' => 'first password', 'confirm_database' => 'yes']);
    check_account(db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$id]) === '', 'Disconnect failed.');
    check_account(db_val(auth_db(), 'SELECT COUNT(*) FROM accounts WHERE db_name = ? AND name IS NULL', [$second]) > 0,
        'Disconnected database must remain registered.');
    check_account(!array_filter(admin_database_inventory(), static fn(array $g): bool => $g['row']['db_name'] === ''),
        'Disconnected accounts must not be listed as databases.');
    account_change_database($id, $manual($second));
    check_account(db_val(db_connect($second), 'SELECT name FROM items WHERE id = 1') === 'Starter',
        'Reconnecting must not overwrite data.');
    account_change_database($id, array_replace($manual($prefix . 'manual'), ['action' => 'fresh_manual']));
    check_account(db_val(db_connect($prefix . 'manual'), 'SELECT name FROM items WHERE id = 1') === 'Starter',
        'A manually supplied fresh database must be initialized.');
    $pool = $prefix . 'pool';
    db_exec(auth_db(), 'INSERT INTO accounts (db_name, created_at) VALUES (?, NOW())', [$pool]);
    account_change_database($id, ['action' => 'fresh', 'current_password' => 'first password', 'confirm_database' => 'yes']);
    check_account(db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$id]) === $pool,
        'Fresh household must use a reserved blank database in attach mode.');
    reject_account(static fn() => account_change_database($id, [
        'action' => 'fresh', 'current_password' => 'first password', 'confirm_database' => 'yes',
    ]), 'No reserved databases');
    $config['provision_mode'] = 'auto';
    account_change_database($id, ['action' => 'fresh', 'current_password' => 'first password', 'confirm_database' => 'yes']);
    $auto = db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$id]);
    check_account(str_starts_with($auto, $config['account_db_prefix']), 'Auto mode must create a uniquely named database.');
    $created[] = $auto;
    check_account(db_val(db_connect($auto), 'SELECT name FROM items WHERE id = 1') === 'Starter',
        'Auto mode must initialize the new database.');
    account_change_database($id, ['action' => 'disconnect', 'current_password' => 'first password', 'confirm_database' => 'yes']);
    check_account(admin_delete_account($id, 'Renamed') === false
        && db_row(auth_db(), 'SELECT id FROM accounts WHERE id = ?', [$id]) === null,
        'Administration must be able to delete a disconnected account.');
    echo "Account management tests passed.\n";
} finally {
    foreach (array_reverse($created) as $database) {
        $server->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
    if ($userCreated) {
        $server->exec("DROP USER '$testUser'@'localhost'");
    }
}
