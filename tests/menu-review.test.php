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
function redirect(string $page, array $params = []): never
{
    $GLOBALS['redirectParams'] = $params;
    throw new RuntimeException('redirect');
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'action' => 'toggle_skip',
    'date' => '2027-01-05',
    'meal_time_id' => '3',
    'week' => '3',
    'weeks' => ['3', '4'],
    'review_start' => '2027-01-04',
    'review_end' => '2027-01-10',
];
try {
    require __DIR__ . '/../src/pages/menu.php';
    throw new RuntimeException('Skip must redirect.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'redirect') {
        throw $error;
    }
}
if ($redirectParams !== [
    'week' => 3, 'weeks' => ['3', '4'],
    'review_start' => '2027-01-04', 'review_end' => '2027-01-10',
] || $writes[0][1] !== ['2027-01-05', 3]) {
    throw new RuntimeException('Skip must retain the selected review range and date.');
}

$today = new DateTimeImmutable('2027-01-01');
$end = menu_rotation_end($today, 3);
if ($end->format('Y-m-d') !== '2027-01-10'
    || menu_rotation_end($today, 4)->format('Y-m-d') !== '2027-01-03'
    || menu_rotation_end($today, 1)->format('Y-m-d') !== '2027-01-24') {
    throw new RuntimeException('Review must end on the Sunday of rotation week 4.');
}
foreach ([
    ['2027-01-01', '2027-01-10', true],
    ['2027-01-10', '2027-01-10', true],
    ['2026-12-31', '2027-01-01', false],
    ['2027-01-01', '2027-01-11', false],
    ['2027-01-05', '2027-01-04', false],
    ['2027-02-29', '2027-03-01', false],
    [['2027-01-01'], '2027-01-10', false],
    ['', '2027-01-10', false],
    ["2027-01-01\0", '2027-01-10', false],
] as [$start, $finish, $valid]) {
    if ((menu_review_range($start, $finish, $today, $end) !== null) !== $valid) {
        throw new RuntimeException('Unexpected review range validation result.');
    }
}
$_SESSION = [
    'account_id' => 17,
    'menu_review_range' => ['account_id' => 17, 'start' => '2027-01-04', 'end' => '2027-01-05'],
];
[$start, $finish] = menu_review_default_range($today, $end);
if ($start->format('Y-m-d') !== '2027-01-04' || $finish->format('Y-m-d') !== '2027-01-05') {
    throw new RuntimeException('The saved review range was not restored.');
}
$_SESSION['account_id'] = 18;
[$start, $finish] = menu_review_default_range($today, $end);
if ($start != $today || $finish->format('Y-m-d') !== '2027-01-07') {
    throw new RuntimeException('A different account must not inherit the saved range.');
}
$_SESSION['account_id'] = 17;
[$start, $finish] = menu_review_default_range(new DateTimeImmutable('2027-01-06'), $end);
if ($start->format('Y-m-d') !== '2027-01-06' || $finish != $end) {
    throw new RuntimeException('An expired range must fall back to the current cycle.');
}
echo "Menu review tests passed.\n";
