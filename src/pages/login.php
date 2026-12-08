<?php
declare(strict_types=1);

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (login(trim($_POST['name'] ?? ''), $_POST['password'] ?? '')) {
        redirect('home');
    }
    $error = 'Wrong account name or password.';
}

page_header('Log in');
?>
<div class="card" style="max-width: 26rem;">
  <?php if ($error): ?><div class="flash flash-error"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label for="name">Account name</label>
    <input type="text" id="name" name="name" required autofocus
           value="<?= e($_POST['name'] ?? '') ?>">
    <label for="password">Password</label>
    <input type="password" id="password" name="password" required>
    <p><button type="submit">Log in</button></p>
  </form>
  <p class="small muted">No account yet? <a href="<?= e(url('signup')) ?>">Create one</a>.</p>
</div>
<?php
page_footer();
