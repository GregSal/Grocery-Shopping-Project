<?php
declare(strict_types=1);

function account_db(): null { return null; }
function db_all($db, string $sql): array
{
    return [['id' => 42, 'name' => 'Example', 'description' => 'Details', 'sort_order' => 3]];
}
function page_header(string $title, string $nav): void {}
function page_footer(): void {}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="test-token">'; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function url(string $page, array $params = []): string { return '/?' . http_build_query(['p' => $page] + $params); }

require __DIR__ . '/../src/lookup_crud.php';

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET['edit'] = '42';

foreach ([
    ['table' => 'meal_tags', 'page' => 'tags', 'title' => 'Tags', 'has_sort' => true, 'has_description' => true],
    ['table' => 'categories', 'page' => 'categories', 'title' => 'Categories', 'has_sort' => true, 'reorder' => true],
    ['table' => 'people', 'page' => 'people', 'title' => 'People', 'has_sort' => false],
] as $options) {
    ob_start();
    lookup_crud_page($options);
    $html = ob_get_clean();
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $form = '//form[@id="lookup-edit-42"]';
    $checks = [
        $form . '/input[@name="csrf"]',
        $form . '/input[@name="action" and @value="update"]',
        $form . '/input[@name="id" and @value="42"]',
        '//input[@name="name" and @form="lookup-edit-42"]',
        '//button[@type="submit" and @form="lookup-edit-42"]',
    ];
    if ($options['has_sort'] && !($options['reorder'] ?? false)) {
        $checks[] = '//input[@name="sort_order" and @form="lookup-edit-42"]';
    }
    if ($options['has_description'] ?? false) {
        $checks[] = '//textarea[@name="description" and @form="lookup-edit-42"]';
    }
    foreach ($checks as $check) {
        if ($xpath->query($check)->length !== 1) {
            throw new RuntimeException($options['page'] . ': missing edit form control: ' . $check);
        }
        if (($options['reorder'] ?? false) && $xpath->query('//*[@name="sort_order"]')->length !== 0) {
            throw new RuntimeException('Categories must not expose sort order inputs.');
        }
    }
}

echo "Lookup edit form tests passed.\n";
