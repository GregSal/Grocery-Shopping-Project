<?php
declare(strict_types=1);

/**
 * Access → grocery_template migration.
 *
 * Extracts the old MS Access grocery database with mdbtools and loads its
 * data into the grocery_template MariaDB database using the new schema.
 * Re-runnable: template data is wiped and reloaded on every run, so the
 * column mapping can be iterated until the result looks right.
 *
 * Usage:
 *   /opt/lampp/bin/php scripts/import_access.php /path/to/GroceryList.accdb
 *
 * Requires: mdbtools (mdb-tables, mdb-export) on PATH.
 *
 * Mapping (see plan / GroceryList.graphml ERD):
 *   Food Categories                  -> categories
 *   Food Item                        -> items (+ item_placements per store)
 *   Loblaws / Metro / Farm Boy       -> stores + store_sections
 *   Seasons                          -> seasons
 *   meal_time                        -> meal_times
 *   meals_Description                -> recipe meal-time mapping
 *   People / Cook                    -> people / recipe_cooks
 *   Meals                            -> recipes
 *   Ingredients                      -> recipe_items
 *   Menu                             -> menu_slots (day mapped via day_list)
 *   Lunch_leftovers                  -> menu_leftovers
 * Dropped: Get flag, Meal_favorite_* columns, Switchboard, queries.
 */

require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/db.php';

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}

$accessFile = $argv[1] ?? null;
if ($accessFile === null || !is_file($accessFile)) {
    fwrite(STDERR, "Usage: php scripts/import_access.php /path/to/GroceryList.accdb\n");
    exit(1);
}
foreach (['mdb-tables', 'mdb-export'] as $tool) {
    exec('command -v ' . escapeshellarg($tool), $o, $rc);
    if ($rc !== 0) {
        fwrite(STDERR, "$tool not found — install mdbtools (sudo apt install mdbtools).\n");
        exit(1);
    }
}

/** Export one Access table as an array of associative rows (empty if absent). */
function mdb_rows(string $file, string $table): array
{
    exec('mdb-export -D "%Y-%m-%d" ' . escapeshellarg($file) . ' ' . escapeshellarg($table) . ' 2>/dev/null',
        $lines, $rc);
    if ($rc !== 0 || count($lines) < 1) {
        return [];
    }
    $header = str_getcsv(array_shift($lines));
    $rows = [];
    $buffer = '';
    foreach ($lines as $line) {
        // Re-join records that contain embedded newlines inside quotes.
        $buffer = $buffer === '' ? $line : $buffer . "\n" . $line;
        if (substr_count($buffer, '"') % 2 !== 0) {
            continue;
        }
        $fields = str_getcsv($buffer);
        $buffer = '';
        if (count($fields) === count($header)) {
            $rows[] = array_combine($header, $fields);
        }
    }
    return $rows;
}

function val(array $row, string $key): ?string
{
    $v = $row[$key] ?? null;
    if ($v === null) { return null; }
    $v = trim((string)$v);
    return $v === '' ? null : $v;
}

function boolval01(?string $v): int
{
    return in_array(strtolower((string)$v), ['1', 'true', 'yes', '-1'], true) ? 1 : 0;
}

/** Case-insensitive lookup key — MariaDB's *_ci unique keys treat
 *  "Apple" and "apple" as the same name. */
function norm(string $name): string
{
    return mb_strtolower(trim($name));
}

$cfg = config();
$db = db_connect($cfg['template_db']);
$file = $accessFile;

echo "Importing from $file into {$cfg['template_db']} ...\n";

exec('mdb-tables -1 ' . escapeshellarg($file), $accessTables, $rcTables);
$accessTables = array_filter(array_map('trim', $accessTables));
if ($rcTables !== 0 || !$accessTables) {
    fwrite(STDERR, "Could not read any tables from $file — is it a valid Access database?\n");
    exit(1);
}
echo 'Access tables found: ' . implode(', ', $accessTables) . "\n\n";

