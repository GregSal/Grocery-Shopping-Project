<?php
declare(strict_types=1);

$writes = [];
$verified = false;
$redirectParams = [];

function account_db(): null { return null; }
function csrf_verify(): void { $GLOBALS['verified'] = true; }
function db_exec($db, string $sql, array $params): int
{
    if (!$GLOBALS['verified']) {
        throw new RuntimeException('Menu writes must verify CSRF first.');
    }
    $GLOBALS['writes'][] = [$sql, $params];
    return 1;
}
function flash(string $type, string $message): void {}
function redirect(string $page, array $params = []): never
{
    $GLOBALS['redirectParams'] = $params;
    throw new RuntimeException('redirect');
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'action' => 'save_weeks',
    'weeks' => ['1', '4'],
    'slot' => [
        1 => [1 => [3 => 'r12', 2 => 'l12']],
        2 => [1 => [3 => 'r99']],
        4 => [1 => [3 => '', 2 => 'r18']],
    ],
];

try {
    require __DIR__ . '/../src/pages/menu.php';
    throw new RuntimeException('Saving must redirect.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'redirect') {
        throw $error;
    }
}

$expected = [
    ['INSERT INTO menu_slots', [1, 1, 3, 12]],
    ['DELETE FROM menu_leftovers', [1, 1, 3]],
    ['DELETE FROM menu_slots', [1, 1, 2]],
    ['INSERT INTO menu_leftovers', [1, 1, 2, 12]],
    ['DELETE FROM menu_slots', [4, 1, 3]],
    ['DELETE FROM menu_leftovers', [4, 1, 3]],
    ['INSERT INTO menu_slots', [4, 1, 2, 18]],
    ['DELETE FROM menu_leftovers', [4, 1, 2]],
];
if (count($writes) !== count($expected)) {
    throw new RuntimeException('Only checked weeks should be saved.');
}
foreach ($expected as $index => [$sql, $params]) {
    if (!str_starts_with($writes[$index][0], $sql) || $writes[$index][1] !== $params) {
        throw new RuntimeException('Week recipe, leftover or empty-slot save differs at write ' . $index);
    }
}
if ($redirectParams !== ['week' => 1, 'weeks' => [1, 4]]) {
    throw new RuntimeException('Saving must retain the checked weeks.');
}
echo "Selected menu weeks tests passed.\n";
