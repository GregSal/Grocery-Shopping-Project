<?php
declare(strict_types=1);

// Run only with three disposable databases and distinct database users.
if (getenv('GROCERY_TEST_ALLOW_WRITES') !== '1') {
    echo "Template connection test skipped (disposable databases required).\n";
    exit(0);
}

$config = [
    'db_host' => getenv('GROCERY_TEST_HOST'),
    'db_port' => (int)getenv('GROCERY_TEST_PORT'),
    'db_user' => getenv('GROCERY_TEST_AUTH_USER'),
    'db_pass' => getenv('GROCERY_TEST_AUTH_PASS'),
    'auth_db' => getenv('GROCERY_TEST_AUTH_DB'),
    'template_db' => getenv('GROCERY_TEST_TEMPLATE_DB'),
    'template_db_host' => getenv('GROCERY_TEST_HOST'),
    'template_db_user' => getenv('GROCERY_TEST_TEMPLATE_USER'),
    'template_db_pass' => getenv('GROCERY_TEST_TEMPLATE_PASS'),
    'provision_mode' => 'attach',
];
$accountDb = getenv('GROCERY_TEST_ACCOUNT_DB');
$accountUser = getenv('GROCERY_TEST_ACCOUNT_USER');
$accountPass = getenv('GROCERY_TEST_ACCOUNT_PASS');
foreach ([$config['db_host'], $config['db_port'], $config['db_user'], $config['db_pass'],
    $config['auth_db'], $config['template_db'], $config['template_db_user'],
    $config['template_db_pass'], $accountDb, $accountUser, $accountPass] as $value) {
    if (!$value) {
        throw new RuntimeException('All test database settings must be provided.');
    }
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

$target = db_connect($accountDb, $config['db_host'], $accountUser, $accountPass);
check($target->query('SHOW TABLES')->fetchAll() === [], 'Account test database must be empty.');

try {
    db_connect($config['template_db']);
    throw new RuntimeException('Auth credentials must not have access to the template test database.');
} catch (PDOException $ex) {
    check((int)$ex->errorInfo[1] === 1044, 'Unexpected auth-to-template connection error.');
}

$templateName = $config['template_db'];
$templateHost = $config['template_db_host'];
$templateUser = $config['template_db_user'];
$templatePass = $config['template_db_pass'];
$config['template_db'] = $config['auth_db'];
$config['template_db_host'] = $config['template_db_user'] = $config['template_db_pass'] = null;
check(template_db()->query('SELECT DATABASE()')->fetchColumn() === $config['auth_db'],
    'Template connection did not inherit the default connection settings.');

$config['template_db'] = $templateName;
$config['template_db_host'] = $templateHost;
$config['template_db_user'] = $templateUser;
$config['template_db_pass'] = '';
try {
    template_db();
    throw new RuntimeException('An explicit empty template password must not inherit the auth password.');
} catch (PDOException $ex) {
    check((int)$ex->errorInfo[1] === 1045, 'Unexpected template connection error.');
}

$config['template_db_pass'] = $templatePass;
check(template_db()->query('SELECT DATABASE()')->fetchColumn() === $templateName,
    'Template connection did not use the template credentials.');
db_exec(auth_db(),
    'INSERT INTO accounts (name, password_hash, db_name, db_host, db_user, db_pass, created_at)
     VALUES (NULL, NULL, ?, ?, ?, ?, NOW())',
    [$accountDb, $config['db_host'], $accountUser, $accountPass]);
$id = create_account('Template connection test', 'test account password');
$account = db_row(auth_db(), 'SELECT * FROM accounts WHERE id = ?', [$id]);
check($account !== null && password_verify('test account password', $account['password_hash']),
    'Account was not created in the auth database.');
$templateMealTimes = (int)template_db()->query('SELECT COUNT(*) FROM meal_times')->fetchColumn();
check($templateMealTimes > 0
    && (int)$target->query('SELECT COUNT(*) FROM meal_times')->fetchColumn() === $templateMealTimes,
    'Template data was not copied to the account database.');
$sharedId = create_account('Template connection shared test', 'another test password', [
    'db_name' => $accountDb,
    'db_host' => $config['db_host'],
    'db_user' => $accountUser,
    'db_pass' => $accountPass,
]);
$shared = db_row(auth_db(), 'SELECT * FROM accounts WHERE id = ?', [$sharedId]);
check($shared !== null && $shared['db_name'] === $accountDb
    && password_verify('another test password', $shared['password_hash']),
    'The existing account database was not shared.');

echo "Template connection tests passed.\n";