$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['shopping_list_items', 'shopping_lists', 'item_placements', 'store_sections', 'stores',
          'menu_leftovers', 'menu_skips', 'menu_slots', 'recipe_items', 'recipe_cooks', 'recipe_tags',
          'recipes', 'people', 'meal_complexity', 'meal_tags', 'seasons', 'meal_times',
          'items', 'categories'] as $t) {
    $db->exec("TRUNCATE TABLE $t");
}
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
db_exec($db, "INSERT INTO settings (setting_key, setting_value) VALUES ('rotation_anchor_date', NULL)
              ON DUPLICATE KEY UPDATE setting_value = setting_value");

// ---------------------------------------------------------------- categories
$catIdByName = [];
foreach (mdb_rows($file, 'Food Categories') as $i => $row) {
    $name = val($row, 'Category');
    if ($name === null || isset($catIdByName[norm($name)])) { continue; }
    db_exec($db, 'INSERT INTO categories (name, sort_order) VALUES (?, ?)',
        [$name, (int)(val($row, 'Sort Order') ?? $i)]);
    $catIdByName[norm($name)] = (int)$db->lastInsertId();
}
echo 'categories: ' . count($catIdByName) . "\n";

// ---------------------------------------------------------------- meal times
// Preserve Access names/sort; all enabled by default.
$mealTimeIdByOld = [];   // old meal_time_ID => new id
$mealTimeIdByName = [];
foreach (mdb_rows($file, 'meal_time') as $row) {
    $name = val($row, 'Meal_time_name');
    if ($name === null) { continue; }
    if (!isset($mealTimeIdByName[norm($name)])) {
        db_exec($db, 'INSERT INTO meal_times (name, sort_order, enabled) VALUES (?, ?, 1)',
            [$name, (int)(val($row, 'Meal_time_sort_order') ?? 0)]);
        $mealTimeIdByName[norm($name)] = (int)$db->lastInsertId();
    }
    if (($old = val($row, 'meal_time_ID')) !== null) {
        $mealTimeIdByOld[(int)$old] = $mealTimeIdByName[norm($name)];
    }
}
if (!$mealTimeIdByName) {
    foreach ([['Breakfast', 1], ['Lunch', 2], ['Dinner', 3], ['Snack', 4]] as [$n, $o]) {
        db_exec($db, 'INSERT INTO meal_times (name, sort_order, enabled) VALUES (?, ?, 1)', [$n, $o]);
        $mealTimeIdByName[norm($n)] = (int)$db->lastInsertId();
    }
}
$supperKey = norm('Supper');
if (!isset($mealTimeIdByName[$supperKey])) {
    $sortOrder = (int)db_val($db, 'SELECT COALESCE(MAX(sort_order), 0) + 1 FROM meal_times');
    db_exec($db, 'INSERT INTO meal_times (name, sort_order, enabled) VALUES (?, ?, 1)', ['Supper', $sortOrder]);
    $mealTimeIdByName[$supperKey] = (int)$db->lastInsertId();
}
$supperMealTimeId = $mealTimeIdByName[$supperKey];
echo 'meal_times: ' . count($mealTimeIdByName) . "\n";

// Keep the old description-to-meal-time relationship for recipe migration.
$mealTimeIdByDescription = [];
foreach (mdb_rows($file, 'meals_Description') as $row) {
    $descriptionId = val($row, 'Description ID');
    $mealTimeId = val($row, 'Meal_time_ID');
    if ($descriptionId === null || $mealTimeId === null) { continue; }
    $mealTimeIdByDescription[(int)$descriptionId] = $mealTimeIdByOld[(int)$mealTimeId] ?? null;
}
echo 'legacy meal-time mappings: ' . count($mealTimeIdByDescription) . "\n";

foreach ([
    ['Quick', 'Meal that takes less than 1/2 hour to prepare', 1],
    ['Regular', 'Meal that takes between 1/2 hour and 1 hour to prepare', 2],
    ['Long Preparation', 'Meal that takes more that 1 hour to prepare', 3],
    ['Extra Prep', 'Meal that requires preparation the day before', 4],
    ['None', 'Meal that requires no preparation e.g. Leftovers, eating out', 5],
] as [$name, $description, $sortOrder]) {
    db_exec($db, 'INSERT INTO meal_complexity (name, description, sort_order) VALUES (?, ?, ?)',
        [$name, $description, $sortOrder]);
}
echo "meal_complexity: 5\n";

// ---------------------------------------------------------------- seasons
$seasonIdByOld = [];
foreach (mdb_rows($file, 'Seasons') as $row) {
    $name = val($row, 'season_Type');
    $old  = val($row, 'Season_ID');
    if ($name === null || $old === null) { continue; }
    db_exec($db, 'INSERT INTO seasons (name, description) VALUES (?, ?)',
        [$name, val($row, 'season_description')]);
    $seasonIdByOld[(int)$old] = (int)$db->lastInsertId();
}
echo 'seasons: ' . count($seasonIdByOld) . "\n";

// ---------------------------------------------------------------- people
$personIdByOld = [];
foreach (mdb_rows($file, 'People') as $row) {
    $name = val($row, 'people_Name');
    $old  = val($row, 'people_ID');
    if ($name === null || $old === null) { continue; }
    db_exec($db, 'INSERT INTO people (name) VALUES (?)', [$name]);
    $personIdByOld[(int)$old] = (int)$db->lastInsertId();
}
echo 'people: ' . count($personIdByOld) . "\n";

// ---------------------------------------------------------------- stores
// Access keeps one table per store; aisle names also sit on Food Item columns.
$storeDefs = [
    'Loblaws'  => ['table' => 'Loblaws',  'aisle' => 'Loblaws Asile',  'order' => 'Loblaws Route Order',  'item_col' => 'Loblaws Asile'],
    'Metro'    => ['table' => 'Metro',    'aisle' => 'Metro Asile',    'order' => 'Metro Route Order',    'item_col' => 'Metro Asile'],
    'Farm Boy' => ['table' => 'Farm Boy', 'aisle' => 'Farm Boy Asile', 'order' => 'Farm Boy Route Order', 'item_col' => 'Farm Boy Asile'],
];
$sectionIdByStoreAisle = [];   // store name => aisle name => section id
$storeIdByName = [];
$sortOrder = 0;
foreach ($storeDefs as $storeName => $def) {
    $rows = mdb_rows($file, $def['table']);
    if (!$rows) { continue; }
    db_exec($db, 'INSERT INTO stores (name, sort_order) VALUES (?, ?)', [$storeName, ++$sortOrder]);
    $storeId = (int)$db->lastInsertId();
    $storeIdByName[$storeName] = $storeId;
    foreach ($rows as $i => $row) {
        $aisle = val($row, $def['aisle']);
        if ($aisle === null || isset($sectionIdByStoreAisle[$storeName][norm($aisle)])) { continue; }
        db_exec($db, 'INSERT INTO store_sections (store_id, name, sort_order) VALUES (?, ?, ?)',
            [$storeId, $aisle, (int)(val($row, $def['order']) ?? $i)]);
        $sectionIdByStoreAisle[$storeName][norm($aisle)] = (int)$db->lastInsertId();
    }
    echo "store $storeName: " . count($sectionIdByStoreAisle[$storeName] ?? []) . " sections\n";
}

// ---------------------------------------------------------------- items
$itemIdByName = [];
$placements = 0;
foreach (mdb_rows($file, 'Food Item') as $row) {
    $name = val($row, 'Food Item');
    if ($name === null || isset($itemIdByName[norm($name)])) { continue; }
    [$qty, $unit] = parse_qty(val($row, 'Quantity'));
    db_exec($db,
        'INSERT INTO items (name, category_id, default_qty, default_unit, qty_text, active, stocked) VALUES (?, ?, ?, ?, ?, 1, ?)',
        [
            $name,
            $catIdByName[norm(val($row, 'Category') ?? '')] ?? null,
            $qty,
            $unit,
            $qty === null ? val($row, 'Quantity') : null,
            boolval01(val($row, 'Show')),    // keep-in-stock staple flag
        ]);
    $itemId = (int)$db->lastInsertId();
    $itemIdByName[norm($name)] = $itemId;

    // Per-store aisle columns -> item_placements. Unknown aisles become
    // new sections appended to the end of that store's route.
    foreach ($storeDefs as $storeName => $def) {
        $aisle = val($row, $def['item_col']);
        if ($aisle === null || !isset($storeIdByName[$storeName])) { continue; }
        $storeId = $storeIdByName[$storeName];
        if (!isset($sectionIdByStoreAisle[$storeName][norm($aisle)])) {
            $max = (int)db_val($db, 'SELECT COALESCE(MAX(sort_order), 0) FROM store_sections WHERE store_id = ?', [$storeId]);
            db_exec($db, 'INSERT INTO store_sections (store_id, name, sort_order) VALUES (?, ?, ?)',
                [$storeId, $aisle, $max + 1]);
            $sectionIdByStoreAisle[$storeName][norm($aisle)] = (int)$db->lastInsertId();
        }
        db_exec($db,
            'INSERT INTO item_placements (store_id, item_id, section_id) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE section_id = VALUES(section_id)',
            [$storeId, $itemId, $sectionIdByStoreAisle[$storeName][norm($aisle)]]);
        $placements++;
    }
}
echo 'items: ' . count($itemIdByName) . " ($placements placements)\n";

// ---------------------------------------------------------------- recipes
$recipeIdByOld = [];
foreach (mdb_rows($file, 'Meals') as $row) {
    $name = val($row, 'Meal_name');
    $old  = val($row, 'Meal_ID');
    if ($name === null || $old === null) { continue; }
    // Access allows duplicate meal names; disambiguate for the unique key.
    $unique = $name;
    $n = 2;
    while (isset($recipeIdByOld['name:' . norm($unique)])) {
        $unique = $name . ' (' . $n++ . ')';
    }
    $season = val($row, 'Season_ID');
    $desc   = val($row, 'Description');
    $mealTimeId = $desc !== null ? ($mealTimeIdByDescription[(int)$desc] ?? null) : null;
    db_exec($db,
        'INSERT INTO recipes (name, season_id, meal_time_id, complexity_id, lunch_leftovers, notes, active)
         VALUES (?, ?, ?, NULL, ?, ?, ?)',
        [
            $unique,
            $season !== null ? ($seasonIdByOld[(int)$season] ?? null) : null,
            $mealTimeId ?? $supperMealTimeId,
            boolval01(val($row, 'Lunch Leftovers')),
            val($row, 'Notes'),
            boolval01(val($row, 'Active') ?? '1'),
        ]);
    $recipeIdByOld[(int)$old] = (int)$db->lastInsertId();
    $recipeIdByOld['name:' . norm($unique)] = true;
}
$recipeIdByOld = array_filter($recipeIdByOld, 'is_int', ARRAY_FILTER_USE_KEY);
echo 'recipes: ' . count($recipeIdByOld) . "\n";

// ---------------------------------------------------------------- cooks
$cooks = 0;
foreach (mdb_rows($file, 'Cook') as $row) {
    $meal = val($row, 'Meal_ID');
    $person = val($row, 'People_ID');
    if ($meal === null || $person === null) { continue; }
    $recipeId = $recipeIdByOld[(int)$meal] ?? null;
    $personId = $personIdByOld[(int)$person] ?? null;
    if ($recipeId !== null && $personId !== null) {
        db_exec($db, 'INSERT IGNORE INTO recipe_cooks (recipe_id, person_id) VALUES (?, ?)',
            [$recipeId, $personId]);
        $cooks++;
    }
}
echo "recipe_cooks: $cooks\n";

// ---------------------------------------------------------------- ingredients
$ingredients = 0;
$createdItems = 0;
foreach (mdb_rows($file, 'Ingredients') as $row) {
    $meal = val($row, 'Meal_ID');
    $itemName = val($row, 'Food_Item');
    if ($meal === null || $itemName === null) { continue; }
    $recipeId = $recipeIdByOld[(int)$meal] ?? null;
    if ($recipeId === null) { continue; }
    if (!isset($itemIdByName[norm($itemName)])) {
        db_exec($db, 'INSERT INTO items (name, active) VALUES (?, 1)', [$itemName]);
        $itemIdByName[norm($itemName)] = (int)$db->lastInsertId();
        $createdItems++;
    }
    [$qty, $unit] = parse_qty(val($row, 'Quantity'));
    db_exec($db,
        'INSERT INTO recipe_items (recipe_id, item_id, qty, unit, qty_text) VALUES (?, ?, ?, ?, ?)',
        [$recipeId, $itemIdByName[norm($itemName)], $qty, $unit, $qty === null ? val($row, 'Quantity') : null]);
    $ingredients++;
}
echo "recipe_items: $ingredients (items created from ingredients: $createdItems)\n";

// ---------------------------------------------------------------- day mapping
// day_list maps Access day_number to day names; convert to ISO 1=Mon..7=Sun.
$isoByName = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4,
              'friday' => 5, 'saturday' => 6, 'sunday' => 7];
