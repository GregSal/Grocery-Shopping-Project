<?php
declare(strict_types=1);

$preview = null;
$selected = [];
$databaseId = isset($_GET['database']) ? admin_id($_GET['database']) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = admin_text($_POST, 'action');
    if ($page === 'databases' && $action === 'register') {
        admin_register_database($_POST);
        flash('ok', 'Blank database registered and available for provisioning.');
    } elseif ($page === 'databases' && $action === 'export') {
        require_once __DIR__ . '/connection_file.php';
        $id = admin_id($_POST['id'] ?? null);
        $filePassword = admin_text($_POST, 'file_password');
        if ($filePassword === '' || $filePassword !== admin_text($_POST, 'file_password_confirm')) {
            throw new DomainException('Enter a nonempty file password and matching confirmation.');
        }
        if (admin_text($_POST, 'confirm_export') !== 'yes') {
            throw new DomainException('Confirm the export warning.');
        }
        $file = with_database_lock(static function () use ($id, $filePassword): string {
            $row = admin_registry_row($id);
            $target = connection_file_assert_exportable($row);
            return connection_file_encode(connection_file_effective($row, $target), $filePassword);
        });
        connection_file_download($file);
    } elseif ($page === 'databases' && $action === 'reset') {
        admin_reset_database(admin_id($_POST['id'] ?? null), admin_text($_POST, 'confirmation'));
        flash('ok', 'Database cleared and verified blank. It is ready for reuse.');
    } elseif ($page === 'accounts' && $action === 'reset-password') {
        admin_reset_account_password(
            admin_id($_POST['id'] ?? null),
            admin_text($_POST, 'confirmation'),
            admin_text($_POST, 'new_password'),
            admin_text($_POST, 'password_confirm')
        );
        flash('ok', 'Account password reset. Existing signed-in sessions remain active.');
    } elseif ($page === 'accounts' && $action === 'delete-account') {
        $cleared = admin_delete_account(admin_id($_POST['id'] ?? null), admin_text($_POST, 'confirmation'));
        flash('ok', $cleared ? 'Account deleted and its database cleared for reuse.'
            : 'Login deleted. Any household data was preserved.');
    } elseif ($page === 'shopping-lists' && in_array($action, ['preview', 'delete-lists'], true)) {
        $databaseId = admin_id($_POST['database'] ?? null);
        $selected = admin_list_ids($_POST['lists'] ?? null);
        if ($action === 'preview') {
            $preview = with_database_lock(static function () use ($databaseId, $selected): array {
                return admin_selected_lists(admin_database_target($databaseId), $selected);
            });
        } else {
            $count = admin_delete_shopping_lists($databaseId, $selected, admin_text($_POST, 'confirmation'));
            flash('ok', $count . ' completed shopping list(s) and their lines removed.');
            redirect('shopping-lists', ['database' => $databaseId]);
        }
    } else {
        throw new DomainException('Unknown administration action.');
    }
    if ($preview === null) {
        redirect($page);
    }
}

