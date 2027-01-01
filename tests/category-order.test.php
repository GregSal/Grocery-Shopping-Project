<?php
declare(strict_types=1);

class TestDatabase extends PDO
{
    public array $rows = [1 => 5, 2 => 10, 3 => 10];
    private ?array $original = null;
    public function __construct() {}
    public function beginTransaction(): bool { $this->original = $this->rows; return true; }
    public function inTransaction(): bool { return $this->original !== null; }
    public function commit(): bool { $this->original = null; return true; }
    public function rollBack(): bool { $this->rows = $this->original; $this->original = null; return true; }
}
class Redirected extends Exception {}

$db = new TestDatabase();
$messages = [];
function account_db(): PDO { global $db; return $db; }
function csrf_verify(): void {}
function flash(string $type, string $message): void { global $messages; $messages[] = [$type, $message]; }
function redirect(string $page): never { throw new Redirected(); }
function db_all(PDO $db, string $sql, array $params = []): array
{
    return array_map(static fn($id) => ['id' => $id], array_keys($db->rows));
}
function db_val(PDO $db, string $sql, array $params = []): int { return max($db->rows); }
function db_exec(PDO $db, string $sql, array $params = []): int
{
    if (str_starts_with($sql, 'UPDATE categories SET sort_order')) {
        $db->rows[$params[1]] = $params[0];
    } elseif (str_starts_with($sql, 'UPDATE categories SET name')) {
        if (str_contains($sql, 'sort_order')) { throw new RuntimeException('Rename changed ordering.'); }
    } elseif (str_starts_with($sql, 'INSERT INTO categories')) {
        $db->rows[4] = $params[1];
    } else {
        throw new RuntimeException('Unexpected SQL: ' . $sql);
    }
    return 1;
}
require __DIR__ . '/../src/lookup_crud.php';

function post(array $data): void
{
    global $messages;
    $messages = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $data;
    try {
        lookup_crud_page(['table' => 'categories', 'page' => 'categories', 'title' => 'Categories', 'reorder' => true]);
    } catch (Redirected $ex) {
        return;
    }
    throw new RuntimeException('Expected redirect.');
}
function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

post(['action' => 'reorder', 'ordered_ids' => '["3","1","2"]']);
check($db->rows === [1 => 2, 2 => 3, 3 => 1], 'Reordering must persist each position.');
foreach (['["1","1","2"]', '["1","2"]', '["1","2","99"]', '{"x":"1"}', 'not json'] as $invalid) {
    $before = $db->rows;
    post(['action' => 'reorder', 'ordered_ids' => $invalid]);
    check($db->rows === $before && $messages[0][0] === 'error', 'Invalid order must be rejected.');
    check(!$db->inTransaction(), 'Rejected reorder must close its transaction.');
}
post(['action' => 'update', 'id' => '1', 'name' => 'Renamed', 'sort_order' => '0']);
check($db->rows[1] === 2, 'Renaming must preserve the order.');
post(['action' => 'add', 'name' => 'New', 'sort_order' => '0']);
check($db->rows[4] === 4, 'New categories must be appended.');
echo "Category order tests passed.\n";