$isoByAccessDay = [];
foreach (mdb_rows($file, 'day_list') as $row) {
    $num = val($row, 'day_number');
    $name = strtolower((string)val($row, 'day_name'));
    if ($num !== null && isset($isoByName[$name])) {
        $isoByAccessDay[(int)$num] = $isoByName[$name];
    }
}
if (!$isoByAccessDay) {
    echo "WARNING: day_list missing — assuming Access day numbers are 1=Sunday..7=Saturday.\n";
    $isoByAccessDay = [1 => 7, 2 => 1, 3 => 2, 4 => 3, 5 => 4, 6 => 5, 7 => 6];
}

// ---------------------------------------------------------------- menu
$slots = 0;
foreach (mdb_rows($file, 'Menu') as $row) {
    $week = val($row, 'menu_week');
    $day  = val($row, 'menu_day');
    $mt   = val($row, 'menu_meal_time');
    $meal = val($row, 'Meal_ID');
    if ($week === null || $day === null || $mt === null) { continue; }
    $dow = $isoByAccessDay[(int)$day] ?? null;
    $mealTimeId = $mealTimeIdByOld[(int)$mt] ?? null;
    $recipeId = $meal !== null ? ($recipeIdByOld[(int)$meal] ?? null) : null;
    $weekNo = (int)$week;
    if ($dow === null || $mealTimeId === null || $weekNo < 1 || $weekNo > 4) { continue; }
    db_exec($db,
        'INSERT INTO menu_slots (week_no, day_of_week, meal_time_id, recipe_id) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE recipe_id = VALUES(recipe_id)',
        [$weekNo, $dow, $mealTimeId, $recipeId]);
    $slots++;
}
echo "menu_slots: $slots\n";

