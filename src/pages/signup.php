<?php
declare(strict_types=1);

$cfg = config();
$attachMode = $cfg['provision_mode'] === 'attach';
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $name = trim($_POST['name'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password2'] ?? '';

    if ($name === '' || !preg_match('/^[\w .\'-]{2,80}$/u', $name)) {
        $error = 'Please choose an account name (2–80 characters).';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $overrides = [];
        if ($attachMode) {
            $overrides = [
                'db_name' => trim($_POST['db_name'] ?? ''),
                'db_host' => trim($_POST['db_host'] ?? '') ?: null,
                'db_user' => trim($_POST['db_user'] ?? '') ?: null,
                'db_pass' => ($_POST['db_pass'] ?? '') !== '' ? $_POST['db_pass'] : null,
            ];
        }
        try {
            $id = create_account($name, $password, $overrides);
            session_regenerate_id(true);
            $_SESSION['account_id'] = $id;
            flash('ok', 'Welcome! Your account was created from the template.');
            redirect('home');
        } catch (Throwable $ex) {
            $error = 'Could not create the account: ' . $ex->getMessage();
        }
    }
}

page_header('Create account');
?>
<div class="card" style="max-width: 30rem;">
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <p class="muted small">One account is shared by everyone in your household.
     A fresh copy of the reference data (items, recipes, menu, stores) is
     created just for this account.</p>
  <form method="post">
    <?= csrf_field() ?>
    <label for="name">Account name</label>
    <input type="text" id="name" name="name" required value="<?= e($_POST['name'] ?? '') ?>">
    <label for="password">Password</label>
    <input type="password" id="password" name="password" required minlength="8">
    <label for="password2">Password (again)</label>
    <input type="password" id="password2" name="password2" required minlength="8">

    <?php if ($attachMode): ?>
      <h2>Database (created in the hosting control panel)</h2>
      <label for="db_name">Database name</label>
      <input type="text" id="db_name" name="db_name" required>
      <label for="db_host">Database host <span class="muted small">(blank = default)</span></label>
      <input type="text" id="db_host" name="db_host">
      <label for="db_user">Database user <span class="muted small">(blank = default)</span></label>
      <input type="text" id="db_user" name="db_user">
      <label for="db_pass">Database password <span class="muted small">(blank = default)</span></label>
      <input type="password" id="db_pass" name="db_pass">
    <?php endif; ?>

    <p><button type="submit">Create account</button></p>
  </form>
  <p class="small muted">Already have an account? <a href="<?= e(url('login')) ?>">Log in</a>.</p>
</div>
<?php
page_footer();
