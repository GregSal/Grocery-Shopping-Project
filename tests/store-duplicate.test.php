<?php
declare(strict_types=1);

require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/store_lib.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expect_duplicate_failure(PDO $db, int $storeId, string $name, string $exceptionClass): void
{
    $count = (int)db_val($db, 'SELECT COUNT(*) FROM stores');
    try {
        duplicate_store($db, $storeId, $name);
    } catch (Throwable $ex) {
        check($ex instanceof $exceptionClass, 'Unexpected exception: ' . $ex->getMessage());
        check(!$db->inTransaction(), 'Failed copy left a transaction open.');
        check((int)db_val($db, 'SELECT COUNT(*) FROM stores') === $count, 'Failed copy left a store behind.');
        return;
    }
    throw new RuntimeException('Expected duplication to fail.');
}

function test_database(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('CREATE TABLE stores (id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE UNIQUE, sort_order INTEGER NOT NULL)');
    $db->exec('CREATE TABLE store_sections (
        id INTEGER PRIMARY KEY, store_id INTEGER NOT NULL REFERENCES stores(id),
        name TEXT NOT NULL, sort_order INTEGER NOT NULL, UNIQUE (store_id, name))');
    $db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL, active INTEGER NOT NULL)');
    $db->exec('CREATE TABLE item_placements (
        id INTEGER PRIMARY KEY, store_id INTEGER NOT NULL REFERENCES stores(id),
        item_id INTEGER NOT NULL REFERENCES items(id), section_id INTEGER NOT NULL REFERENCES store_sections(id),
        UNIQUE (store_id, item_id))');
    $db->exec('CREATE TABLE shopping_lists (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
    return $db;
}

$db = test_database();
$otherAccount = test_database();
$db->exec("INSERT INTO stores VALUES (1, 'Source', 7), (2, 'Empty', 4)");
$db->exec("INSERT INTO store_sections VALUES (10, 1, 'Produce', 8), (11, 1, 'Frozen', 2)");
$db->exec("INSERT INTO items VALUES (1, 'Apple', 1), (2, 'Old item', 0), (3, 'Unplaced', 1)");
$db->exec('INSERT INTO item_placements VALUES (1, 1, 1, 10), (2, 1, 2, 11)');
$db->exec("INSERT INTO shopping_lists VALUES (1, 'Weekly')");
$otherAccount->exec("INSERT INTO stores VALUES (1, 'Other account', 0)");

duplicate_store($db, 1, '  Copy  ');
$copy = db_row($db, 'SELECT id, sort_order FROM stores WHERE name = ?', ['Copy']);
check($copy !== null && (int)$copy['sort_order'] === 7, 'Store name or sort order was not copied.');
$copyId = (int)$copy['id'];
$sections = db_all($db, 'SELECT id, name, sort_order FROM store_sections WHERE store_id = ? ORDER BY sort_order, id', [$copyId]);
check(count($sections) === 2, 'Incorrect section count.');
check($sections[0]['name'] === 'Frozen' && (int)$sections[0]['sort_order'] === 2
    && $sections[1]['name'] === 'Produce' && (int)$sections[1]['sort_order'] === 8, 'Route order was not preserved.');
check((int)$sections[0]['id'] !== 11 && (int)$sections[1]['id'] !== 10, 'Sections were not copied independently.');
$placements = db_all($db,
    'SELECT ip.item_id, ss.name FROM item_placements ip JOIN store_sections ss ON ss.id = ip.section_id
     WHERE ip.store_id = ? AND ss.store_id = ? ORDER BY ip.item_id', [$copyId, $copyId]);
check(count($placements) === 2
    && (int)$placements[0]['item_id'] === 1 && $placements[0]['name'] === 'Produce'
    && (int)$placements[1]['item_id'] === 2 && $placements[1]['name'] === 'Frozen',
    'Item placements, including inactive items, were not copied correctly.');
db_exec($db, 'UPDATE store_sections SET name = ? WHERE id = ?', ['Changed', $sections[0]['id']]);
check(db_val($db, 'SELECT name FROM store_sections WHERE id = 11') === 'Frozen', 'Editing the copy changed the original.');
db_exec($db, 'UPDATE store_sections SET name = ? WHERE id = 10', ['Original changed']);
check(db_val($db, 'SELECT name FROM store_sections WHERE id = ?', [$sections[1]['id']]) === 'Produce',
    'Editing the original changed the copy.');

duplicate_store($db, 2, 'Empty copy');
$emptyId = (int)db_val($db, 'SELECT id FROM stores WHERE name = ?', ['Empty copy']);
check((int)db_val($db, 'SELECT COUNT(*) FROM store_sections WHERE store_id = ?', [$emptyId]) === 0,
    'Empty store gained sections.');
check((int)db_val($db, 'SELECT COUNT(*) FROM item_placements WHERE store_id = ?', [$emptyId]) === 0,
    'Empty store gained placements.');

expect_duplicate_failure($db, 1, ' ', DomainException::class);
expect_duplicate_failure($db, 1, str_repeat('x', 81), DomainException::class);
expect_duplicate_failure($db, 1, 'sOuRcE', DomainException::class);
expect_duplicate_failure($db, 999, 'Missing copy', DomainException::class);

$db->exec("INSERT INTO store_sections VALUES (30, 2, 'Other store section', 1)");
$db->exec('UPDATE item_placements SET section_id = 30 WHERE id = 1');
expect_duplicate_failure($db, 1, 'Bad placement copy', DomainException::class);
$db->exec('UPDATE item_placements SET section_id = 10 WHERE id = 1');
$db->exec("CREATE TRIGGER fail_copy BEFORE INSERT ON item_placements
    WHEN (SELECT name FROM stores WHERE id = NEW.store_id) = 'Fail copy'
    BEGIN SELECT RAISE(ABORT, 'Test copy failure'); END");
expect_duplicate_failure($db, 1, 'Fail copy', PDOException::class);
check((int)db_val($db, 'SELECT COUNT(*) FROM store_sections WHERE store_id NOT IN (SELECT id FROM stores)') === 0,
    'Failed copy left sections behind.');
check(db_val($db, 'SELECT name FROM shopping_lists WHERE id = 1') === 'Weekly', 'Shopping list changed.');
check((int)db_val($otherAccount, 'SELECT COUNT(*) FROM stores') === 1
    && db_val($otherAccount, 'SELECT name FROM stores WHERE id = 1') === 'Other account', 'Another account changed.');

echo "Store duplication tests passed.\n";
