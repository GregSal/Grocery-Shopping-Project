<?php
declare(strict_types=1);

require_once __DIR__ . '/../account_lib.php';
require_once __DIR__ . '/../connection_file.php';

$account = require_login();
$error = null;
header('Cache-Control: no-store');
$accessKey = hash('sha256', $account['id'] . ':' . $account['password_hash']);
$unlocked = isset($_SESSION['account_access']) && is_string($_SESSION['account_access'])
    && hash_equals($accessKey, $_SESSION['account_access']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        $action = account_input($_POST, 'action');
        if ($action === 'unlock') {
            account_verified_row((int)$account['id'], account_input($_POST, 'current_password'));
            $_SESSION['account_access'] = $accessKey;
            redirect('account');
        }
        if (!$unlocked) {
            throw new DomainException('Enter your current account password to open Account.');
        }
        if ($action === 'export') {
            account_verified_row((int)$account['id'], account_input($_POST, 'current_password'));
            if ($account['db_name'] === '' || account_input($_POST, 'confirm_export') !== 'yes') {
                throw new DomainException('Connect a database and confirm the export warning.');
            }
            $filePassword = account_input($_POST, 'file_password');
            if ($filePassword === '' || $filePassword !== account_input($_POST, 'file_password_confirm')) {
                throw new DomainException('Enter a nonempty file password and matching confirmation.');
            }
            $currentPassword = account_input($_POST, 'current_password');
            $file = with_database_lock(static function () use ($account, $filePassword, $currentPassword): string {
                $current = account_verified_row((int)$account['id'], $currentPassword);
                $target = connection_file_assert_exportable($current);
                return connection_file_encode(connection_file_effective($current, $target), $filePassword);
            });
            connection_file_download($file);
        } elseif (in_array($action, ['name', 'password'], true)) {
            account_change_identity((int)$account['id'], $_POST);
            if ($action === 'password') {
                session_regenerate_id(true);
                $updated = account_verified_row((int)$account['id'], account_input($_POST, 'new_password'));
                $_SESSION['account_access'] = hash('sha256', $updated['id'] . ':' . $updated['password_hash']);
            }
            flash('ok', $action === 'name' ? 'Account name updated.' : 'Account password updated.');
        } elseif (in_array($action, ['connect', 'fresh_manual', 'fresh', 'disconnect', 'import'], true)) {
            $details = null;
            if ($action === 'import') {
                account_verified_row((int)$account['id'], account_input($_POST, 'current_password'));
                if (account_input($_POST, 'confirm_database') !== 'yes') {
                    throw new DomainException('Confirm the database change first.');
                }
                $upload = $_FILES['connection_file'] ?? [];
                if (!is_array($upload)) {
                    throw new DomainException('Choose a valid connection file.');
                }
                $details = connection_file_upload($upload, account_input($_POST, 'file_password'));
            }
            account_change_database((int)$account['id'], $_POST, $details);
            flash('ok', $action === 'disconnect' ? 'Database disconnected. Its data was preserved.'
                : 'Database connection updated.');
        } else {
            throw new DomainException('Unknown account action.');
        }
        redirect('account');
    } catch (DomainException $ex) {
        $error = $ex->getMessage();
    } catch (PDOException $ex) {
        error_log('Account update database error (SQLSTATE ' . $ex->getCode() . ').');
        $error = 'Could not update the account. Check the database details or contact the administrator.';
    } catch (RuntimeException $ex) {
        error_log('Account update failed.');
        $error = 'Could not update the account. Please try again or contact the administrator.';
    }
}

page_header('Account', 'account');
?>
<?php if ($error && $unlocked): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if (!$unlocked): ?>
<button type="button" data-account-unlock-open hidden>Enter account password</button>
<div class="card" data-account-unlock>
  <h2 id="account-unlock-title">Open Account</h2>
  <p>Enter your current account password to access account settings.</p>
  <?php if ($error): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="unlock">
    <label>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <p><button>Open Account</button> <button type="button" class="btn-quiet" data-account-unlock-cancel hidden>Cancel</button></p>
  </form>
</div>
<?php else: $connected = $account['db_name'] !== ''; ?>
<div class="card">
  <h2>Account name</h2>
  <form method="post" data-account-change>
    <?= csrf_field() ?><input type="hidden" name="action" value="name">
    <label>Account name<input name="name" required maxlength="80" value="<?= e($account['name']) ?>"></label>
    <label data-account-password>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <p><button>Change account name</button></p>
  </form>
</div>
<div class="card">
  <h2>Import a database connection</h2>
  <p class="muted small">The file connects this login to another household; it does not copy data. A blank database is initialized from the template.</p>
  <form method="post" enctype="multipart/form-data" data-account-change>
    <?= csrf_field() ?><input type="hidden" name="action" value="import">
    <label>Connection file<input type="file" name="connection_file" accept=".gdb" required></label>
    <label>Connection file password<input type="password" name="file_password" required autocomplete="off"></label>
    <label data-account-password>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <label><input type="checkbox" name="confirm_database" value="yes" required> I understand that this changes which household data this account uses.</label>
    <p><button>Import and connect</button></p>
  </form>
