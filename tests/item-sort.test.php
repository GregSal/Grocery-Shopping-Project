<?php
declare(strict_types=1);

function account_db(): PDO { return $GLOBALS['test_db']; }
function db_all(PDO $db, string $sql, array $params = []): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function page_header(string $title, string $nav): void {}
function page_footer(): void {}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="test-token">'; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function url(string $page, array $params = []): string { return '/?' . http_build_query(['p' => $page] + $params); }
function format_default_qty(?float $qty, ?string $unit): string { return $qty === null ? '' : (string)$qty; }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE categories (id INTEGER, name TEXT, sort_order INTEGER)');
$db->exec("INSERT INTO categories VALUES (1, 'Z category', 1), (2, 'A category', 2)");
$db->exec('CREATE TABLE items (id INTEGER, name TEXT, category_id INTEGER, default_qty REAL,
    default_unit TEXT, details TEXT, keeps_for INTEGER, stocked INTEGER, active INTEGER)');
$db->exec("INSERT INTO items VALUES
    (1, 'Apple', 1, 10, 'box', 'red', 10, 1, 1),
    (2, 'Banana', 1, 2, 'bag', 'yellow', 2, 0, 1),
    (3, 'Carrot', 2, NULL, NULL, NULL, NULL, 0, 0)");
$GLOBALS['test_db'] = $db;
$_SERVER['REQUEST_METHOD'] = 'GET';

function render_items(array $query): DOMXPath
{
    $_GET = $query;
    ob_start();
    require __DIR__ . '/../src/pages/items.php';
    $html = ob_get_clean();
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
}

function item_names(DOMXPath $xpath): array
{
    $names = [];
    foreach ($xpath->query('//tr[@data-item-row-id]/td[@data-label="Item"]') as $cell) {
        $names[] = trim($cell->textContent);
    }
    return $names;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

check(item_names(render_items([])) === ['Apple', 'Banana', 'Carrot'], 'Default category order changed.');
check(item_names(render_items(['sort' => 'category:asc,item:desc'])) === ['Carrot', 'Banana', 'Apple'],
    'Multiple sorts did not apply in priority order.');
check(item_names(render_items(['sort' => 'quantity:desc'])) === ['Apple', 'Banana', 'Carrot'],
    'Quantity sort must be numeric.');
check(item_names(render_items(['sort' => 'keeps_for:asc'])) === ['Carrot', 'Banana', 'Apple'],
    'Keeps-for sort must be numeric.');
check(item_names(render_items(['sort' => 'stocked:desc,active:asc'])) === ['Apple', 'Carrot', 'Banana'],
    'Boolean sorts did not apply in priority order.');
check(item_names(render_items(['sort' => 'item:desc,item:asc,invalid:desc'])) === ['Carrot', 'Banana', 'Apple'],
    'Duplicate or invalid sorts were not ignored.');

$xpath = render_items(['cat' => '1', 'q' => 'a', 'sort' => 'category:asc,item:desc']);
$link = $xpath->query('//th[a[starts-with(normalize-space(.), "Item")]]/a')->item(0);
parse_str((string)parse_url($link->getAttribute('href'), PHP_URL_QUERY), $params);
check(($params['cat'] ?? '') === '1' && ($params['q'] ?? '') === 'a'
    && ($params['sort'] ?? '') === 'item:asc,category:asc', 'Sort link lost filters or did not promote and toggle the sort.');
check($xpath->query('//th[@aria-sort="ascending"]/a[starts-with(normalize-space(.), "Category")]')->length === 1,
    'Primary sort accessibility indicator is missing.');
check($xpath->query('//form[@method="get"]/input[@name="sort" and @value="category:asc,item:desc"]')->length === 1,
    'Filtering does not preserve the sort.');
$editLink = $xpath->query('//tr[@data-item-row-id="1"]//a[@data-item-row-link]')->item(0);
parse_str((string)parse_url($editLink->getAttribute('href'), PHP_URL_QUERY), $editParams);
check(($editParams['sort'] ?? '') === 'category:asc,item:desc', 'Edit link does not preserve the sort.');

$xpath = render_items(['edit' => '1']);
$controls = $xpath->query('//tr[@data-item-row-id="1"]/td/*[@form="item-edit-1" and (self::input or self::select)]');
check($controls->length === 8, 'The edit row is missing controls.');
foreach ($controls as $control) {
    check($control->getAttribute('title') === $control->parentNode->getAttribute('data-label'),
        'An edit control is missing its column heading tooltip.');
}

echo "Item sort tests passed.\n";
