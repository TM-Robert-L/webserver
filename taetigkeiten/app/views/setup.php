<?php
defined('APP') or exit;
if (is_setup_done()) redirect('?p=login');
$importFile = DATA_DIR . '/import.json';
$hasImport = is_file($importFile);
$err = '';
$v = ['username' => '', 'fullname' => '', 'org' => setting('org_name')];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v['username'] = trim((string)$_POST['username']);
    $v['fullname'] = trim((string)$_POST['fullname']);
    $v['org'] = trim((string)$_POST['org']);
    $pw = (string)$_POST['password'];
    if (!preg_match('/^[A-Za-z0-9._-]{3,40}$/', $v['username'])) $err = 'Benutzername: 3–40 Zeichen, nur Buchstaben, Ziffern, Punkt, Bindestrich, Unterstrich.';
    elseif ($e = password_problem($pw)) $err = $e;
    elseif ($pw !== (string)$_POST['password2']) $err = 'Die beiden Passwörter stimmen nicht überein.';
    else {
        db()->prepare('INSERT INTO users(username, fullname, pw_hash, is_admin) VALUES(?, ?, ?, 1)')
            ->execute([$v['username'], $v['fullname'], password_hash($pw, PASSWORD_DEFAULT)]);
        $uid = (int)db()->lastInsertId();
        if ($v['org'] !== '') save_setting('org_name', $v['org']);
        $msg = 'Einrichtung abgeschlossen. Bitte anmelden.';
        if ($hasImport && !empty($_POST['import'])) {
            try {
                [$n, $skip, $na] = import_json($importFile, $uid);
                @rename($importFile, $importFile . '.erledigt');
                $msg .= " $n Einträge und $na Fachbereiche übernommen.";
            } catch (Throwable $e) { $msg .= ' Import fehlgeschlagen: ' . $e->getMessage(); }
        }
        flash($msg);
        redirect('?p=login');
    }
}
page_head('Einrichtung');
?>
<div class="card login">
  <h1>Ersteinrichtung</h1>
  <p class="muted">Lege das erste Benutzerkonto an. Es bekommt Verwaltungsrechte (Fachbereiche, Banner, Benutzer).</p>
  <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>Organisation<input name="org" value="<?= h($v['org']) ?>"></label>
    <label>Vollständiger Name (erscheint im PDF)<input name="fullname" value="<?= h($v['fullname']) ?>" required></label>
    <label>Benutzername<input name="username" value="<?= h($v['username']) ?>" autocomplete="username" required></label>
    <label>Passwort (mind. 10 Zeichen)<input name="password" type="password" autocomplete="new-password" required></label>
    <label>Passwort wiederholen<input name="password2" type="password" autocomplete="new-password" required></label>
    <?php if ($hasImport): ?>
      <label class="check"><input type="checkbox" name="import" value="1" checked> Vorhandene Daten aus <code>import.json</code> übernehmen (Tätigkeitsbericht 2026)</label>
    <?php endif; ?>
    <button class="btn primary wide">Einrichten</button>
  </form>
</div>
<?php page_foot();