if ($page === 'accounts') {
    $accounts = db_all(auth_db(), 'SELECT id, name, db_name, db_host, db_port, created_at, password_hash IS NOT NULL AS has_password FROM accounts
        WHERE name IS NOT NULL OR password_hash IS NOT NULL ORDER BY name, id');
    page_header('Accounts', 'accounts');
    ?>
<p>Reset a forgotten account password without changing its household data. Existing signed-in sessions remain active.</p>
<p>Deleting one shared login preserves household data. Deleting the final login clears its database.
Back up household data first. This cannot be undone.</p>
<table class="grid mobile-card-table">
<tr class="mobile-card-head"><th>Account</th><th>Database</th><th>Created</th><th>Password</th><th>Delete</th></tr>
<?php foreach ($accounts as $account): ?>
<tr>
<td data-label="Account"><?= e($account['name'] ?? '(incomplete account)') ?></td>
<td data-label="Database"><?= $account['db_name'] === '' ? 'Disconnected' : e($account['db_name'] . ' @ ' . ($account['db_host'] ?: config()['db_host']) . ':' . ($account['db_port'] ?? config()['db_port'])) ?></td>
<td data-label="Created"><?= e($account['created_at']) ?></td>
<td data-label="Password">
<?php if ($account['name'] !== null && $account['has_password']): ?>
<details>
<summary>Reset password</summary>
<form method="post">
<?= csrf_field() ?><input type="hidden" name="action" value="reset-password"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
<label>Type account name: <?= e($account['name']) ?><input name="confirmation" required autocomplete="off"></label>
<label>New password<input type="password" name="new_password" required autocomplete="new-password"></label>
<label>New password (again)<input type="password" name="password_confirm" required autocomplete="new-password"></label>
<p><button>Reset password</button></p>
</form>
</details>
<?php else: ?>Incomplete login<?php endif; ?>
</td>
<td data-label="Delete">
<?php if ($account['name'] !== null): ?>
<form method="post">
<?= csrf_field() ?><input type="hidden" name="action" value="delete-account"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
<label>Type account name: <?= e($account['name']) ?><input name="confirmation" required autocomplete="off"></label>
<button class="btn-danger">Delete account (and clear if last)</button>
</form>
<?php else: ?>Incomplete login blocks reset; repair its registry record before deleting.<?php endif; ?>
</td></tr>
<?php endforeach; ?>
<?php if (!$accounts): ?><tr><td colspan="5">No accounts.</td></tr><?php endif; ?>
</table>
    <?php
} elseif ($page === 'databases') {
    $inventory = admin_database_inventory();
    $available = count(array_filter($inventory, static fn(array $g): bool => $g['available']));
    page_header('Registered databases', 'databases');
    ?>
<p><strong><?= $available ?> verified blank database(s) available.</strong>
Only registered connections are inspected, not unknown databases on the server.</p>
<p>Reset permanently removes all contents, leaving the database itself available for signup.
Back up data first. Linked databases cannot be reset.</p>
<p>Encrypted exports contain effective database credentials. Choose a strong file password. Anyone with the file and password can use the credentials, potentially beyond one household; share the password separately.</p>
<table class="grid mobile-card-table">
<tr class="mobile-card-head"><th>Database</th><th>Accounts</th><th>Status</th><th>Export</th><th>Reset</th></tr>
<?php foreach ($inventory as $group): $row = $group['row']; ?>
<tr>
<td data-label="Database"><?= e($row['db_name']) ?> @ <?= e($row['db_host'] ?: config()['db_host']) ?>:<?= (int)($row['db_port'] ?? config()['db_port']) ?></td>
<td data-label="Accounts"><?= e(implode(', ', array_map(static fn(array $a): string => $a['name'] ?? '(incomplete)', $group['accounts']))) ?: 'Unlinked' ?></td>
<td data-label="Status"><?= e($group['status']) ?></td>
<td data-label="Export">
<?php if (!in_array($group['status'], ['Protected', 'Unreachable', 'Maintenance/error'], true)): ?>
<details><summary>Export connection</summary>
<form method="post"><?= csrf_field() ?>
<input type="hidden" name="action" value="export"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
<label>File password<input type="password" name="file_password" required autocomplete="new-password"></label>
<label>File password (again)<input type="password" name="file_password_confirm" required autocomplete="new-password"></label>
<label><input type="checkbox" name="confirm_export" value="yes" required> I understand that recipients can use these credentials.</label>
<p><button>Download encrypted connection</button></p>
</form></details>
<?php else: ?>Unavailable<?php endif; ?>
</td>
<td data-label="Reset">
<?php if (!$group['accounts'] && $group['status'] !== 'Protected'): ?>
<form method="post"><?= csrf_field() ?>
<input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
<label>Type database name: <?= e($row['db_name']) ?><input name="confirmation" required autocomplete="off"></label>
<button class="btn-danger">Erase / retry reset</button>
</form>
<?php else: ?>Protected or linked<?php endif; ?>
</td></tr>
<?php endforeach; ?>
<?php if (!$inventory): ?><tr><td colspan="5">No registered databases.</td></tr><?php endif; ?>
</table>
<div class="card">
<h2>Register a new blank database</h2>
<p>Create the database with your hosting provider first. Leave host/user/port blank for configured defaults.
The password is explicit: leave blank only for an actually empty password. Stored passwords are never displayed.</p>
<form method="post" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="register">
<label>Database name<input name="db_name" maxlength="64" required></label>
<label>Database host<input name="db_host" maxlength="255"></label>
<label>Database port <span class="muted small">(blank = default)</span><input type="number" name="db_port" min="1" max="65535"></label>
<label>Database user<input name="db_user" maxlength="64"></label>
<label>Database password<input type="password" name="db_pass" maxlength="255" autocomplete="new-password"></label>
<p><button>Verify and register</button></p>
</form></div>
    <?php
} else {
    page_header('Completed shopping-list cleanup', 'shopping-lists');
    $inventory = admin_database_inventory();
    ?>
<p>Select individual completed lists to remove permanently, including their lines.
Active lists are protected. Dates shown are creation dates, not completion dates.</p>
<form method="get" action="<?= e(url()) ?>" class="form-row">
<input type="hidden" name="p" value="shopping-lists">
<label>Household database<select name="database" required><option value="">Choose a database</option>
<?php foreach ($inventory as $group): $row = $group['row'];
    if ($group['status'] !== 'Nonempty' || !$group['accounts']) { continue; } ?>
<option value="<?= (int)$row['id'] ?>" <?= $databaseId === (int)$row['id'] ? 'selected' : '' ?>><?= e($row['db_name'] . ' @ ' . ($row['db_host'] ?: config()['db_host']) . ':' . ($row['db_port'] ?? config()['db_port'])) ?></option>
<?php endforeach; ?>
</select></label><button>Show lists</button></form>
    <?php if ($databaseId !== null):
        $row = admin_registry_row($databaseId);
        $db = admin_database_target($databaseId);
        if ($preview !== null): ?>
<div class="card"><h2>Confirm removal from <?= e($row['db_name']) ?></h2>
<ul><?php foreach ($preview as $list): ?><li>#<?= (int)$list['id'] ?> <?= e($list['name']) ?> - <?= e($list['created_at']) ?> (<?= e($list['status']) ?>)</li><?php endforeach; ?></ul>
<form method="post"><?= csrf_field() ?>
<input type="hidden" name="action" value="delete-lists"><input type="hidden" name="database" value="<?= $databaseId ?>">
<?php foreach ($selected as $id): ?><input type="hidden" name="lists[]" value="<?= $id ?>"><?php endforeach; ?>
<label>Type database name: <?= e($row['db_name']) ?><input name="confirmation" required autocomplete="off"></label>
<button class="btn-danger">Permanently remove selected lists</button>
<a href="<?= e(url('shopping-lists', ['database' => $databaseId])) ?>">Cancel</a>
</form></div>
        <?php else:
            $lists = db_all($db, 'SELECT sl.*, (SELECT COUNT(*) FROM shopping_list_items sli WHERE sli.list_id = sl.id) AS line_count
                FROM shopping_lists sl ORDER BY sl.created_at, sl.id'); ?>
<h2><?= e($row['db_name']) ?></h2>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="preview"><input type="hidden" name="database" value="<?= $databaseId ?>">
<table class="grid mobile-card-table">
<tr class="mobile-card-head"><th>Select</th><th>List</th><th>Created</th><th>Status</th><th>Lines</th></tr>
<?php foreach ($lists as $list): ?>
<tr><td data-label="Select"><input type="checkbox" name="lists[]" value="<?= (int)$list['id'] ?>" aria-label="<?= e('Select ' . $list['name']) ?>" <?= $list['status'] !== 'done' ? 'disabled' : '' ?>></td>
<td data-label="List">#<?= (int)$list['id'] ?> <?= e($list['name']) ?></td><td data-label="Created"><?= e($list['created_at']) ?></td>
<td data-label="Status"><?= e($list['status']) ?></td><td data-label="Lines"><?= (int)$list['line_count'] ?></td></tr>
<?php endforeach; ?>
<?php if (!$lists): ?><tr><td colspan="5">No shopping lists.</td></tr><?php endif; ?>
</table><p><button>Review selected completed lists</button></p></form>
        <?php endif;
    endif;
}
page_footer();
