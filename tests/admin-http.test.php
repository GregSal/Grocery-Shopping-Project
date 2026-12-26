<?php
declare(strict_types=1);

if (getenv('GROCERY_TEST_ALLOW_WRITES') !== '1') {
    echo "Admin HTTP test skipped (disposable local databases required).\n";
    exit(0);
}
$localFile = __DIR__ . '/../config.local.php';
$local = is_file($localFile) ? require $localFile : [];
$suffix = bin2hex(random_bytes(6));
$prefix = 'grocery_test_' . $suffix . '_';
$config = array_merge([
    'db_host' => '127.0.0.1', 'db_port' => 3306, 'db_user' => 'root', 'db_pass' => '',
], $local, [
    'auth_db' => $prefix . 'auth', 'template_db' => $prefix . 'template',
    'template_db_host' => null, 'template_db_user' => null, 'template_db_pass' => null,
    'account_db_prefix' => $prefix . 'acct_', 'provision_mode' => 'attach',
    'base_url' => '', 'session_name' => 'fixturehousehold', 'admin_session_name' => 'fixtureadmin',
    'admin_username' => 'fixture-admin', 'admin_password_hash' => password_hash('fixture-password', PASSWORD_DEFAULT),
]);
if (!in_array($config['db_host'], ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('Tests require a local database server.');
}
function config(): array { global $config; return $config; }
function check_http(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/provision.php';
require __DIR__ . '/../src/connection_file.php';

$server = db_connect(null);
$created = [];
$files = [];
$directories = [];
$process = null;
$pipes = [];
$root = sys_get_temp_dir() . '/grocery-admin-http-' . $suffix;
function fixture_directory(string $path): void
{
    global $directories;
    if (!is_dir($path)) {
        fixture_directory(dirname($path));
        if (!mkdir($path, 0700)) { throw new RuntimeException('Could not create test fixture directory.'); }
        $directories[] = $path;
    }
}
function fixture_file(string $path, string $contents): void
{
    global $files;
    fixture_directory(dirname($path));
    if (file_put_contents($path, $contents) === false) { throw new RuntimeException('Could not write test fixture.'); }
    chmod($path, 0600);
    $files[] = $path;
}
try {
    foreach (['auth', 'template', 'pool', 'import_blank', 'import_bad'] as $name) {
        $database = $prefix . $name;
        $server->exec('CREATE DATABASE `' . $database . '`');
        $created[] = $database;
    }
    auth_db()->exec(file_get_contents(__DIR__ . '/../sql/auth_schema.sql'));
    template_db()->exec(file_get_contents(__DIR__ . '/../sql/template_schema.sql'));
    template_db()->exec("INSERT INTO meal_times (id,name) VALUES (1,'Supper')");
    template_db()->exec("INSERT INTO items (id,name) VALUES (1,'HTTP fixture ingredient')");
    template_db()->exec("INSERT INTO recipes (id,name,meal_time_id) VALUES (1,'HTTP fixture recipe',1)");
    template_db()->exec("INSERT INTO stores (id,name) VALUES (1,'HTTP fixture store')");

    // The fixture app has its own private configuration; the real config is never modified.
    foreach (['src/*.php', 'src/pages/*.php', 'public/*.php', 'public/assets/css/*.css', 'public/assets/js/*.js'] as $pattern) {
        foreach (glob(dirname(__DIR__) . '/' . $pattern) as $source) {
            fixture_file($root . substr($source, strlen(dirname(__DIR__))), file_get_contents($source));
        }
    }
    fixture_file($root . '/config.local.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if ($socket === false) { throw new RuntimeException('Could not reserve test server port.'); }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', $root . '/public'], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not start fixture HTTP server.'); }
    fclose($pipes[0]);
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $ready = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
        if ($ready !== false) { fclose($ready); break; }
        usleep(20000);
    }
    check_http($ready !== false, 'Fixture HTTP server did not become ready.');

    $request = static function (string $path, array &$cookies, ?array $data = null, ?string $file = null) use ($address): array {
        $headers = ['Connection: close'];
        if ($cookies) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(
                static fn(string $name, string $value): string => $name . '=' . $value,
                array_keys($cookies), array_values($cookies)));
        }
        $body = $data === null ? '' : http_build_query($data);
        if ($file !== null) {
            $boundary = 'grocery-test-' . bin2hex(random_bytes(12));
            $body = '';
            foreach ($data ?? [] as $key => $value) {
                $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
            }
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"connection_file\"; filename=\"test.gdb\"\r\n"
                . "Content-Type: application/octet-stream\r\n\r\n" . $file . "\r\n--$boundary--\r\n";
            $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
        } elseif ($data !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => [
            'method' => $data === null ? 'GET' : 'POST', 'header' => implode("\r\n", $headers),
            'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        ]]);
        $response = file_get_contents('http://' . $address . $path, false, $context);
        if ($response === false) { throw new RuntimeException('Fixture HTTP request failed.'); }
        $status = (int)explode(' ', $http_response_header[0])[1];
        $location = '';
        $responseHeaders = [];
        foreach ($http_response_header as $header) {
            if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $header, $match)) { $cookies[$match[1]] = $match[2]; }
            if (stripos($header, 'Location: ') === 0) { $location = substr($header, 10); }
            if (str_contains($header, ':')) {
                [$headerName, $headerValue] = explode(':', $header, 2);
                $responseHeaders[strtolower($headerName)] = trim($headerValue);
            }
        }
        return ['status' => $status, 'body' => $response, 'location' => $location, 'headers' => $responseHeaders];
    };
    $token = static function (array $response): string {
        check_http(preg_match('/name="csrf" value="([^"]+)"/', $response['body'], $match) === 1, 'Missing CSRF field.');
        return $match[1];
    };
    $adminCookies = [];
    $householdCookies = [];
    $response = $request('/admin.php?p=databases', $adminCookies);
    check_http($response['status'] === 302 && $response['location'] === '/admin.php?p=login', 'Admin routes must require separate login.');
    $response = $request('/admin.php?p=login', $adminCookies);
    $csrf = $token($response);
    $bad = $request('/admin.php?p=login', $adminCookies, ['csrf' => 'wrong', 'username' => 'fixture-admin', 'password' => 'fixture-password']);
    check_http($bad['status'] === 400, 'Admin login must verify CSRF.');
    $response = $request('/admin.php?p=login', $adminCookies, ['csrf' => $csrf, 'username' => 'fixture-admin', 'password' => 'fixture-password']);
    check_http($response['status'] === 302 && $response['location'] === '/admin.php?p=databases', 'Admin login redirect must stay separate.');
    $response = $request('/admin.php?p=databases', $adminCookies);
    $csrf = $token($response);
    $response = $request('/admin.php?p=databases', $adminCookies, [
        'csrf' => $csrf, 'action' => 'register', 'db_name' => $prefix . 'pool',
        'db_host' => '', 'db_user' => '', 'db_pass' => $config['db_pass'],
    ]);
    check_http($response['status'] === 302, 'Database registration must use POST/redirect/get.');
    $response = $request('/admin.php?p=databases', $adminCookies);
    check_http(str_contains($response['body'], '1 verified blank database(s) available.'), 'HTTP inventory must report exact blank count.');
    $waitingCookies = [];
    $waitingSignup = $request('/index.php?p=signup', $waitingCookies);
    $lock = 'grocery_attach_' . substr(hash('sha256', config()['auth_db']), 0, 40);
    $owner = db_connect(config()['auth_db']);
    check_http((int)db_val($owner, 'SELECT GET_LOCK(?, 1)', [$lock]) === 1, 'Could not acquire lifecycle fixture lock.');
    $clientCode = <<<'PHP'
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$context = stream_context_create(['http' => [
    'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: " . $input['cookie'],
    'content' => http_build_query($input['data']), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
]]);
$body = file_get_contents($input['url'], false, $context);
if ($body === false) { exit(1); }
echo (int)explode(' ', $http_response_header[0])[1];
PHP;
    $client = proc_open([PHP_BINARY, '-r', $clientCode], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $clientPipes);
    check_http(is_resource($client), 'Could not start concurrent signup client.');
    try {
        fwrite($clientPipes[0], json_encode([
            'url' => 'http://' . $address . '/index.php?p=signup',
            'cookie' => $config['session_name'] . '=' . $waitingCookies[$config['session_name']],
            'data' => ['csrf' => $token($waitingSignup), 'name' => 'Concurrent HTTP household',
                'password' => 'fixture-concurrent-password', 'password2' => 'fixture-concurrent-password',
                'database_choice' => 'reserved'],
        ], JSON_THROW_ON_ERROR));
        fclose($clientPipes[0]);
        $blocked = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $blocked = (int)db_val($owner, 'SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE DB = ? AND STATE = ?', [$config['auth_db'], 'User lock']) > 0;
            if ($blocked) { break; }
            usleep(20000);
        }
        check_http($blocked, 'Signup must wait for the same lifecycle lock used by administration.');
        db_exec($owner, "UPDATE accounts SET database_state = 'maintenance'");
    } finally {
        db_val($owner, 'SELECT RELEASE_LOCK(?)', [$lock]);
        $clientResult = stream_get_contents($clientPipes[1]);
        $clientError = stream_get_contents($clientPipes[2]);
        fclose($clientPipes[1]);
        fclose($clientPipes[2]);
        $clientExit = proc_close($client);
    }
    check_http($clientExit === 0 && $clientError === '' && $clientResult === '200',
        'Waiting signup must recheck maintenance state rather than claim a clearing database.');
    check_http(db_row(auth_db(), 'SELECT id FROM accounts WHERE name = ?', ['Concurrent HTTP household']) === null,
        'Concurrent signup must not claim a maintenance database.');
    db_exec($owner, "UPDATE accounts SET database_state = 'ready'");
    $response = $request('/index.php?p=items', $adminCookies);
    check_http($response['location'] === '/?p=login', 'Admin identity must not log into the household app.');
    $response = $request('/index.php?p=signup', $householdCookies);
    $response = $request('/index.php?p=signup', $householdCookies, [
        'csrf' => $token($response), 'name' => 'HTTP household', 'password' => 'fixture-household-password',
        'password2' => 'fixture-household-password', 'database_choice' => 'reserved',
    ]);
    check_http($response['location'] === '/?p=home', 'Normal signup must still work.');
    $oldHouseholdCookies = $householdCookies;
    $response = $request('/admin.php?p=items', $householdCookies);
    check_http($response['location'] === '/admin.php?p=login', 'Household identity must not grant admin access.');
    $account = db_row(auth_db(), 'SELECT * FROM accounts WHERE name = ?', ['HTTP household']);
    check_http($account !== null, 'Fixture signup must create an account.');
    $databasePage = $request('/admin.php?p=databases', $adminCookies);
    $exportInput = ['csrf' => $token($databasePage), 'action' => 'export', 'id' => $account['id'],
        'file_password' => 'file-secret', 'file_password_confirm' => 'file-secret', 'confirm_export' => 'yes'];
    $bad = $request('/admin.php?p=databases', $adminCookies, array_replace($exportInput, ['csrf' => 'wrong']));
    check_http($bad['status'] === 400, 'Export must verify CSRF.');
    $unauthorized = [];
    $adminLoginPage = $request('/admin.php?p=login', $unauthorized);
    $bad = $request('/admin.php?p=databases', $unauthorized, array_replace($exportInput, ['csrf' => $token($adminLoginPage)]));
    check_http($bad['location'] === '/admin.php?p=login', 'Export must require administrator authentication.');
    $export = $request('/admin.php?p=databases', $adminCookies, $exportInput);
    check_http($export['status'] === 200 && ($export['headers']['content-type'] ?? '') === 'application/octet-stream'
        && str_contains($export['headers']['content-disposition'] ?? '', 'attachment')
        && str_contains($export['headers']['cache-control'] ?? '', 'no-store'),
        'Admin export must return a non-cacheable attachment.');
    $connectionFile = $export['body'];
    $fileDetails = connection_file_decode($connectionFile, 'file-secret');
    check_http($fileDetails['db_name'] === $prefix . 'pool' && $fileDetails['db_port'] === (int)$config['db_port'],
        'Export must contain the selected effective connection and port.');
    db_exec(auth_db(), 'INSERT INTO accounts (db_name, created_at) VALUES (?, NOW())', [$config['auth_db']]);
    $protectedId = (int)auth_db()->lastInsertId();
    $bad = $request('/admin.php?p=databases', $adminCookies, array_replace($exportInput, ['id' => $protectedId]));
    check_http($bad['status'] === 302, 'Protected database exports must be rejected.');
    $protectedPage = $request('/admin.php?p=databases', $adminCookies);
    check_http(str_contains($protectedPage['body'], 'protected'), 'Protected export rejection must be visible.');
    db_exec(auth_db(), 'DELETE FROM accounts WHERE id = ?', [$protectedId]);
    $importCookies = [];
    $signupPage = $request('/index.php?p=signup', $importCookies);
    $signupInput = ['csrf' => $token($signupPage), 'name' => 'Imported HTTP household',
        'password' => 'import-fixture-password', 'password2' => 'import-fixture-password',
        'database_choice' => 'import', 'file_password' => 'incorrect'];
    $bad = $request('/index.php?p=signup', $importCookies, $signupInput, $connectionFile);
    check_http(str_contains($bad['body'], 'incorrect') && db_row(auth_db(), 'SELECT id FROM accounts WHERE name = ?', ['Imported HTTP household']) === null,
        'A wrong file password must not create a signup.');
    $validInput = array_replace($signupInput, ['file_password' => 'file-secret']);
    $protectedFile = connection_file_encode(array_replace($fileDetails, ['db_name' => $config['auth_db']]), 'file-secret');
    $bad = $request('/index.php?p=signup', $importCookies, $validInput, $protectedFile);
    check_http(str_contains($bad['body'], 'protected') && db_row(auth_db(), 'SELECT id FROM accounts WHERE name = ?', ['Imported HTTP household']) === null,
        'Signup must reject protected databases even in a valid encrypted file.');
    db_connect($prefix . 'import_bad')->exec('CREATE TABLE unrelated (id INT)');
    $incompatibleFile = connection_file_encode(array_replace($fileDetails, ['db_name' => $prefix . 'import_bad']), 'file-secret');
    $bad = $request('/index.php?p=signup', $importCookies, $validInput, $incompatibleFile);
    check_http(str_contains($bad['body'], 'required household schema') && db_row(auth_db(), 'SELECT id FROM accounts WHERE name = ?', ['Imported HTTP household']) === null,
        'Signup must reject incompatible nonempty databases.');
    $config['provision_mode'] = 'auto';
    file_put_contents($root . '/config.local.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    try {
        $response = $request('/index.php?p=signup', $importCookies, array_replace($signupInput, ['file_password' => 'file-secret']), $connectionFile);
        check_http($response['location'] === '/?p=home', 'Signup in auto mode must attach the imported existing database.');
    } finally {
        $config['provision_mode'] = 'attach';
        file_put_contents($root . '/config.local.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    }
    $imported = db_row(auth_db(), 'SELECT id, db_name, db_port FROM accounts WHERE name = ?', ['Imported HTTP household']);
    check_http($imported !== null && $imported['db_name'] === $prefix . 'pool'
        && (int)$imported['db_port'] === (int)$config['db_port'], 'Imported signup must retain the port and share the household.');
    $adminAccountsPage = $request('/admin.php?p=accounts', $adminCookies);
    $response = $request('/admin.php?p=accounts', $adminCookies, [
        'csrf' => $token($adminAccountsPage), 'action' => 'delete-account', 'id' => $imported['id'], 'confirmation' => 'Imported HTTP household',
    ]);
    check_http($response['status'] === 302, 'Temporary shared login must be removable without clearing the database.');
    $blankFile = connection_file_encode(array_replace($fileDetails, ['db_name' => $prefix . 'import_blank']), 'file-secret');
    $blankCookies = [];
    $blankSignup = $request('/index.php?p=signup', $blankCookies);
    $blankInput = array_replace($signupInput, ['csrf' => $token($blankSignup), 'name' => 'Blank import fixture', 'file_password' => 'file-secret']);
    $response = $request('/index.php?p=signup', $blankCookies, $blankInput, $blankFile);
    check_http($response['location'] === '/?p=home'
        && db_val(db_connect($prefix . 'import_blank'), 'SELECT name FROM items WHERE id = 1') === 'HTTP fixture ingredient',
        'Signup import in attach mode must initialize a blank database from the template.');
    $adminAccounts = $request('/admin.php?p=accounts', $adminCookies);
    check_http(str_contains($adminAccounts['body'], 'Reset password'), 'The Accounts page must offer password reset.');
    $resetInput = [
        'csrf' => $token($adminAccounts), 'action' => 'reset-password', 'id' => $account['id'],
        'confirmation' => 'HTTP household', 'new_password' => 'new-test-password', 'password_confirm' => 'new-test-password',
    ];
    $bad = $request('/admin.php?p=accounts', $adminCookies, array_replace($resetInput, ['csrf' => 'wrong']));
    check_http($bad['status'] === 400 && password_verify('fixture-household-password', db_val(auth_db(), 'SELECT password_hash FROM accounts WHERE id = ?', [$account['id']])),
        'Password reset must reject invalid CSRF.');
    $anonymousAdmin = [];
    $adminLogin = $request('/admin.php?p=login', $anonymousAdmin);
    $bad = $request('/admin.php?p=accounts', $anonymousAdmin, array_replace($resetInput, ['csrf' => $token($adminLogin)]));
    check_http($bad['location'] === '/admin.php?p=login', 'Password reset must require administrator authentication.');
    $bad = $request('/admin.php?p=accounts', $adminCookies, array_replace($resetInput, ['password_confirm' => 'wrong']));
    check_http($bad['status'] === 302 && password_verify('fixture-household-password', db_val(auth_db(), 'SELECT password_hash FROM accounts WHERE id = ?', [$account['id']])),
        'Mismatched passwords must not alter the account.');
    $response = $request('/admin.php?p=accounts', $adminCookies, $resetInput);
    check_http($response['status'] === 302, 'Password reset must use POST/redirect/get.');
    $existingSession = $request('/index.php?p=items', $householdCookies);
    check_http($existingSession['status'] === 200, 'A reset must not terminate existing signed-in sessions.');
    $adminAccounts = $request('/admin.php?p=accounts', $adminCookies);
    check_http(!str_contains($adminAccounts['body'], 'new-test-password'), 'Reset passwords must never be rendered.');
    $testCookies = [];
    $testLogin = $request('/index.php?p=login', $testCookies);
    $bad = $request('/index.php?p=login', $testCookies, [
        'csrf' => $token($testLogin), 'name' => 'HTTP household', 'password' => 'fixture-household-password',
    ]);
    check_http(str_contains($bad['body'], 'Wrong account name or password.'), 'The old password must stop working.');
    $testLogin = $request('/index.php?p=login', $testCookies);
    $response = $request('/index.php?p=login', $testCookies, [
        'csrf' => $token($testLogin), 'name' => 'HTTP household', 'password' => 'new-test-password',
    ]);
    check_http($response['location'] === '/?p=home', 'The reset password must work with login.');
    $response = $request('/admin.php?p=accounts', $adminCookies, array_replace($resetInput, [
        'new_password' => 'fixture-household-password', 'password_confirm' => 'fixture-household-password',
    ]));
    check_http($response['status'] === 302, 'The fixture password must be restored.');
    $accountPage = $request('/index.php?p=account', $householdCookies);
    check_http($accountPage['status'] === 200 && str_contains($accountPage['body'], 'data-account-unlock')
        && !str_contains($accountPage['body'], 'Database connection'),
        'Account settings must be hidden until the current password is verified.');
    $accountCsrf = $token($accountPage);
    $lockedExport = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $accountCsrf, 'action' => 'export', 'current_password' => 'fixture-household-password',
        'file_password' => 'file-secret', 'file_password_confirm' => 'file-secret', 'confirm_export' => 'yes',
    ]);
    check_http(!isset($lockedExport['headers']['content-disposition']) && str_contains($lockedExport['body'], 'Enter your current account password to open Account.'),
        'Account export must not bypass the account unlock.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $accountCsrf, 'action' => 'name', 'current_password' => 'fixture-household-password', 'name' => 'Unexpected rename',
    ]);
    check_http(str_contains($response['body'], 'Enter your current account password to open Account.')
        && db_val(auth_db(), 'SELECT name FROM accounts WHERE id = ?', [$account['id']]) === 'HTTP household',
        'Account changes must not bypass the access prompt.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => 'wrong', 'action' => 'unlock', 'current_password' => 'fixture-household-password',
    ]);
    check_http($response['status'] === 400, 'Unlock must verify CSRF.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $accountCsrf, 'action' => 'unlock', 'current_password' => 'incorrect',
    ]);
    check_http(str_contains($response['body'], 'Current account password is incorrect.')
        && !str_contains($response['body'], 'Database connection'), 'Wrong passwords must not unlock Account.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $accountCsrf, 'action' => 'unlock', 'current_password' => 'fixture-household-password',
    ]);
    check_http($response['status'] === 302 && $response['location'] === '/?p=account', 'Unlock must redirect to Account.');
    $accountPage = $request('/index.php?p=account', $householdCookies);
    check_http($accountPage['status'] === 200 && str_contains($accountPage['body'], 'Database connection')
        && !str_contains($accountPage['body'], 'fixture-household-password'), 'Account page must not display passwords.');
    $accountExport = [
        'csrf' => $token($accountPage), 'action' => 'export', 'current_password' => 'fixture-household-password',
        'file_password' => 'account-file-password', 'file_password_confirm' => 'account-file-password', 'confirm_export' => 'yes',
    ];
    $bad = $request('/index.php?p=account', $householdCookies, array_replace($accountExport, ['current_password' => 'wrong']));
    check_http(str_contains($bad['body'], 'Current account password is incorrect.'), 'Account export must recheck the account password.');
    $export = $request('/index.php?p=account', $householdCookies, $accountExport);
    check_http(($export['headers']['content-type'] ?? '') === 'application/octet-stream'
        && connection_file_decode($export['body'], 'account-file-password')['db_name'] === $prefix . 'pool',
        'Account export must provide an encrypted file for its current database.');
    $importInput = ['csrf' => $token($accountPage), 'action' => 'import', 'current_password' => 'fixture-household-password',
        'file_password' => 'bad', 'confirm_database' => 'yes'];
    $bad = $request('/index.php?p=account', $householdCookies, array_replace($importInput, ['current_password' => 'wrong']), $export['body']);
    check_http(str_contains($bad['body'], 'Current account password is incorrect.'),
        'Account import must verify the current account password.');
    $bad = $request('/index.php?p=account', $householdCookies, $importInput, $export['body']);
    check_http(str_contains($bad['body'], 'incorrect')
        && db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$account['id']]) === $prefix . 'pool',
        'Incorrect file passwords must leave the account database unchanged.');
    $response = $request('/index.php?p=account', $householdCookies, array_replace($importInput, ['file_password' => 'file-secret']), $blankFile);
    check_http($response['location'] === '/?p=account'
        && db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$account['id']]) === $prefix . 'import_blank'
        && db_val(db_connect($prefix . 'pool'), 'SELECT name FROM items WHERE id = 1') === 'HTTP fixture ingredient',
        'Account import must switch households without changing the previous data.');
    $response = $request('/index.php?p=account', $householdCookies, array_replace($importInput, ['file_password' => 'account-file-password']), $export['body']);
    check_http($response['location'] === '/?p=account'
        && db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$account['id']]) === $prefix . 'pool',
        'Account import must be able to reconnect to the previous household.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $token($accountPage), 'action' => 'password', 'current_password' => 'incorrect',
        'new_password' => 'x', 'password_confirm' => 'x',
    ]);
    check_http(str_contains($response['body'], 'Current account password is incorrect.'),
        'An unlocked page must still verify the password on every change.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $token($accountPage), 'action' => 'password', 'current_password' => 'fixture-household-password',
        'new_password' => 'x', 'password_confirm' => 'x',
    ]);
    check_http($response['status'] === 302, 'Changing to a nonempty short password must succeed.');
    $loginCookies = [];
    $loginPage = $request('/index.php?p=login', $loginCookies);
    $response = $request('/index.php?p=login', $loginCookies, [
        'csrf' => $token($loginPage), 'name' => 'HTTP household', 'password' => 'x',
    ]);
    check_http($response['location'] === '/?p=home', 'A changed password must work with login.');
    $accountPage = $request('/index.php?p=account', $householdCookies);
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $token($accountPage), 'action' => 'password', 'current_password' => 'x',
        'new_password' => 'fixture-household-password', 'password_confirm' => 'fixture-household-password',
    ]);
    check_http($response['status'] === 302, 'The changed password must authorize subsequent changes.');
    $oldHouseholdCookies = $householdCookies;
    $accountPage = $request('/index.php?p=account', $householdCookies);
    $csrf = $token($accountPage);
    $bad = $request('/index.php?p=account', $householdCookies, [
        'csrf' => 'wrong', 'action' => 'disconnect', 'current_password' => 'fixture-household-password',
        'confirm_database' => 'yes',
    ]);
    check_http($bad['status'] === 400 && db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$account['id']]) === $prefix . 'pool',
        'Account changes must reject invalid CSRF.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $csrf, 'action' => 'disconnect', 'current_password' => 'fixture-household-password',
        'confirm_database' => 'yes',
    ]);
    check_http($response['status'] === 302 && $response['location'] === '/?p=account', 'Disconnect must redirect to Account.');
    $response = $request('/index.php?p=items', $householdCookies);
    check_http($response['status'] === 302 && $response['location'] === '/?p=account',
        'Disconnected accounts must be redirected before accessing household data.');
    $accountPage = $request('/index.php?p=account', $householdCookies);
    check_http($accountPage['status'] === 200 && str_contains($accountPage['body'], 'data-account-unlock')
        && !str_contains($accountPage['body'], 'No household database is connected.'),
        'Leaving Account must lock it, including for disconnected users.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $token($accountPage), 'action' => 'unlock', 'current_password' => 'fixture-household-password',
    ]);
    check_http($response['status'] === 302, 'Disconnected users must be able to unlock Account.');
    $accountPage = $request('/index.php?p=account', $householdCookies);
    check_http(str_contains($accountPage['body'], 'No household database is connected.'),
        'Unlocked disconnected users must be able to access Account.');
    $response = $request('/index.php?p=account', $householdCookies, [
        'csrf' => $token($accountPage), 'action' => 'connect', 'current_password' => 'fixture-household-password',
        'confirm_database' => 'yes', 'db_name' => $prefix . 'pool', 'db_host' => '', 'db_user' => '',
        'password_choice' => 'replace', 'db_pass' => $config['db_pass'],
    ]);
    check_http($response['status'] === 302 && db_val(auth_db(), 'SELECT db_name FROM accounts WHERE id = ?', [$account['id']]) === $prefix . 'pool',
        'A disconnected user must be able to reconnect.');
    $response = $request('/index.php?p=items', $householdCookies);
    check_http($response['status'] === 200, 'Household routes must work after reconnecting.');
    $target = db_connect($prefix . 'pool');
    $target->exec("INSERT INTO shopping_lists (id,name,status,created_at) VALUES
        (1,'Old HTTP list','done','2020-01-01'), (2,'Active HTTP list','building',NOW())");
    $target->exec('INSERT INTO shopping_list_items (list_id,item_id) VALUES (1,1),(2,1)');
    $path = '/admin.php?p=shopping-lists&database=' . $account['id'];
    $response = $request($path, $adminCookies);
    check_http(str_contains($response['body'], 'Old HTTP list') && str_contains($response['body'], 'disabled'), 'List browser must show completed and protected active lists.');
    $csrf = $token($response);
    $bad = $request($path, $adminCookies, ['csrf' => 'wrong', 'action' => 'delete-lists', 'database' => $account['id'], 'lists' => [1], 'confirmation' => $prefix . 'pool']);
    check_http($bad['status'] === 400, 'Cleanup must reject invalid CSRF.');
    $preview = $request($path, $adminCookies, ['csrf' => $csrf, 'action' => 'preview', 'database' => $account['id'], 'lists' => [1]]);
    check_http(str_contains($preview['body'], 'Confirm removal') && str_contains($preview['body'], '2020-01-01'), 'Cleanup must preview exact selected lists.');
    $response = $request($path, $adminCookies, ['csrf' => $token($preview), 'action' => 'delete-lists', 'database' => $account['id'], 'lists' => [1], 'confirmation' => $prefix . 'pool']);
    check_http($response['status'] === 302 && (int)$target->query('SELECT COUNT(*) FROM shopping_lists')->fetchColumn() === 1, 'HTTP cleanup must remove only selected completed lists.');
    $response = $request('/admin.php?p=items', $adminCookies);
    check_http(str_contains($response['body'], 'Editing the template database'), 'Template editor must be visibly separate.');
    foreach (['recipes', 'recipe&id=1', 'stores', 'store&id=1', 'categories', 'tags', 'people', 'seasons', 'complexity', 'meal-times'] as $tab) {
        $tabResponse = $request('/admin.php?p=' . $tab, $adminCookies);
        check_http($tabResponse['status'] === 200 && str_contains($tabResponse['body'], 'Editing the template database'),
            'Template editor failed: ' . $tab);
    }
    $response = $request('/admin.php?p=items', $adminCookies, [
        'csrf' => $token($response), 'action' => 'update', 'id' => 1, 'name' => 'HTTP template change',
        'category_id' => '', 'default_qty' => '', 'default_unit' => '', 'details' => '', 'keeps_for' => '', 'active' => 1,
    ]);
    check_http($response['status'] === 302 && str_starts_with($response['location'], '/admin.php?p=items'), 'Template save must stay in admin.');
    check_http(template_db()->query('SELECT name FROM items WHERE id=1')->fetchColumn() === 'HTTP template change'
        && $target->query('SELECT name FROM items WHERE id=1')->fetchColumn() === 'HTTP fixture ingredient', 'Template HTTP editing must preserve household data.');
    $mealTimes = $request('/admin.php?p=meal-times&edit=1', $adminCookies);
    $mealTimes = $request('/admin.php?p=meal-times', $adminCookies, [
        'csrf' => $token($mealTimes), 'action' => 'update', 'id' => 1, 'name' => 'Supper', 'sort_order' => 0,
    ]);
    check_http($mealTimes['status'] === 302 && (int)template_db()->query('SELECT enabled FROM meal_times WHERE id=1')->fetchColumn() === 0
        && (int)$target->query('SELECT enabled FROM meal_times WHERE id=1')->fetchColumn() === 1,
        'New meal-time editor must save enabled state only in the template.');
    $response = $request('/admin.php?p=menu', $adminCookies);
    check_http($response['status'] === 200 && !str_contains($response['body'], 'value="toggle_skip"'), 'Template menu must exclude date skips.');
    $response = $request('/admin.php?p=menu', $adminCookies, ['csrf' => $token($response), 'action' => 'toggle_skip', 'date' => '2020-01-01', 'meal_time_id' => 1]);
    check_http($response['status'] === 302 && (int)template_db()->query('SELECT COUNT(*) FROM menu_skips')->fetchColumn() === 0, 'Forged template skip requests must not change data.');
    $response = $request('/admin.php?p=accounts', $adminCookies);
    $response = $request('/admin.php?p=accounts', $adminCookies, [
        'csrf' => $token($response), 'action' => 'delete-account', 'id' => $account['id'], 'confirmation' => 'HTTP household',
    ]);
    check_http($response['status'] === 302 && !$target->query('SHOW TABLES')->fetchAll(), 'Final deletion over HTTP must clear the household.');
    $response = $request('/index.php?p=items', $oldHouseholdCookies);
    check_http($response['location'] === '/?p=login', 'Deleted household sessions must be invalidated.');
    $response = $request('/index.php?p=signup', $householdCookies);
    $response = $request('/index.php?p=signup', $householdCookies, [
        'csrf' => $token($response), 'name' => 'HTTP replacement', 'password' => 'fixture-replacement-password',
        'password2' => 'fixture-replacement-password', 'database_choice' => 'reserved',
    ]);
    check_http($response['location'] === '/?p=home', 'Cleared database must be reusable over HTTP.');
    $response = $request('/index.php?p=items', $oldHouseholdCookies);
    check_http($response['location'] === '/?p=login', 'Old session must not become the replacement account.');
    $response = $request('/admin.php?p=logout', $adminCookies);
    check_http($response['status'] === 405, 'Admin logout must require POST.');
    $response = $request('/admin.php?p=databases', $adminCookies);
    $response = $request('/admin.php?p=logout', $adminCookies, ['csrf' => $token($response)]);
    check_http($response['location'] === '/admin.php?p=login', 'Admin logout must use separate login.');
    $response = $request('/index.php?p=items', $householdCookies);
    check_http($response['status'] === 200, 'Admin logout must preserve household login.');
    echo "Admin HTTP tests passed.\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        foreach ([1, 2] as $pipe) { fclose($pipes[$pipe]); }
        proc_close($process);
    }
    foreach (array_reverse($files) as $file) { unlink($file); }
    foreach (array_reverse($directories) as $directory) { rmdir($directory); }
    foreach (array_reverse($created) as $database) {
        $server->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
}