// ---------------------------------------------------------------- leftovers
$leftovers = 0;
foreach (mdb_rows($file, 'Lunch_leftovers') as $row) {
    if (!boolval01(val($row, 'Lunch Leftovers'))) { continue; }
    $week = val($row, 'menu_week');
    $day  = val($row, 'leftover_day');
    $mtName = val($row, 'Meal_time_name');
    $meal = val($row, 'Leftover_meal');
    if ($week === null || $day === null) { continue; }
    $dow = $isoByAccessDay[(int)$day] ?? null;
    $mealTimeId = $mtName !== null ? ($mealTimeIdByName[norm($mtName)] ?? null) : ($mealTimeIdByName['lunch'] ?? null);
    $weekNo = (int)$week;
    if ($dow === null || $mealTimeId === null || $weekNo < 1 || $weekNo > 4) { continue; }
    db_exec($db,
        'INSERT INTO menu_leftovers (week_no, day_of_week, meal_time_id, source_recipe_id) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE source_recipe_id = VALUES(source_recipe_id)',
        [$weekNo, $dow, $mealTimeId, $meal !== null ? ($recipeIdByOld[(int)$meal] ?? null) : null]);
    $leftovers++;
}
echo "menu_leftovers: $leftovers\n";

// ---------------------------------------------------------------- starter tags
db_exec($db, 'INSERT INTO meal_tags (name, description, sort_order)
              VALUES (?, ?, 1), (?, ?, 2), (?, ?, 3), (?, ?, 4)',
    [
        'Hot', 'Cooked meal served hot',
        'Cold', 'Meal that don\'t require heating up',
        'Vegetarian', 'Non-meat meal',
        'Travel', 'Meals which can be eaten on-the-go',
    ]);

echo "\nDone. Review the template through the app (create a fresh test account),\n";
echo "then re-run this script after fixing anything in the Access file or mapping.\n";
echo "NOTE: existing account databases are NOT touched — re-provision test accounts\n";
echo "to see the new template data.\n";
