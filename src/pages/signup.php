<?php
declare(strict_types=1);

$cfg = config();
$attachMode = $cfg['provision_mode'] === 'attach';
$error = null;
require_once __DIR__ . '/../connection_file.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $name = trim($_POST['name'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password2'] ?? '';
    $databaseChoice = $_POST['database_choice'] ?? 'reserved';

    if ($name === '' || !preg_match('/^[\w .\'-]{2,80}$/u', $name)) {
        $error = 'Please choose an account name (2–80 characters).';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } elseif (!in_array($databaseChoice, $attachMode ? ['reserved', 'manual', 'import'] : ['reserved', 'import'], true)) {
        $error = 'Please choose a database option.';
    } else {
        $overrides = [];
        try {
            if ($attachMode && $databaseChoice === 'manual') {
                $overrides = [
                    'db_name' => trim($_POST['db_name'] ?? ''),
                    'db_host' => trim($_POST['db_host'] ?? '') ?: null,
                    'db_user' => trim($_POST['db_user'] ?? '') ?: null,
                    'db_pass' => $_POST['db_pass'] ?? '',
                    'db_port' => db_optional_port($_POST['db_port'] ?? ''),
                ];
            }
            if ($databaseChoice === 'import') {
                $upload = $_FILES['connection_file'] ?? [];
                if (!is_array($upload) || !is_string($_POST['file_password'] ?? null)) {
                    throw new DomainException('Choose a valid connection file and enter its password.');
                }
                $overrides = connection_file_upload($upload, $_POST['file_password']);
                $id = create_account($name, $password, $overrides, true);
            } else {
                $id = create_account($name, $password, $overrides);
            }
            session_regenerate_id(true);
            $_SESSION['account_id'] = $id;
            flash('ok', 'Welcome! Your account was created.');
            redirect('home');
        } catch (PDOException $ex) {
            error_log('Account creation database error (SQLSTATE ' . $ex->getCode() . ').');
            $error = 'Could not create the account. Please check the database details or contact the administrator.';
        } catch (DomainException $ex) {
            $error = $ex->getMessage();
        } catch (RuntimeException $ex) {
            $error = 'Could not create the account: ' . $ex->getMessage();
        }
    }
}

page_header('Create account');
?>
<div class="card" style="max-width: 30rem;">
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <p class="muted small">One account is shared by everyone in your household.
     New databases start with a copy of the reference data (items, recipes,
     menu, stores). An existing database can also be shared by accounts.</p>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <label for="name">Account name</label>
    <input type="text" id="name" name="name" required value="<?= e($_POST['name'] ?? '') ?>">
    <label for="password">Password</label>
    <input type="password" id="password" name="password" required minlength="8">
    <label for="password2">Password (again)</label>
    <input type="password" id="password2" name="password2" required minlength="8">

      <h2>Database</h2>
      <label><input type="radio" name="database_choice" value="reserved"
        <?= ($_POST['database_choice'] ?? 'reserved') === 'reserved' ? 'checked' : '' ?>> <?= $attachMode ? 'Use a reserved database' : 'Use a reserved database or create one automatically' ?></label>
    <?php if ($attachMode): ?>
      <label><input type="radio" name="database_choice" value="manual"
        <?= ($_POST['database_choice'] ?? '') === 'manual' ? 'checked' : '' ?>> Enter database connection details</label>
      <p class="muted small">Enter details to use a pre-created database or share an existing account's database.</p>
      <label for="db_name">Database name</label>
      <input type="text" id="db_name" name="db_name" value="<?= e($_POST['db_name'] ?? '') ?>">
      <label for="db_host">Database host <span class="muted small">(blank = default)</span></label>
      <input type="text" id="db_host" name="db_host" value="<?= e($_POST['db_host'] ?? '') ?>">
      <label for="db_port">Database port <span class="muted small">(blank = default)</span></label>
      <input type="number" id="db_port" name="db_port" min="1" max="65535" value="<?= e($_POST['db_port'] ?? '') ?>">
      <label for="db_user">Database user <span class="muted small">(blank = default)</span></label>
      <input type="text" id="db_user" name="db_user" value="<?= e($_POST['db_user'] ?? '') ?>">
      <label for="db_pass">Database password <span class="muted small">(leave blank only if the database password is empty)</span></label>
      <input type="password" id="db_pass" name="db_pass">
    <?php endif; ?>
    <label><input type="radio" name="database_choice" value="import"
      <?= ($_POST['database_choice'] ?? '') === 'import' ? 'checked' : '' ?>> Use an encrypted connection file</label>
    <label for="connection_file">Connection file</label>
    <input type="file" id="connection_file" name="connection_file" accept=".gdb">
    <label for="file_password">Connection file password</label>
    <input type="password" id="file_password" name="file_password" autocomplete="off">

    <p><button type="submit">Create account</button></p>
  </form>
  <p class="small muted">Already have an account? <a href="<?= e(url('login')) ?>">Log in</a>.</p>
</div>
<?php
page_footer();
