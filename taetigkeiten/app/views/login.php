<?php
defined('APP') or exit;
if (current_user()) redirect('?p=tag');
$err = '';
$name = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim((string)($_POST['username'] ?? ''));
    $err = attempt_login($name, (string)($_POST['password'] ?? ''));
    if (!$err) redirect('?p=tag');
}
page_head('Anmelden');
?>
<div class="card login">
  <div class="login-head"><span class="logo big">✓</span>
    <h1><?= h(setting('app_title')) ?></h1>
    <p class="muted"><?= h(setting('org_name')) ?></p>
  </div>
  <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
  <form method="post" autocomplete="on">
    <?= csrf_field() ?>
    <label>Benutzername<input name="username" value="<?= h($name) ?>" autocomplete="username" required autofocus></label>
    <label>Passwort<input name="password" type="password" autocomplete="current-password" required></label>
    <button class="btn primary wide">Anmelden</button>
  </form>
</div>
<?php page_foot();
