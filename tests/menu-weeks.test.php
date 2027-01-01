<?php
declare(strict_types=1);

$writes = [];
$verified = false;
$redirectParams = [];

function account_db(): null { return null; }
function csrf_verify(): void { $GLOBALS['verified'] = true; }
function db_val($db, string $sql, array $params = []): mixed
{
    return str_contains($sql, 'meal_times') ? ($params[0] ?? null) : null;
}
function db_row($db, string $sql, array $params = []): ?array
{
    return null;
}
function db_exec($db, string $sql, array $params): int
{
    if (!$GLOBALS['verified']) {
        throw new RuntimeException('Menu writes must verify CSRF first.');
    }
    $GLOBALS['writes'][] = [$sql, $params];
    return 1;
}
class MenuTestDatabase
{
    private bool $inTransaction = false;
    public function beginTransaction(): void { $this->inTransaction = true; }
    public function commit(): void { $this->inTransaction = false; }
    public function rollBack(): void { $this->inTransaction = false; }
    public function inTransaction(): bool { return $this->inTransaction; }
    public function lastInsertId(): string { return '501'; }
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
        1 => [1 => [3 => 'r12', 2 => 'l12'], 2 => [4 => 'n: New meal ']],
        2 => [1 => [3 => 'r99']],
        4 => [1 => [3 => '', 2 => 'r18']],
    ],
];
$GLOBALS['template_editor_db'] = new MenuTestDatabase();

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
    ['INSERT INTO recipes', ['New meal', 4]],
    ['INSERT INTO menu_slots', [1, 2, 4, 501]],
    ['DELETE FROM menu_leftovers', [1, 2, 4]],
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