</div>
<?php if ($connected): ?>
<div class="card">
  <h2>Export database connection</h2>
  <p class="muted small">Choose a strong file password. Anyone with the file and its password can recover and use the database credentials. Shared default credentials may grant access beyond this household. Share the password separately.</p>
  <form method="post" data-account-change>
    <?= csrf_field() ?><input type="hidden" name="action" value="export">
    <label>File password<input type="password" name="file_password" required autocomplete="new-password"></label>
    <label>File password (again)<input type="password" name="file_password_confirm" required autocomplete="new-password"></label>
    <label data-account-password>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <label><input type="checkbox" name="confirm_export" value="yes" required> I understand that the recipient can use these credentials.</label>
    <p><button>Download encrypted connection</button></p>
  </form>
</div>
<?php endif; ?>
<div class="card">
  <h2>Account password</h2>
  <form method="post" data-account-change>
    <?= csrf_field() ?><input type="hidden" name="action" value="password">
    <label data-account-password>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <label>New account password<input type="password" name="new_password" required autocomplete="new-password"></label>
    <label>New account password (again)<input type="password" name="password_confirm" required autocomplete="new-password"></label>
    <p><button>Change account password</button></p>
  </form>
</div>
<div class="card">
  <h2>Database connection</h2>
  <p><?= $connected ? 'Connected to ' . e($account['db_name']) . '.' : 'No household database is connected.' ?></p>
  <p class="muted small">Enter connection details to update settings or connect to an existing household.
    A blank database is initialized from the template. Switching does not copy or delete your previous data.</p>
  <form method="post" autocomplete="off" data-account-change>
    <?= csrf_field() ?>
    <label>Database name<input name="db_name" maxlength="64" required value="<?= e($account['db_name']) ?>"></label>
    <label>Database host <span class="muted small">(blank = default)</span><input name="db_host" maxlength="255" value="<?= e($account['db_host']) ?>"></label>
    <label>Database port <span class="muted small">(blank = default)</span><input type="number" name="db_port" min="1" max="65535" value="<?= e($account['db_port'] === null ? '' : (string)$account['db_port']) ?>"></label>
    <label>Database user <span class="muted small">(blank = default)</span><input name="db_user" maxlength="64" value="<?= e($account['db_user']) ?>"></label>
    <?php if ($connected): ?>
    <label><input type="radio" name="password_choice" value="keep" checked> Keep the current database password</label>
    <?php endif; ?>
    <label><input type="radio" name="password_choice" value="replace" <?= $connected ? '' : 'checked' ?>> Replace or enter database password</label>
    <label>Database password <span class="muted small">(can be empty)</span><input type="password" name="db_pass" maxlength="255" autocomplete="new-password"></label>
    <label data-account-password>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <label><input type="checkbox" name="confirm_database" value="yes" required> I understand that switching changes which household data this account uses.</label>
    <p>
      <button name="action" value="connect">Save settings / connect</button>
      <button name="action" value="fresh_manual">Start new using this blank database</button>
    </p>
  </form>
</div>
<div class="card">
  <h2>Start a new household</h2>
  <p class="muted small">Uses an available reserved database or creates one in automatic mode.
    The new household starts with template data; your previous data is kept separately.</p>
  <form method="post" data-account-change>
    <?= csrf_field() ?><input type="hidden" name="action" value="fresh">
    <label data-account-password>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <label><input type="checkbox" name="confirm_database" value="yes" required> I understand this switches to a new household.</label>
    <p><button>Start a new household</button></p>
  </form>
</div>
<?php if ($connected): ?>
<div class="card">
  <h2>Disconnect</h2>
  <p class="muted small">Your database and its data will be preserved. Only Account and logout will be available until you reconnect.</p>
  <form method="post" data-account-change>
    <?= csrf_field() ?><input type="hidden" name="action" value="disconnect">
    <label data-account-password>Current account password<input type="password" name="current_password" required autocomplete="current-password"></label>
    <label><input type="checkbox" name="confirm_database" value="yes" required> I understand that this account will be disconnected.</label>
    <p><button>Disconnect database</button></p>
  </form>
</div>
<?php endif; ?>
<dialog class="menu-filter-dialog" data-account-confirm aria-labelledby="account-confirm-title">
  <h2 id="account-confirm-title">Confirm account change</h2>
  <form method="dialog">
    <label>Current account password<input type="password" required autocomplete="current-password" data-account-confirm-password></label>
    <p><button type="submit">Continue</button> <button type="button" class="btn-quiet" data-account-confirm-cancel>Cancel</button></p>
  </form>
</dialog>
<?php endif; ?>
<script src="<?= e(rtrim(config()['base_url'], '/')) ?>/assets/js/account.js?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/js/account.js') ?>" defer></script>
<?php page_footer(); ?>
