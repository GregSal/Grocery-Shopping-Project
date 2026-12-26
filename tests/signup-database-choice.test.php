<?php
declare(strict_types=1);

function config(): array { return ['provision_mode' => 'attach']; }
function csrf_verify(): void { $GLOBALS['csrf_verified'] = true; }
function csrf_field(): string { return '<input name="csrf" value="test">'; }
function page_header(string $title): void {}
function page_footer(): void {}
function url(string $page): string { return $page; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
require __DIR__ . '/../src/db.php';
function create_account(string $name, string $password, array $overrides = []): int
{
    $GLOBALS['account_request'] = [$name, $password, $overrides];
    throw new RuntimeException('Test signup stopped.');
}
function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function submit_signup(array $data): string
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $data + ['name' => 'Household', 'password' => 'password', 'password2' => 'password'];
    $GLOBALS['csrf_verified'] = false;
    $GLOBALS['account_request'] = null;
    ob_start();
    require __DIR__ . '/../src/pages/signup.php';
    return ob_get_clean();
}

$html = submit_signup(['database_choice' => 'reserved']);
check($GLOBALS['csrf_verified'] && $GLOBALS['account_request'][2] === [],
    'Reserved signup must verify CSRF and request a pool database.');
check(str_contains($html, 'name="database_choice" value="reserved"')
    && str_contains($html, 'name="database_choice" value="manual"'),
    'Both database choices must be available.');

$html = submit_signup([
    'database_choice' => 'manual',
    'db_name' => 'shared_database',
    'db_host' => 'db.example',
    'db_user' => 'database_user',
    'db_pass' => '',
]);
check($GLOBALS['csrf_verified'] && $GLOBALS['account_request'][2] === [
    'db_name' => 'shared_database',
    'db_host' => 'db.example',
    'db_user' => 'database_user',
    'db_pass' => '',
    'db_port' => null,
], 'Manual signup must pass the supplied database details, including an empty password.');

$html = submit_signup(['database_choice' => 'invalid']);
check($GLOBALS['csrf_verified'] && $GLOBALS['account_request'] === null
    && str_contains($html, 'Please choose a database option.'),
    'An invalid database choice must not create an account.');

echo "Signup database choice tests passed.\n";
