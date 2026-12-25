<?php
declare(strict_types=1);

define('GROCERY_ADMIN', true);
require __DIR__ . '/../src/config.php';
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/provision.php';
require __DIR__ . '/../src/admin_auth.php';
require __DIR__ . '/../src/admin_lib.php';
require __DIR__ . '/../src/layout.php';

if (!admin_configured()) {
    http_response_code(503);
    exit('Administration is disabled. Configure a separate admin username and password hash.');
}
admin_session_boot();

$templatePages = [
    'items' => 'items.php', 'recipes' => 'recipes.php', 'recipe' => 'recipe_edit.php',
    'stores' => 'stores.php', 'store' => 'store_edit.php', 'categories' => 'categories.php',
    'tags' => 'tags.php', 'people' => 'people.php', 'menu' => 'menu.php',
];
$lookupPages = [
    'seasons' => ['table' => 'seasons', 'title' => 'Seasons', 'has_sort' => false, 'has_description' => true],
    'complexity' => ['table' => 'meal_complexity', 'title' => 'Meal complexity', 'has_description' => true],
    'meal-times' => ['table' => 'meal_times', 'title' => 'Meal times', 'has_enabled' => true],
];
$page = $_GET['p'] ?? 'databases';
if (!is_string($page) || (!in_array($page, ['login', 'logout', 'databases', 'accounts', 'shopping-lists'], true)
    && !isset($templatePages[$page]) && !isset($lookupPages[$page]))) {
    http_response_code(404);
    exit('Unknown administration page.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
}
if ($page !== 'login') {
    require_admin();
}

try {
    if ($page === 'login') {
        if (admin_authenticated()) {
            redirect('databases');
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (admin_login(admin_text($_POST, 'username'), admin_text($_POST, 'password'))) {
                redirect('databases');
            }
            flash('error', 'Login failed or too many attempts. Check your credentials or wait 15 minutes.');
            redirect('login');
        }
        page_header('Admin login');
        ?>
<div class="card" style="max-width:30rem;">
<form method="post">
<?= csrf_field() ?>
<label for="username">Admin username</label><input id="username" name="username" autocomplete="username" required>
<label for="password">Admin password</label><input id="password" name="password" type="password" autocomplete="current-password" required>
<p><button>Log in</button></p>
</form>
<p class="muted">This login is separate from household accounts.</p>
</div>
        <?php
        page_footer();
    } elseif ($page === 'logout') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit('Use the logout button.');
        }
        logout();
        redirect('login');
    } elseif (isset($templatePages[$page]) || isset($lookupPages[$page])) {
        $GLOBALS['template_editor_db'] = template_db();
        if (isset($templatePages[$page])) {
            require __DIR__ . '/../src/pages/' . $templatePages[$page];
        } else {
            require __DIR__ . '/../src/lookup_crud.php';
            lookup_crud_page($lookupPages[$page] + ['page' => $page, 'nav' => $page]);
        }
    } else {
        require __DIR__ . '/../src/admin_pages.php';
    }
} catch (PDOException $ex) {
    error_log('Admin operation failed on ' . $page . ' (SQLSTATE ' . $ex->getCode() . ').');
    $message = 'The operation could not complete. Check database connectivity, permissions and the auth migration. '
        . 'If deleting an account or resetting a database, inspect Accounts and Databases before retrying; '
        . 'a login may have been removed while its database remains unavailable.';
} catch (DomainException $ex) {
    $message = $ex->getMessage();
    $errorStatus = 400;
} catch (RuntimeException $ex) {
    error_log('Admin operation failed on ' . $page . ': ' . $ex->getMessage());
    $message = $ex->getMessage();
}
if (isset($message)) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        flash('error', $message);
        redirect($page, array_diff_key($_GET, ['p' => true]));
    }
    http_response_code($errorStatus ?? 500);
    page_header('Administration error');
    echo '<p class="flash flash-error">' . e($message) . '</p>';
    page_footer();
}
