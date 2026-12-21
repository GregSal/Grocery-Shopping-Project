<?php
declare(strict_types=1);

if (isset($argv[1])) {
    require __DIR__ . '/../src/config.php';
    require __DIR__ . '/../src/helpers.php';

    function account_db(): PDO
    {
        global $db;
        return $db;
    }

    function db_exec(PDO $db, string $sql, array $params = []): int
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    $db = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, category_id INTEGER,
        default_qty REAL, default_unit TEXT, details TEXT, keeps_for INTEGER, active INTEGER, stocked INTEGER)');
    $db->exec("INSERT INTO items VALUES (1, 'Existing', NULL, NULL, NULL, NULL, 7, 1, 0)");
    $input = json_decode(base64_decode($argv[1], true), true, flags: JSON_THROW_ON_ERROR);
    $_SESSION = ['csrf_token' => 'test-token'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = [];
    $_POST = [
        'csrf' => $input['csrf'] ?? 'test-token',
        'action' => $input['action'],
        'id' => '1',
        'name' => 'Edited',
        'keeps_for' => $input['value'],
        'active' => '1',
    ];
    register_shutdown_function(static function () use ($db): void {
        echo json_encode([
            'rows' => $db->query('SELECT name, keeps_for FROM items ORDER BY id')->fetchAll(),
            'flash' => $_SESSION['flash'] ?? [],
        ], JSON_THROW_ON_ERROR);
    });
    require __DIR__ . '/../src/pages/items.php';
    exit;
}

function run_case(string $action, mixed $value, ?string $csrf = null): array
{
    $input = ['action' => $action, 'value' => $value];
    if ($csrf !== null) {
        $input['csrf'] = $csrf;
    }
    $process = proc_open([PHP_BINARY, __FILE__, base64_encode(json_encode($input, JSON_THROW_ON_ERROR))], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start item input test.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') {
        throw new RuntimeException('Item input test failed: ' . $errors);
    }
    if ($csrf !== null && $csrf !== 'test-token') {
        $prefix = 'Invalid request token. Go back, reload the page and try again.';
        if (!str_starts_with($output, $prefix)) {
            throw new RuntimeException('Invalid CSRF token was not rejected.');
        }
        $output = substr($output, strlen($prefix));
    }
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

foreach (['' => null, '0' => 0, '0000' => 0, '2147483647' => 2147483647] as $input => $expected) {
    foreach (['add', 'update'] as $action) {
        $result = run_case($action, (string)$input);
        $row = $result['rows'][$action === 'add' ? 1 : 0];
        if ($row['keeps_for'] !== $expected || ($result['flash'][0]['type'] ?? '') !== 'ok') {
            throw new RuntimeException("Failed to save $action value '$input'.");
        }
    }
}
foreach (['-1', '1.5', '2147483648', '99999999999999999999', ['1']] as $input) {
    foreach (['add', 'update'] as $action) {
        $result = run_case($action, $input);
        if (count($result['rows']) !== 1 || $result['rows'][0]['keeps_for'] !== 7
            || ($result['flash'][0]['type'] ?? '') !== 'error') {
            throw new RuntimeException('Invalid input changed an item.');
        }
    }
}
$result = run_case('update', '0', 'wrong-token');
if ($result['rows'][0]['keeps_for'] !== 7) {
    throw new RuntimeException('Invalid CSRF request changed an item.');
}

echo "Item keeps-for input tests passed.\n";
