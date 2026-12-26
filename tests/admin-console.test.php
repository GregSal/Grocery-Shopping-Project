<?php
declare(strict_types=1);

// Creates and drops only uniquely named databases on a local server.
if (getenv('GROCERY_TEST_ALLOW_WRITES') !== '1') {
    echo "Admin console test skipped (disposable local databases required).\n";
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
    'base_url' => '/grocery-test', 'session_name' => 'grocerytestsid',
    'admin_session_name' => 'grocerytestadminsid',
    'admin_username' => 'fixture-admin',
    'admin_password_hash' => password_hash('fixture-admin-password', PASSWORD_DEFAULT),
]);
if (!in_array($config['db_host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Tests require a local database server.');
}
function config(): array { global $config; return $config; }
function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
function rejects(callable $operation, string $text): void
{
    try {
        $operation();
    } catch (DomainException | RuntimeException $ex) {
        check(str_contains($ex->getMessage(), $text), 'Unexpected rejection: ' . $ex->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $text);
}
define('GROCERY_ADMIN', true);
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/provision.php';
require __DIR__ . '/../src/admin_auth.php';
require __DIR__ . '/../src/admin_lib.php';
require __DIR__ . '/../src/layout.php';

$server = db_connect(null);
$created = [];
try {
    foreach (['auth', 'template', 'pool', 'other', 'dirty', 'protected-test'] as $name) {
        $database = $prefix . $name;
        $server->exec('CREATE DATABASE `' . $database . '`');
        $created[] = $database;
    }
    $auth = auth_db();
    $auth->exec(file_get_contents(__DIR__ . '/../sql/auth_schema.sql'));
    $identityFixture = new class(
        'mysql:host=' . $config['db_host'] . ';port=' . $config['db_port'] . ';dbname=' . $config['auth_db'],
        $config['db_user'], $config['db_pass']
    ) extends PDO {
        public string $connectionStatus = '192.0.2.1 via TCP/IP';
        public function getAttribute(int $attribute): mixed
        {
            return $attribute === PDO::ATTR_CONNECTION_STATUS ? $this->connectionStatus : parent::getAttribute($attribute);
        }
    };
    $firstIdentity = database_identity($identityFixture);
    $identityFixture->connectionStatus = '192.0.2.2 via TCP/IP';
    check(database_identity($identityFixture) !== $firstIdentity,
        'Same-named databases on different endpoints must stay distinct even with identical server hostnames.');
    $identityFixture->connectionStatus = 'Localhost via UNIX socket';
    $localIdentity = database_identity($identityFixture);
    $identityFixture->connectionStatus = '127.0.0.1 via TCP/IP';
    check(database_identity($identityFixture) === $localIdentity, 'Local endpoint aliases must identify one database.');
    $template = template_db();
    $template->exec(file_get_contents(__DIR__ . '/../sql/template_schema.sql'));
    $template->exec("INSERT INTO meal_times (id, name) VALUES (1, 'Supper')");
    $template->exec("INSERT INTO items (id, name) VALUES (1, 'Fixture ingredient')");
    $template->exec("INSERT INTO recipes (id, name, meal_time_id) VALUES (1, 'Fixture recipe', 1)");
    $template->exec("INSERT INTO shopping_lists (id, name, status, created_at) VALUES (1, 'Template list', 'done', NOW())");

    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    admin_session_boot();
    $_SESSION['account_id'] = 123;
    check(!admin_authenticated(), 'A household session must not authenticate as admin.');
    check(!admin_login('fixture-admin', 'wrong'), 'Wrong passwords must fail.');
    check(admin_login('fixture-admin', 'fixture-admin-password'), 'Separate admin login must work.');
    check(admin_authenticated() && !isset($_SESSION['account_id']), 'Admin login must clear household identity.');
    check(session_get_cookie_params()['path'] === '/grocery-test/admin.php', 'Admin cookie must be scoped separately.');
    check(url('items', ['edit' => 1]) === '/grocery-test/admin.php?p=items&edit=1', 'Editor URLs must stay in admin.');
    $oldHash = $config['admin_password_hash'];
    $config['admin_password_hash'] = password_hash('replacement-fixture', PASSWORD_DEFAULT);
    check(!admin_authenticated(), 'Changing admin credentials must invalidate existing admin sessions.');
    $config['admin_password_hash'] = $oldHash;
    for ($i = 0; $i < 5; $i++) { check(!admin_login('fixture-admin', 'wrong'), 'Invalid login must fail.'); }
    check(!admin_login('fixture-admin', 'fixture-admin-password'), 'Persistent throttle must block after five failures.');
    $auth->exec('UPDATE admin_login_attempts SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND)');
    check(admin_login('fixture-admin', 'fixture-admin-password'), 'Expired throttle must allow login.');

    $pool = $prefix . 'pool';
    $input = ['db_name' => $pool, 'db_host' => '', 'db_user' => '', 'db_pass' => $config['db_pass']];
    $poolId = admin_register_database($input);
    rejects(static fn() => admin_register_database($input), 'already registered');
    $invalid = $input;
    $invalid['db_name'] = 'anything;dbname=' . $config['auth_db'];
    rejects(static fn() => admin_register_database($invalid), 'Invalid database');
    $protected = $input;
    $protected['db_name'] = $config['template_db'];
    rejects(static fn() => admin_register_database($protected), 'protected');
    $dirty = $input;
    $dirty['db_name'] = $prefix . 'dirty';
    db_connect($dirty['db_name'])->exec('CREATE TABLE retained (id INT PRIMARY KEY)');
    rejects(static fn() => admin_register_database($dirty), 'completely blank');
    check(count(array_filter(admin_database_inventory(), static fn(array $g): bool => $g['available'])) === 1,
        'Only verified registered blank databases are available.');
    db_exec($auth, 'INSERT INTO accounts (db_name, created_at) VALUES (?, NOW())', [$pool]);
    check(count(array_filter(admin_database_inventory(), static fn(array $g): bool => $g['available'])) === 1,
        'Duplicate registry rows must not inflate availability.');

    $accountId = create_account('First fixture', 'fixture-account-password');
    $target = db_connect($pool);
    check(count(array_filter(admin_database_inventory(), static fn(array $g): bool => $g['available'])) === 0,
        'Linked databases must not count as available.');
    rejects(static fn() => admin_reset_database($accountId, $pool), 'linked database');
    rejects(static fn() => admin_delete_account($accountId, 'wrong confirmation'), 'Confirmation');
    $sharedId = create_account('Shared fixture', 'fixture-shared-password',
        ['db_name' => $pool, 'db_pass' => $config['db_pass']]);
    $originalHash = db_val($auth, 'SELECT password_hash FROM accounts WHERE id = ?', [$sharedId]);
    rejects(static fn() => admin_reset_account_password($sharedId, 'wrong', 'new', 'new'), 'Confirmation');
    rejects(static fn() => admin_reset_account_password($sharedId, 'Shared fixture', '', ''), 'nonempty');
    rejects(static fn() => admin_reset_account_password($sharedId, 'Shared fixture', 'new', 'other'), 'matching');
    $reservationId = (int)db_val($auth, 'SELECT id FROM accounts WHERE name IS NULL AND password_hash IS NULL LIMIT 1');
    rejects(static fn() => admin_reset_account_password($reservationId, '', 'new', 'new'), 'active account');
    check(db_val($auth, 'SELECT password_hash FROM accounts WHERE id = ?', [$sharedId]) === $originalHash,
        'Rejected resets must not change the password.');
    $replacementPassword = str_repeat('a', 80) . 'b';
    admin_reset_account_password($sharedId, 'Shared fixture', $replacementPassword, $replacementPassword);
    check(account_password_verify($replacementPassword, db_val($auth, 'SELECT password_hash FROM accounts WHERE id = ?', [$sharedId]))
        && !account_password_verify(str_repeat('a', 80) . 'c', db_val($auth, 'SELECT password_hash FROM accounts WHERE id = ?', [$sharedId]))
        && account_password_verify('fixture-account-password', db_val($auth, 'SELECT password_hash FROM accounts WHERE id = ?', [$accountId]))
        && (int)$target->query('SELECT COUNT(*) FROM items')->fetchColumn() === 1,
        'Reset must preserve the full password, other accounts, and shared household data.');
    check(!admin_delete_account($sharedId, 'Shared fixture'), 'Shared deletion must remove only one login.');
    check((int)$target->query('SELECT COUNT(*) FROM items')->fetchColumn() === 1, 'Shared data must survive login deletion.');
    check(db_row($auth, 'SELECT id FROM accounts WHERE id = ?', [$sharedId]) === null, 'Deleted login must be gone.');

    $otherInput = $input;
    $otherInput['db_name'] = $prefix . 'other';
    admin_register_database($otherInput);
    $otherId = create_account('Other fixture', 'fixture-other-password');
    $other = db_connect($otherInput['db_name']);
    $target->exec("INSERT INTO shopping_lists (id, name, status, created_at) VALUES
        (2, 'Old completed', 'done', '2020-01-01'), (3, 'Active', 'building', NOW()), (4, 'Keep completed', 'done', NOW())");
    $target->exec("INSERT INTO shopping_list_items (list_id, item_id) VALUES (2, 1), (3, 1), (4, 1)");
    rejects(static fn() => admin_delete_shopping_lists($accountId, [2, 3], $pool), 'not completed');
    check((int)$target->query('SELECT COUNT(*) FROM shopping_lists WHERE id = 2')->fetchColumn() === 1,
        'Invalid selection must not partially delete completed lists.');
    rejects(static fn() => admin_delete_shopping_lists($accountId, [2, 999], $pool), 'missing');
    rejects(static fn() => admin_delete_shopping_lists($accountId, [2], 'wrong'), 'Confirmation');
    check(admin_delete_shopping_lists($accountId, [2], $pool) === 1, 'Selected completed list must be removed.');
    check((int)$target->query('SELECT COUNT(*) FROM shopping_list_items WHERE list_id = 2')->fetchColumn() === 0,
        'Selected list lines must cascade.');
    check((int)$target->query('SELECT COUNT(*) FROM shopping_lists WHERE id IN (3,4)')->fetchColumn() === 2,
        'Active and unselected lists must survive.');
    check((int)$other->query('SELECT COUNT(*) FROM shopping_lists')->fetchColumn() === 1
        && (int)$template->query('SELECT COUNT(*) FROM shopping_lists')->fetchColumn() === 1,
        'Cleanup must not touch other households or the template.');
    db_exec($auth, 'INSERT INTO accounts (db_name, created_at) VALUES (?, NOW())', [$config['template_db']]);
    $templateRegistry = (int)$auth->lastInsertId();
    rejects(static fn() => admin_delete_shopping_lists($templateRegistry, [1], $config['template_db']), 'protected');
    rejects(static fn() => admin_reset_database($templateRegistry, $config['template_db']), 'protected');
    db_exec($auth, 'DELETE FROM accounts WHERE id = ?', [$templateRegistry]);

    $GLOBALS['template_editor_db'] = $template;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = [];
    $page = 'items';
    ob_start();
    require __DIR__ . '/../src/pages/items.php';
    $html = ob_get_clean();
    check(str_contains($html, 'Editing the template database') && str_contains($html, '/admin.php?p=categories'),
        'Reused template editor must clearly identify the template and keep its links in admin.');
    $template->exec("UPDATE items SET name = 'Template-only change' WHERE id = 1");
    check($target->query('SELECT name FROM items WHERE id = 1')->fetchColumn() === 'Fixture ingredient',
        'Template editing must not update an existing household.');
    unset($GLOBALS['template_editor_db']);

    $target->exec('CREATE VIEW fixture_view AS SELECT id FROM items');
    $target->exec('CREATE PROCEDURE fixture_procedure() SELECT 1');
    check(admin_delete_account($accountId, 'First fixture'), 'Final account deletion must clear the database.');
    check(admin_database_empty($target), 'Reset must remove tables, views and routines.');
    check(db_row($auth, 'SELECT id FROM accounts WHERE id = ?', [$accountId]) === null,
        'Old account ID must not become a reservation.');
    $_SESSION['account_id'] = $accountId;
    check(current_account() === null, 'A deleted account session must be rejected.');
    $reusedId = create_account('Reused fixture', 'fixture-reuse-password');
    check($reusedId !== $accountId && $target->query('SELECT name FROM items WHERE id = 1')->fetchColumn() === 'Template-only change',
        'Reused database must copy current template with a different account ID.');

    $config['provision_mode'] = 'auto';
    check(admin_delete_account($reusedId, 'Reused fixture'), 'Fixture must become reusable again.');
    $autoReuse = create_account('Auto reuse', 'fixture-auto-password');
    check(db_val($auth, 'SELECT db_name FROM accounts WHERE id = ?', [$autoReuse]) === $pool,
        'Auto mode must reuse available registered databases.');
    $autoName = account_db_name('Auto create');
    $created[] = $autoName;
    $newId = create_account('Auto create', 'fixture-auto-create-password');
    check(db_val($auth, 'SELECT db_name FROM accounts WHERE id = ?', [$newId]) === $autoName,
        'Auto mode must retain automatic creation when pool is exhausted.');
    db_exec($auth, "UPDATE accounts SET database_state = 'error' WHERE id = ?", [$otherId]);
    rejects(static fn() => create_account('Blocked attach', 'fixture-password',
        ['db_name' => $otherInput['db_name'], 'db_pass' => $config['db_pass']]), 'already exists');
    $config['provision_mode'] = 'attach';
    rejects(static fn() => create_account('Blocked attach', 'fixture-password',
        ['db_name' => $otherInput['db_name'], 'db_pass' => $config['db_pass']]), 'unavailable');
    check(count(array_filter(admin_database_inventory(), static fn(array $g): bool => $g['available'])) === 0,
        'Error-state databases must not count as available.');
    echo "Admin console tests passed.\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) { session_destroy(); }
    foreach (array_reverse($created) as $database) {
        $server->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
}
