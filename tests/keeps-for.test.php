<?php
declare(strict_types=1);

require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/helpers.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function account_db(): PDO
{
    global $db;
    return $db;
}

function db_all(PDO $db, string $sql, array $params = []): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function db_row(PDO $db, string $sql, array $params = []): ?array
{
    $rows = db_all($db, $sql, $params);
    return $rows[0] ?? null;
}

function db_val(PDO $db, string $sql, array $params = []): mixed
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    return $value === false ? null : $value;
}

function page_header(string $title, string $active = ''): void {}
function page_footer(): void {}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE settings (setting_key TEXT, setting_value TEXT)');
$db->exec('CREATE TABLE meal_times (id INTEGER, name TEXT, enabled INTEGER, sort_order INTEGER)');
$db->exec('CREATE TABLE menu_slots (week_no INTEGER, day_of_week INTEGER, meal_time_id INTEGER, recipe_id INTEGER)');
$db->exec('CREATE TABLE menu_leftovers (week_no INTEGER, day_of_week INTEGER, meal_time_id INTEGER, source_recipe_id INTEGER)');
$db->exec('CREATE TABLE menu_skips (skip_date TEXT, meal_time_id INTEGER)');
$db->exec('CREATE TABLE recipes (id INTEGER, name TEXT)');
$db->exec('CREATE TABLE recipe_items (recipe_id INTEGER, item_id INTEGER, details TEXT)');
$db->exec('CREATE TABLE items (id INTEGER, name TEXT, category_id INTEGER, default_qty REAL, default_unit TEXT, details TEXT, stocked INTEGER, active INTEGER, keeps_for INTEGER)');
$db->exec('CREATE TABLE categories (id INTEGER, name TEXT, sort_order INTEGER)');
$db->exec('CREATE TABLE shopping_lists (id INTEGER, name TEXT, status TEXT)');
$db->exec('CREATE TABLE shopping_list_items (id INTEGER, list_id INTEGER, item_id INTEGER, name_text TEXT, qty_text TEXT, details TEXT, source TEXT, state TEXT, recipe_id INTEGER)');
$db->exec("INSERT INTO meal_times VALUES (1, 'Dinner', 1, 1)");
$db->exec("INSERT INTO shopping_lists VALUES (1, 'Test', 'building')");
$db->exec("INSERT INTO recipes VALUES (1, 'Shared meal'), (2, 'Boundary meal'), (3, 'Future meal'),
    (4, 'Past meal'), (5, 'Skipped meal'), (6, 'Leftover meal')");
$db->exec("INSERT INTO items VALUES
    (1, 'Fresh', NULL, NULL, NULL, NULL, 0, 1, 1),
    (2, 'Too early', NULL, NULL, NULL, NULL, 0, 1, 0),
    (3, 'Unlimited', NULL, NULL, NULL, NULL, 0, 1, NULL),
    (4, 'Stocked', NULL, NULL, NULL, NULL, 1, 1, 0),
    (5, 'Accepted', NULL, NULL, NULL, NULL, 0, 1, 0),
    (6, 'Dismissed', NULL, NULL, NULL, NULL, 0, 1, 0),
    (7, 'Reset', NULL, NULL, NULL, NULL, 0, 1, 0),
    (8, 'Same day', NULL, NULL, NULL, NULL, 0, 1, 0),
    (9, 'Past only', NULL, NULL, NULL, NULL, 0, 1, NULL),
    (10, 'Skipped only', NULL, NULL, NULL, NULL, 0, 1, NULL),
    (11, 'Leftover only', NULL, NULL, NULL, NULL, 0, 1, NULL),
    (12, 'Today only', NULL, NULL, NULL, NULL, 0, 1, 0)");
$db->exec("INSERT INTO recipe_items VALUES
    (1, 1, 'shared detail'), (2, 1, 'boundary detail'), (3, 1, 'future detail'),
    (3, 2, NULL), (3, 3, NULL), (3, 4, NULL), (3, 5, NULL),
    (3, 6, NULL), (3, 7, NULL), (1, 8, NULL),
    (4, 9, NULL), (5, 10, NULL), (6, 11, NULL), (1, 12, NULL)");
$db->exec("INSERT INTO shopping_list_items VALUES
    (1, 1, 5, NULL, NULL, NULL, 'menu', 'needed', 3),
    (2, 1, 6, NULL, NULL, NULL, 'menu', 'skipped', 3),
    (3, 1, 7, NULL, NULL, NULL, 'menu', 'suggested', 3),
    (4, 1, 8, NULL, NULL, NULL, 'menu', 'needed', 1),
    (5, 1, NULL, 'Ad hoc', NULL, NULL, 'manual', 'needed', NULL),
    (6, 1, 3, NULL, NULL, NULL, 'manual', 'needed', NULL)");

$today = new DateTimeImmutable('today');
$anchor = $today->modify('monday this week')->setTime(0, 0);
$stmt = $db->prepare('INSERT INTO settings VALUES (?, ?)');
$stmt->execute(['rotation_anchor_date', $anchor->format('Y-m-d')]);
$slot = $db->prepare('INSERT INTO menu_slots VALUES (?, ?, 1, ?)');
foreach ([-1 => 4, 0 => 1, 1 => 2, 2 => 1, 3 => 3, 4 => 5, 5 => 6] as $offset => $recipeId) {
    $date = $today->modify(($offset >= 0 ? '+' : '') . $offset . ' days');
    $weekMonday = $date->modify('monday this week');
    $weeks = intdiv((int)$anchor->diff($weekMonday)->format('%r%a'), 7);
    $week = (($weeks % 4) + 4) % 4 + 1;
    $slot->execute([$week, (int)$date->format('N'), $recipeId]);
    if ($offset === 5) {
        $leftover = $db->prepare('INSERT INTO menu_leftovers VALUES (?, ?, 1, ?)');
        $leftover->execute([$week, (int)$date->format('N'), $recipeId]);
    }
}
$skip = $db->prepare('INSERT INTO menu_skips VALUES (?, 1)');
$skip->execute([$today->modify('+4 days')->format('Y-m-d')]);

$_SERVER['REQUEST_METHOD'] = 'GET';
$scenario = $argv[1] ?? '';
$_GET = $scenario === 'future'
    ? ['start' => $today->modify('+1 day')->format('Y-m-d'), 'days' => '5']
    : ['start' => $today->modify('-1 day')->format('Y-m-d'), 'days' => '7'];
if ($scenario === 'show-all') {
    $_GET['show_all'] = '1';
}
$_SESSION = [];
if (in_array($scenario, ['review-default', 'review-override', 'review-manual', 'review-maximum', 'review-invalid'], true)) {
    $_SESSION = [
        'account_id' => 17,
        'menu_review_range' => [
            'account_id' => 17,
            'start' => $today->modify('+1 day')->format('Y-m-d'),
            'end' => $today->modify('+2 days')->format('Y-m-d'),
        ],
    ];
    $_GET = match ($scenario) {
        'review-default' => [],
        'review-override' => ['start' => $today->format('Y-m-d'), 'days' => '5'],
        'review-manual' => ['start' => $today->format('Y-m-d'), 'days' => '11'],
        'review-maximum' => ['start' => $today->format('Y-m-d'), 'days' => '28'],
        'review-invalid' => ['days' => '29'],
    };
}
ob_start();
require __DIR__ . '/../src/pages/list.php';
$html = ob_get_clean();

if (in_array($scenario, ['review-default', 'review-override', 'review-manual', 'review-maximum', 'review-invalid'], true)) {
    $expectedStart = in_array($scenario, ['review-default', 'review-invalid'], true) ? $today->modify('+1 day') : $today;
    $expectedDays = match ($scenario) {
        'review-default', 'review-invalid' => 2,
        'review-override' => 5,
        'review-manual' => 11,
        'review-maximum' => 28,
    };
    check(str_contains($html, 'id="start" name="start" value="' . $expectedStart->format('Y-m-d') . '"'),
        'Shopping list start did not match the selected range.');
    check(str_contains($html, 'id="days" value="' . $expectedDays . '"'),
        'Shopping list days did not match the selected range.');
    check(str_contains(suggestion($html, 1), 'Boundary meal'), 'The range did not drive menu suggestions.');
    check(str_contains(suggestion($html, 1), 'Shared meal') === !in_array($scenario, ['review-default', 'review-invalid'], true),
        'Suggestions did not honor the selected start date.');
    check(str_contains($html, 'Days must be a whole number from 1 to 28.') === ($scenario === 'review-invalid'),
        'Invalid day counts must be reported.');
    preg_match('~<datalist id="day-options">(.*?)</datalist>~s', $html, $options);
    preg_match_all('~<option value="(\d+)">~', $options[1] ?? '', $values);
    check($values[1] === ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '12', '14'],
        'Day suggestions do not match the requested choices.');
    echo "Shopping list review range test passed.\n";
    exit;
}

function suggestion(string $html, int $itemId): string
{
    $start = strpos($html, 'data-suggestion-item-id="' . $itemId . '"');
    if ($start === false) {
        return '';
    }
    return substr($html, $start, strpos($html, '</form>', $start) - $start);
}

if ($scenario === 'show-all') {
    check(suggestion($html, 2) !== '', 'Show all did not display an otherwise ineligible catalog item.');
    check(!str_contains(suggestion($html, 2), 'Future meal'), 'Show all restored ineligible menu provenance.');
    echo "Keeps-for Show all test passed.\n";
    exit;
}
if ($scenario === 'future') {
    check(str_contains(suggestion($html, 1), 'Boundary meal'), 'Tomorrow was not evaluated against today.');
    check(!str_contains(suggestion($html, 1), 'Shared meal'), 'Selected start date was incorrectly treated as today.');
    check(suggestion($html, 12) === '', 'Zero-day item appeared for a future-only range.');
    echo "Keeps-for future range test passed.\n";
    exit;
}

$fresh = suggestion($html, 1);
check($fresh !== '', 'Eligible item was not suggested.');
check(str_contains($fresh, 'Shared meal [' . $today->format('l') . ']'), 'Today was not included.');
check(str_contains($fresh, 'Boundary meal [' . $today->modify('+1 day')->format('l') . ']'), 'Exact boundary was not included.');
check(!str_contains($fresh, $today->modify('+2 days')->format('l')), 'Ineligible occurrence of the same recipe was included.');
check(!str_contains($fresh, 'Future meal') && !str_contains($fresh, 'future detail'), 'Ineligible meal details were included.');
check(substr_count($fresh, 'shared detail') === 1 && str_contains($fresh, 'boundary detail'), 'Eligible details were not aggregated correctly.');
check(suggestion($html, 2) === '', 'An item needed only after its keeping time appeared.');
check(str_contains(suggestion($html, 3), 'Future meal'), 'An unlimited item was filtered.');
foreach ([4, 5, 6, 7] as $id) {
    $item = suggestion($html, $id);
    check($item !== '', 'A stocked or existing item disappeared: ' . $id);
    check(!str_contains($item, 'Future meal'), 'Ineligible menu provenance appeared for item ' . $id);
}
check(suggestion($html, 8) !== '' && !str_contains(suggestion($html, 8), $today->modify('+2 days')->format('l')),
    'Zero-day keeping window did not restrict the item to today.');
foreach ([9, 10, 11] as $id) {
    check(suggestion($html, $id) === '', 'A past, skipped, or leftover meal contributed a suggestion: ' . $id);
}
foreach ([4 => '0', 5 => '', 6 => ''] as $lineId => $value) {
    $start = strpos($html, 'data-list-line-id="' . $lineId . '"');
    check($start !== false, 'Review line is missing: ' . $lineId);
    $row = substr($html, $start, strpos($html, '</tr>', $start) - $start);
    preg_match_all('~<td(?:\s[^>]*)?>(.*?)</td>~s', $row, $cells);
    $keepsFor = trim(strip_tags($cells[1][3] ?? ''));
    check($keepsFor === 'Keeps for (days):' . ($value === '' ? '' : ' ' . $value),
        'Incorrect Keeps for value on review line ' . $lineId);
}

check(menu_date_within_keep_window($today->modify('+1 day'), $today, 1), 'Boundary day was rejected.');
check(!menu_date_within_keep_window($today->modify('+1 day'), $today, 0), 'Zero allowed tomorrow.');
check(!menu_date_within_keep_window($today->modify('-1 day'), $today, null), 'Unlimited allowed a past date.');
check(menu_date_within_keep_window($today->modify('+28 days'), $today, null), 'Unlimited rejected a future date.');

echo "Keeps-for tests passed.\n";
