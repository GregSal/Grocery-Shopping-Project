<?php
declare(strict_types=1);

$schema = file_get_contents(__DIR__ . '/../sql/template_schema.sql');
$seed = file_get_contents(__DIR__ . '/../sql/template_seed.sql');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');

preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\) ENGINE=/s', $schema, $tableMatches, PREG_SET_ORDER);
$tables = [];
foreach ($tableMatches as $table) {
    $name = $table[1];
    $tables[] = $name;
    preg_match_all('/^\s*`(\w+)` /m', $table[2], $columnMatches);
    $columns = array_map(static fn(string $column): string => "`$column`", $columnMatches[1]);
    preg_match_all(
        '/FOREIGN KEY \(`(\w+)`\) REFERENCES `(\w+)` \(`(\w+)`\)/',
        $table[2],
        $foreignKeys,
        PREG_SET_ORDER
    );
    foreach ($foreignKeys as $key) {
        $columns[] = "FOREIGN KEY (`$key[1]`) REFERENCES `$key[2]` (`$key[3]`)";
    }
    // SQLite requires referenced columns to be unique.
    preg_match('/PRIMARY KEY \((.*?)\)/', $table[2], $primaryKey);
    if ($primaryKey) {
        $columns[] = 'PRIMARY KEY (' . $primaryKey[1] . ')';
    }
    $db->exec("CREATE TABLE `$name` (" . implode(', ', $columns) . ')');
}

preg_match_all('/^DELETE FROM `(\w+)`;/m', $seed, $deletions);
$deletedTables = $deletions[1];
sort($tables);
sort($deletedTables);
if ($tables !== $deletedTables) {
    throw new RuntimeException('The seed must clear every template table exactly once.');
}

preg_match_all('/^(?:START TRANSACTION;|COMMIT;|DELETE FROM `\w+`;|INSERT INTO `\w+` VALUES\s*.*?;)/ms', $seed, $statements);
$applySeed = static function () use ($db, $statements): void {
    foreach ($statements[0] as $statement) {
        $sql = str_replace(['START TRANSACTION;', "\\'", '\\n'], ['BEGIN TRANSACTION;', "''", "\n"], $statement);
        $db->exec($sql);
    }
};
$snapshot = static function () use ($db, $tables): array {
    $rows = [];
    foreach ($tables as $table) {
        $rows[$table] = $db->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $rows;
};

$applySeed();
$expected = $snapshot();
$db->exec("INSERT INTO settings VALUES ('extra_test_setting', 'extra')");
$db->exec('INSERT INTO recipe_tags VALUES (6, 4)');
$applySeed();
if ($snapshot() !== $expected) {
    throw new RuntimeException('Reseeding must restore the snapshot, including empty tables.');
}
echo "Template seed tests passed.\n";
