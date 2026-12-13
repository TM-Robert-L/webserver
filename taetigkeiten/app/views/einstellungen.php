<?php
defined('APP') or exit;
$u = current_user();
$admin = (bool)$u['is_admin'];
$tabs = $admin
    ? ['allgemein' => 'Allgemein', 'fachbereiche' => 'Fachbereiche', 'gruppen' => 'Gruppen', 'abwesenheit' => 'Abwesenheiten', 'pdf' => 'PDF & Banner', 'benutzer' => 'Benutzer', 'sicherung' => 'Datensicherung', 'konto' => 'Mein Konto']
    : ['konto' => 'Mein Konto'];
$t = (string)($_GET['t'] ?? array_key_first($tabs));
if (!isset($tabs[$t])) $t = 'konto';
$back = '?p=einstellungen&t=' . $t;

// ------------------------------------------------------------ Aktionen
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = (string)($_POST['action'] ?? '');
    $adminActions = ['general', 'area_add', 'area_save', 'area_move', 'area_delete', 'pdf', 'banner_upload', 'banner_delete',
                     'user_add', 'user_update', 'user_pw', 'backup', 'import', 'group_save', 'group_delete', 'abs_save', 'abs_add', 'abs_delete'];
    if (in_array($a, $adminActions, true) && !$admin) { http_response_code(403); exit('Keine Berechtigung.'); }

    switch ($a) {
    case 'general':
        save_setting('app_title', trim((string)$_POST['app_title']) ?: DEFAULT_SETTINGS['app_title']);
        save_setting('org_name', trim((string)$_POST['org_name']));
        $step = (string)$_POST['hour_step'];
        save_setting('hour_step', in_array($step, ['0.25', '0.5', '0.1', '1'], true) ? $step : '0.25');
        save_setting('default_area', (string)(int)($_POST['default_area'] ?? 0) ?: '');
        save_setting('show_times', !empty($_POST['show_times']) ? '1' : '0');
        $qh = array_map(fn($h) => fmt_h($h, false), array_filter(array_map('parse_hours', preg_split('/[;\s]+/', (string)$_POST['quick_hours'])), fn($h) => $h !== null && $h > 0));
        save_setting('quick_hours', $qh ? implode('; ', $qh) : DEFAULT_SETTINGS['quick_hours']);
        save_setting('session_hours', (string)max(1, min(168, (int)$_POST['session_hours'])));
        save_setting('lock_after', (string)max(3, min(20, (int)$_POST['lock_after'])));
        save_setting('lock_minutes', (string)max(1, min(1440, (int)$_POST['lock_minutes'])));
        flash('Einstellungen gespeichert.');
        break;

    case 'area_add':
        $name = trim((string)$_POST['name']);
        if ($name === '') { flash('Bitte einen Namen angeben.', 'err'); break; }
        $nr = (int)db()->query('SELECT COALESCE(MAX(nr), 0) + 1 FROM areas')->fetchColumn();
        $sort = (int)db()->query('SELECT COALESCE(MAX(sort), 0) + 10 FROM areas')->fetchColumn();
        db()->prepare('INSERT INTO areas(nr, name, active, sort) VALUES(?, ?, 1, ?)')->execute([$nr, $name, $sort]);
        $newId = (int)db()->lastInsertId();
        $added = '';
        if (!empty($_POST['to_all'])) {
            $gid = db()->query("SELECT id FROM area_groups WHERE name = 'Alle Fachbereiche' LIMIT 1")->fetchColumn();
            if ($gid) { db()->prepare('INSERT OR IGNORE INTO group_members(group_id, area_id, weight) VALUES(?, ?, 1)')->execute([$gid, $newId]); $added = ' und in „Alle Fachbereiche“ aufgenommen'; }
        }
        flash("Fachbereich „{$name}“ angelegt{$added}.");
        break;

    case 'area_save':
        foreach ((array)($_POST['areas'] ?? []) as $id => $row) {
            $name = trim((string)($row['name'] ?? ''));
            if ($name === '') continue;
            db()->prepare('UPDATE areas SET name = ?, active = ? WHERE id = ?')
                ->execute([$name, !empty($row['active']) ? 1 : 0, (int)$id]);
        }
        flash('Fachbereiche gespeichert.');
        break;

    case 'area_move':
        $list = areas();
        $ids = array_column($list, 'id');
        $i = array_search((int)$_POST['id'], $ids);
        $j = $i === false ? false : $i + ($_POST['dir'] === 'up' ? -1 : 1);
        if ($i !== false && isset($ids[$j])) { [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; }
        foreach ($ids as $k => $id) db()->prepare('UPDATE areas SET sort = ? WHERE id = ?')->execute([($k + 1) * 10, $id]);
        break;

    case 'area_delete':
        $id = (int)$_POST['id'];
        $st = db()->prepare('SELECT COUNT(*) FROM entries WHERE area_id = ?'); $st->execute([$id]);
        if ($st->fetchColumn() > 0) { flash('Dieser Fachbereich hat Einträge und kann nur deaktiviert werden.', 'err'); break; }
        db()->prepare('DELETE FROM areas WHERE id = ?')->execute([$id]);
        flash('Fachbereich gelöscht.');
        break;

    case 'group_save':
        $gid = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $members = [];
        foreach ((array)($_POST['m'] ?? []) as $aid => $row) {
            if (empty($row['on']) || !isset(area_map()[(int)$aid])) continue;
            $members[(int)$aid] = 1;   // immer gleichmäßig verteilt
        }
        if ($name === '') { flash('Bitte einen Namen für die Gruppe angeben.', 'err'); break; }
        if (count($members) < 2) { flash('Eine Gruppe braucht mindestens zwei Fachbereiche.', 'err'); break; }
        $pdo = db(); $pdo->beginTransaction();
        if ($gid) {
            $pdo->prepare('UPDATE area_groups SET name = ?, active = ? WHERE id = ?')->execute([$name, !empty($_POST['active']) ? 1 : 0, $gid]);
            $pdo->prepare('DELETE FROM group_members WHERE group_id = ?')->execute([$gid]);
        } else {
            $sort = (int)$pdo->query('SELECT COALESCE(MAX(sort), 0) + 10 FROM area_groups')->fetchColumn();
            $pdo->prepare('INSERT INTO area_groups(name, active, sort) VALUES(?, 1, ?)')->execute([$name, $sort]);
            $gid = (int)$pdo->lastInsertId();
        }
        $ins = $pdo->prepare('INSERT INTO group_members(group_id, area_id, weight) VALUES(?, ?, ?)');
        foreach ($members as $aid => $w) $ins->execute([$gid, $aid, $w]);
        $pdo->commit();
        flash("Gruppe „{$name}“ gespeichert.");
        $back .= '#g' . $gid;
        break;

    case 'group_delete':
        $gid = (int)$_POST['id'];
        $st = db()->prepare('SELECT COUNT(*) FROM entries WHERE group_id = ?'); $st->execute([$gid]);
        if ($st->fetchColumn() > 0) { flash('Diese Gruppe wird in Einträgen benutzt und kann nur deaktiviert werden.', 'err'); break; }
        db()->prepare('DELETE FROM area_groups WHERE id = ?')->execute([$gid]);
        flash('Gruppe gelöscht.');
        break;

    case 'abs_save':
        foreach ((array)($_POST['abs'] ?? []) as $id => $row) {
            $name = trim((string)($row['name'] ?? ''));
            $hrs = parse_hours($row['hours'] ?? '');
            if ($name === '' || $hrs === null) continue;
            db()->prepare('UPDATE absence_types SET name = ?, hours = ?, active = ? WHERE id = ?')
                ->execute([$name, $hrs, !empty($row['active']) ? 1 : 0, (int)$id]);
        }
        save_setting('absences_visible', !empty($_POST['absences_visible']) ? '1' : '0');
        unset($_SESSION['show_abs']);
        flash('Abwesenheiten gespeichert.');
        break;

    case 'abs_add':
        $name = trim((string)$_POST['name']); $hrs = parse_hours($_POST['hours'] ?? '') ?? 7.9;
        if ($name === '') { flash('Bitte einen Namen angeben.', 'err'); break; }
        $sort = (int)db()->query('SELECT COALESCE(MAX(sort), 0) + 10 FROM absence_types')->fetchColumn();
        db()->prepare('INSERT INTO absence_types(name, hours, active, sort) VALUES(?, ?, 1, ?)')->execute([$name, $hrs, $sort]);
        flash("Abwesenheitsart „{$name}“ angelegt.");
        break;

    case 'abs_delete':
        $id = (int)$_POST['id'];
        $st = db()->prepare('SELECT COUNT(*) FROM entries WHERE absence_id = ?'); $st->execute([$id]);
        if ($st->fetchColumn() > 0) { flash('Diese Art wird in Einträgen benutzt und kann nur ausgeblendet werden.', 'err'); break; }
        db()->prepare('DELETE FROM absence_types WHERE id = ?')->execute([$id]);
        flash('Abwesenheitsart gelöscht.');
        break;

    case 'pdf':
        foreach (['pdf_title', 'pdf_intro', 'pdf_footer', 'pdf_sign_left', 'pdf_sign_right'] as $k) save_setting($k, trim((string)($_POST[$k] ?? '')));
        foreach (['pdf_month_totals', 'pdf_show_notes', 'pdf_show_times', 'pdf_signatures'] as $k) save_setting($k, !empty($_POST[$k]) ? '1' : '0');
        save_setting('pdf_banner_height', (string)max(10, min(80, (int)$_POST['pdf_banner_height'])));
        flash('PDF-Einstellungen gespeichert.');
        break;

    case 'banner_upload':
        $f = $_FILES['banner'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            $code = $f['error'] ?? -1;
            flash($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE ? 'Die Datei ist zu groß (max. 8 MB).' : 'Keine Datei hochgeladen.', 'err');
            break;
        }
        $info = @getimagesize($f['tmp_name']);
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg'][$info['mime'] ?? ''] ?? null;
        if (!$ext) { flash('Bitte ein Bild als PNG oder JPG hochladen.', 'err'); break; }
        if ($ext === 'png') {
            // FPDF verträgt kein Interlacing und keine 16-Bit-PNGs → Kopfbytes prüfen
            $hdr = file_get_contents($f['tmp_name'], false, null, 0, 33);
            $bits = ord($hdr[24]); $interlace = ord($hdr[28]);
            if ($bits > 8 || $interlace) {
                if (function_exists('imagecreatefrompng')) {
                    $im = imagecreatefrompng($f['tmp_name']); imagesavealpha($im, true); imageinterlace($im, false);
                    imagepng($im, $f['tmp_name']); imagedestroy($im);
                } else { flash('Dieses PNG (16 Bit oder „interlaced“) kann nicht verwendet werden. Bitte als normales PNG oder JPG speichern.', 'err'); break; }
            }
        }
        $old = banner_path();
        $name = 'banner-' . date('YmdHis') . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], DATA_DIR . '/' . $name)) { flash('Banner konnte nicht gespeichert werden.', 'err'); break; }
        if ($old) @unlink($old);
        save_setting('banner_file', $name);
        flash('Banner hochgeladen (' . $info[0] . ' × ' . $info[1] . ' Pixel).');
        break;

    case 'banner_delete':
        if ($old = banner_path()) @unlink($old);
        save_setting('banner_file', '');
        flash('Banner entfernt.');
        break;

    case 'user_add':
        $un = trim((string)$_POST['username']); $fn = trim((string)$_POST['fullname']); $pw = (string)$_POST['password'];
        if (!preg_match('/^[A-Za-z0-9._-]{3,40}$/', $un)) { flash('Benutzername: 3–40 Zeichen, nur Buchstaben, Ziffern, . _ -', 'err'); break; }
        if ($e = password_problem($pw)) { flash($e, 'err'); break; }
        try {
            db()->prepare('INSERT INTO users(username, fullname, pw_hash, is_admin) VALUES(?, ?, ?, ?)')
                ->execute([$un, $fn, password_hash($pw, PASSWORD_DEFAULT), !empty($_POST['is_admin']) ? 1 : 0]);
            flash("Benutzer „{$un}“ angelegt.");
        } catch (PDOException $e) { flash('Diesen Benutzernamen gibt es schon.', 'err'); }
        break;

    case 'user_update':
        $id = (int)$_POST['id'];
        $isAdmin = !empty($_POST['is_admin']) ? 1 : 0; $active = !empty($_POST['active']) ? 1 : 0;
        if ($id === (int)$u['id'] && (!$isAdmin || !$active)) { flash('Du kannst dir selbst die Verwaltungsrechte nicht entziehen.', 'err'); break; }
        db()->prepare('UPDATE users SET fullname = ?, is_admin = ?, active = ? WHERE id = ?')
            ->execute([trim((string)$_POST['fullname']), $isAdmin, $active, $id]);
        flash('Benutzer gespeichert.');
        break;

    case 'user_pw':
        $pw = (string)$_POST['password'];
        if ($e = password_problem($pw)) { flash($e, 'err'); break; }
        db()->prepare('UPDATE users SET pw_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), (int)$_POST['id']]);
        flash('Passwort neu gesetzt.');
        break;

    case 'backup':
        $tmp = tempnam(sys_get_temp_dir(), 'tn');
        @unlink($tmp);
        db()->exec('VACUUM INTO ' . db()->quote($tmp));
        header('Content-Type: application/vnd.sqlite3');
        header('Content-Disposition: attachment; filename="taetigkeiten-sicherung-' . date('Y-m-d') . '.sqlite"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp); @unlink($tmp);
        exit;

    case 'import':
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) { flash('Keine Datei hochgeladen.', 'err'); break; }
        try {
            [$n, $skip, $na] = import_json($f['tmp_name'], (int)$u['id']);
            flash("Import: $n Einträge übernommen, $skip übersprungen (doppelt/ungültig), $na neue Fachbereiche.");
        } catch (Throwable $e) { flash('Import fehlgeschlagen: ' . $e->getMessage(), 'err'); }
        break;

    case 'my_account':
        db()->prepare('UPDATE users SET fullname = ? WHERE id = ?')->execute([trim((string)$_POST['fullname']), $u['id']]);
        flash('Name gespeichert.');
        break;

    case 'my_pw':
        $cur = (string)$_POST['current']; $pw = (string)$_POST['password'];
        if (!password_verify($cur, $u['pw_hash'])) { flash('Das aktuelle Passwort ist falsch.', 'err'); break; }
        if ($e = password_problem($pw)) { flash($e, 'err'); break; }
        if ($pw !== (string)$_POST['password2']) { flash('Die neuen Passwörter stimmen nicht überein.', 'err'); break; }
        db()->prepare('UPDATE users SET pw_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
        session_regenerate_id(true);
        flash('Passwort geändert.');
        break;
    }
    redirect($back);
}

page_head('Einstellungen', 'einstellungen');
?>
<h1>Einstellungen</h1>
<nav class="tabs">
  <?php foreach ($tabs as $k => $l): ?><a href="?p=einstellungen&t=<?= $k ?>" class="<?= $k === $t ? 'on' : '' ?>"><?= h($l) ?></a><?php endforeach; ?>
</nav>

<?php if ($t === 'allgemein'): ?>
<section class="card">
  <form method="post" class="settings">
    <?= csrf_field() ?><input type="hidden" name="action" value="general">
    <label>Name der Anwendung<input name="app_title" value="<?= h(setting('app_title')) ?>"></label>
    <label>Organisation (Anmeldeseite, PDF)<input name="org_name" value="<?= h(setting('org_name')) ?>"></label>
    <label>Stunden-Schritte bei der Eingabe
      <select name="hour_step">
        <?php foreach (['0.25' => 'Viertelstunden (0,25)', '0.5' => 'Halbe Stunden (0,5)', '0.1' => 'Zehntel (0,1)', '1' => 'Ganze Stunden'] as $k => $l): ?>
          <option value="<?= $k ?>" <?= setting('hour_step') === $k ? 'selected' : '' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Vorausgewählter Fachbereich bei neuen Einträgen <?= area_select('default_area', setting('default_area'), true, true, '– keiner (zuletzt benutzter) –') ?></label>
    <label>Schnellwahl-Stunden beim Erfassen (mit Semikolon getrennt)<input name="quick_hours" value="<?= h(setting('quick_hours')) ?>" placeholder="0,25; 0,5; 1; 2; 4; 7,9"></label>
    <label class="check"><input type="checkbox" name="show_times" value="1" <?= setting('show_times') === '1' ? 'checked' : '' ?>> Eingabe von Uhrzeit von–bis anbieten</label>
    <h3>Sicherheit</h3>
    <div class="row">
      <label>Automatisch abmelden nach (Stunden)<input type="number" name="session_hours" min="1" max="168" value="<?= h(setting('session_hours')) ?>"></label>
      <label>Sperre nach Fehlversuchen<input type="number" name="lock_after" min="3" max="20" value="<?= h(setting('lock_after')) ?>"></label>
      <label>Sperrdauer (Minuten)<input type="number" name="lock_minutes" min="1" max="1440" value="<?= h(setting('lock_minutes')) ?>"></label>
    </div>
    <button class="btn primary">Speichern</button>
  </form>
</section>

<?php elseif ($t === 'fachbereiche'):
    $counts = [];
    foreach (db()->query('SELECT area_id, COUNT(*) n, SUM(hours) h FROM entries GROUP BY area_id') as $r) $counts[$r['area_id']] = $r;
?>
<section class="card">
  <p class="muted">Inaktive Fachbereiche erscheinen nicht mehr in der Auswahl, ihre Einträge bleiben erhalten. Löschen geht nur ohne Einträge.</p>
  <form method="post" id="areas-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="area_save">
    <table class="list areas">
      <thead><tr><th>Nr.</th><th>Name</th><th>Aktiv</th><th class="num">Einträge</th><th class="num">Std.</th><th></th></tr></thead>
      <tbody>
      <?php foreach (areas() as $a): $c = $counts[$a['id']] ?? null; ?>
        <tr class="<?= $a['active'] ? '' : 'inactive' ?>">
          <td class="muted"><?= h((string)$a['nr']) ?></td>
          <td><input name="areas[<?= $a['id'] ?>][name]" value="<?= h($a['name']) ?>" required></td>
          <td><input type="checkbox" name="areas[<?= $a['id'] ?>][active]" value="1" <?= $a['active'] ? 'checked' : '' ?>></td>
          <td class="num"><?= $c ? (int)$c['n'] : '' ?></td>
          <td class="num"><?= $c ? fmt_h($c['h']) : '' ?></td>
          <td class="nowrap">
            <button class="btn small ghost" form="mv-up-<?= $a['id'] ?>" title="nach oben">↑</button>
            <button class="btn small ghost" form="mv-dn-<?= $a['id'] ?>" title="nach unten">↓</button>
            <?php if (!$c): ?><button class="btn small danger-ghost" form="del-<?= $a['id'] ?>">Löschen</button><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <button class="btn primary">Änderungen speichern</button>
  </form>
  <?php foreach (areas() as $a): ?>
    <form method="post" id="mv-up-<?= $a['id'] ?>" class="hidden"><?= csrf_field() ?><input type="hidden" name="action" value="area_move"><input type="hidden" name="id" value="<?= $a['id'] ?>"><input type="hidden" name="dir" value="up"></form>
    <form method="post" id="mv-dn-<?= $a['id'] ?>" class="hidden"><?= csrf_field() ?><input type="hidden" name="action" value="area_move"><input type="hidden" name="id" value="<?= $a['id'] ?>"><input type="hidden" name="dir" value="down"></form>
    <form method="post" id="del-<?= $a['id'] ?>" class="hidden" data-confirm="Fachbereich „<?= h($a['name']) ?>“ löschen?"><?= csrf_field() ?><input type="hidden" name="action" value="area_delete"><input type="hidden" name="id" value="<?= $a['id'] ?>"></form>
  <?php endforeach; ?>
</section>
<section class="card">
  <h2>Neuer Fachbereich</h2>
  <form method="post" class="row end">
    <?= csrf_field() ?><input type="hidden" name="action" value="area_add">
    <label class="grow">Name<input name="name" required></label>
    <?php if (db()->query("SELECT 1 FROM area_groups WHERE name = 'Alle Fachbereiche'")->fetchColumn()): ?>
      <label class="check"><input type="checkbox" name="to_all" value="1" checked> auch in Gruppe „Alle Fachbereiche“</label>
    <?php endif; ?>
    <button class="btn primary">Anlegen</button>
  </form>
</section>

<?php elseif ($t === 'gruppen'):
    $gcounts = [];
    foreach (db()->query('SELECT group_id, COUNT(*) n, SUM(hours) h FROM entries WHERE group_id IS NOT NULL GROUP BY group_id') as $r) $gcounts[$r['group_id']] = $r;
    $groupForm = function (?array $g) use ($gcounts) {
        $members = $g['members'] ?? [];
        $c = $g ? ($gcounts[$g['id']] ?? null) : null;
        ob_start(); ?>
  <section class="card group-card" id="g<?= $g['id'] ?? 'neu' ?>">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="group_save"><input type="hidden" name="id" value="<?= $g['id'] ?? '' ?>">
      <div class="row end">
        <label class="grow"><?= $g ? 'Name der Gruppe' : 'Neue Gruppe – Name' ?><input name="name" value="<?= h($g['name'] ?? '') ?>" required placeholder="z. B. Schulsozialarbeit (alle SSA)"></label>
        <?php if ($g): ?><label class="check"><input type="checkbox" name="active" value="1" <?= $g['active'] ? 'checked' : '' ?>> aktiv</label><?php endif; ?>
      </div>
      <table class="list members">
        <thead><tr><th></th><th>Fachbereich</th><th class="num">Anteil bei 4 h</th></tr></thead>
        <tbody>
        <?php $sp = split_hours(4.0, $members);
        foreach (areas() as $a): if (!$a['active'] && !isset($members[$a['id']])) continue; $on = isset($members[$a['id']]); ?>
          <tr class="<?= $on ? '' : 'muted' ?>">
            <td><input type="checkbox" id="m<?= $g['id'] ?? 'n' ?>-<?= $a['id'] ?>" name="m[<?= $a['id'] ?>][on]" value="1" <?= $on ? 'checked' : '' ?>></td>
            <td><label class="check plain" for="m<?= $g['id'] ?? 'n' ?>-<?= $a['id'] ?>"><?= h($a['name']) ?></label></td>
            <td class="num"><?= $on ? fmt_h($sp[$a['id']]) . ' h' : '' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="muted small">Die Stunden werden immer gleichmäßig auf alle angehakten Fachbereiche verteilt. Die Vorschau aktualisiert sich nach dem Speichern.</p>
      <div class="actions">
        <button class="btn primary"><?= $g ? 'Gruppe speichern' : 'Gruppe anlegen' ?></button>
        <?php if ($g && !$c): ?><button class="btn danger-ghost" form="gdel-<?= $g['id'] ?>">Löschen</button><?php endif; ?>
        <?php if ($c): ?><span class="muted small"><?= (int)$c['n'] ?> Einträge, <?= fmt_h($c['h']) ?> h. Änderungen an der Verteilung wirken auch auf diese Einträge.</span><?php endif; ?>
      </div>
    </form>
    <?php if ($g && !$c): ?><form method="post" id="gdel-<?= $g['id'] ?>" class="hidden" data-confirm="Gruppe „<?= h($g['name']) ?>“ löschen?"><?= csrf_field() ?><input type="hidden" name="action" value="group_delete"><input type="hidden" name="id" value="<?= $g['id'] ?>"></form><?php endif; ?>
  </section>
<?php   return ob_get_clean();
    };
?>
<p class="muted">Eine Gruppe verteilt die Stunden eines Eintrags gleichmäßig auf die angehakten Fachbereiche. Beim Erfassen wählst du statt eines Fachbereichs die Gruppe. Monat, Jahr und Stundennachweis rechnen die Anteile dann automatisch den Fachbereichen zu.</p>
<?php foreach (groups_all() as $g) echo $groupForm($g); ?>
<?= $groupForm(null) ?>

<?php elseif ($t === 'abwesenheit'):
    $acounts = [];
    foreach (db()->query('SELECT absence_id, COUNT(DISTINCT day) d, SUM(hours) h FROM entries WHERE absence_id IS NOT NULL GROUP BY absence_id') as $r) $acounts[$r['absence_id']] = $r;
?>
<section class="card">
  <p class="muted">Abwesenheiten zählen als ganzer Tag und werden mit dem hier eingestellten Wert berechnet. Den Wert kannst du bei jedem Eintrag noch ändern, z. B. für einen halben Tag. Abwesenheiten erscheinen in keinem Fachbereichs-Nachweis.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="abs_save">
    <table class="list areas">
      <thead><tr><th>Name</th><th>Stunden je Tag</th><th>Anzeigen</th><th class="num">Tage</th><th class="num">Std.</th><th></th></tr></thead>
      <tbody>
      <?php foreach (absence_types() as $x): $c = $acounts[$x['id']] ?? null; ?>
        <tr class="<?= $x['active'] ? '' : 'inactive' ?>">
          <td><input name="abs[<?= $x['id'] ?>][name]" value="<?= h($x['name']) ?>" required></td>
          <td><input name="abs[<?= $x['id'] ?>][hours]" value="<?= h(fmt_h($x['hours'], false) ?: '0') ?>" inputmode="decimal" class="w-year" required></td>
          <td><input type="checkbox" name="abs[<?= $x['id'] ?>][active]" value="1" <?= $x['active'] ? 'checked' : '' ?>></td>
          <td class="num"><?= $c ? (int)$c['d'] : '' ?></td>
          <td class="num"><?= $c ? fmt_h($c['h']) : '' ?></td>
          <td><?php if (!$c): ?><button class="btn small danger-ghost" form="adel-<?= $x['id'] ?>">Löschen</button><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted small">Stunden je Tag <b>0</b> = zählt nur als Tag, ohne Zeit (z. B. Urlaub, Krank, Karenz). „Anzeigen“ aus = der Knopf und die Auswahl beim Erfassen verschwinden; vorhandene Einträge bleiben.</p>
    <label class="check"><input type="checkbox" name="absences_visible" value="1" <?= setting('absences_visible') === '1' ? 'checked' : '' ?>> Abwesenheiten in Monat und Jahr standardmäßig einblenden</label>
    <button class="btn primary">Speichern</button>
  </form>
  <?php foreach (absence_types() as $x): ?>
    <form method="post" id="adel-<?= $x['id'] ?>" class="hidden" data-confirm="„<?= h($x['name']) ?>“ löschen?"><?= csrf_field() ?><input type="hidden" name="action" value="abs_delete"><input type="hidden" name="id" value="<?= $x['id'] ?>"></form>
  <?php endforeach; ?>
</section>
<section class="card">
  <h2>Neue Abwesenheitsart</h2>
  <form method="post" class="row end">
    <?= csrf_field() ?><input type="hidden" name="action" value="abs_add">
    <label class="grow">Name<input name="name" required placeholder="z. B. Fortbildung, Sonderurlaub"></label>
    <label>Stunden je Tag (0 = ohne Zeit)<input name="hours" value="0" inputmode="decimal"></label>
    <button class="btn primary">Anlegen</button>
  </form>
</section>

<?php elseif ($t === 'pdf'): $b = banner_path(); ?>
<section class="card">
  <h2>Banner für die Kopfzeile</h2>
  <p class="muted">PNG oder JPG, am besten im Querformat (z. B. 2000 × 300 Pixel). Es wird über die volle Breite oben auf jeder Seite gedruckt.</p>
  <?php if ($b): ?>
    <div class="banner-preview"><img src="?p=banner&amp;v=<?= h(setting('banner_file')) ?>" alt="Banner"></div>
  <?php else: ?>
    <p class="muted"><em>Noch kein Banner hochgeladen.</em></p>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data" class="row end">
    <?= csrf_field() ?><input type="hidden" name="action" value="banner_upload">
    <label class="grow">Bilddatei<input type="file" name="banner" accept="image/png,image/jpeg" required></label>
    <button class="btn primary"><?= $b ? 'Ersetzen' : 'Hochladen' ?></button>
  </form>
  <?php if ($b): ?>
    <form method="post" data-confirm="Banner entfernen?"><?= csrf_field() ?><input type="hidden" name="action" value="banner_delete"><button class="btn small danger-ghost">Banner entfernen</button></form>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Texte und Aufbau des Nachweises</h2>
  <form method="post" class="settings">
    <?= csrf_field() ?><input type="hidden" name="action" value="pdf">
    <label>Überschrift<input name="pdf_title" value="<?= h(setting('pdf_title')) ?>"></label>
    <label>Einleitungstext (optional, unter der Überschrift)<textarea name="pdf_intro" rows="2"><?= h(setting('pdf_intro')) ?></textarea></label>
    <label>Fußzeile (optional, z. B. Adresse)<input name="pdf_footer" value="<?= h(setting('pdf_footer')) ?>"></label>
    <h3>Unterschriftsfelder</h3>
    <label class="check"><input type="checkbox" name="pdf_signatures" value="1" <?= setting('pdf_signatures') === '1' ? 'checked' : '' ?>> Unterschriftsfelder am Ende drucken (Vorgabe, beim Erstellen änderbar)</label>
    <div class="row">
      <label class="grow">Text unter dem linken Feld<input name="pdf_sign_left" value="<?= h(setting('pdf_sign_left')) ?>" placeholder="leer = Feld weglassen"></label>
      <label class="grow">Text unter dem rechten Feld<input name="pdf_sign_right" value="<?= h(setting('pdf_sign_right')) ?>" placeholder="leer = Feld weglassen"></label>
    </div>
    <label>Höhe des Banners im PDF (mm)<input type="number" name="pdf_banner_height" min="10" max="80" value="<?= h(setting('pdf_banner_height')) ?>"></label>
    <label class="check"><input type="checkbox" name="pdf_month_totals" value="1" <?= setting('pdf_month_totals') === '1' ? 'checked' : '' ?>> Zwischensummen je Monat</label>
    <label class="check"><input type="checkbox" name="pdf_show_times" value="1" <?= setting('pdf_show_times') === '1' ? 'checked' : '' ?>> Uhrzeiten (von–bis) mit ausgeben</label>
    <label class="check"><input type="checkbox" name="pdf_show_notes" value="1" <?= setting('pdf_show_notes') === '1' ? 'checked' : '' ?>> Bemerkungen mit ausgeben</label>
    <div class="actions">
      <button class="btn primary">Speichern</button>
      <a class="btn ghost" href="?p=nachweis&amp;y=<?= date('Y') ?>&amp;probe=1">Probe-PDF ansehen</a>
    </div>
  </form>
</section>

<?php elseif ($t === 'benutzer'): ?>
<section class="card">
  <p class="muted">Jede Person sieht nur ihre eigenen Einträge. Verwalter/innen können Fachbereiche, Banner, Benutzer und Sicherung bearbeiten.</p>
  <table class="list">
    <thead><tr><th>Benutzer</th><th>Name</th><th>Verwalter</th><th>Aktiv</th><th>Letzte Anmeldung</th><th></th></tr></thead>
    <tbody>
    <?php foreach (users_list() as $x): ?>
      <tr>
        <td><strong><?= h($x['username']) ?></strong></td>
        <td colspan="3">
          <form method="post" class="row tight">
            <?= csrf_field() ?><input type="hidden" name="action" value="user_update"><input type="hidden" name="id" value="<?= $x['id'] ?>">
            <input name="fullname" value="<?= h($x['fullname']) ?>">
            <label class="check"><input type="checkbox" name="is_admin" value="1" <?= $x['is_admin'] ? 'checked' : '' ?>> Verw.</label>
            <label class="check"><input type="checkbox" name="active" value="1" <?= $x['active'] ? 'checked' : '' ?>> aktiv</label>
            <button class="btn small">Speichern</button>
          </form>
        </td>
        <td class="muted small"><?= h($x['last_login'] ?? '–') ?></td>
        <td>
          <form method="post" class="row tight">
            <?= csrf_field() ?><input type="hidden" name="action" value="user_pw"><input type="hidden" name="id" value="<?= $x['id'] ?>">
            <input type="password" name="password" placeholder="neues Passwort" autocomplete="new-password" minlength="10" required>
            <button class="btn small">Setzen</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<section class="card">
  <h2>Neuer Benutzer</h2>
  <form method="post" class="row end wrap">
    <?= csrf_field() ?><input type="hidden" name="action" value="user_add">
    <label>Benutzername<input name="username" required autocomplete="off"></label>
    <label class="grow">Vollständiger Name<input name="fullname" required></label>
    <label>Passwort<input type="password" name="password" minlength="10" required autocomplete="new-password"></label>
    <label class="check"><input type="checkbox" name="is_admin" value="1"> Verwalter</label>
    <button class="btn primary">Anlegen</button>
  </form>
</section>

<?php elseif ($t === 'sicherung'): ?>
<section class="card">
  <h2>Komplette Sicherung</h2>
  <p class="muted">Lädt die ganze Datenbank (alle Benutzer, Einträge, Einstellungen) als eine Datei herunter. Zum Wiederherstellen diese Datei als <code>taetigkeiten.sqlite</code> in den Ordner <code>data</code> legen.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="backup"><button class="btn primary">Sicherung herunterladen</button></form>
</section>
<section class="card">
  <h2>Export als Tabelle (CSV, für Excel)</h2>
  <div class="row">
    <?php for ($y = (int)date('Y'); $y >= (int)date('Y') - 2; $y--): ?>
      <a class="btn ghost" href="?p=export&amp;y=<?= $y ?>">Meine Einträge <?= $y ?></a>
    <?php endfor; ?>
    <a class="btn ghost" href="?p=export">Alle meine Einträge</a>
  </div>
</section>
<section class="card">
  <h2>Daten importieren</h2>
  <p class="muted">Importiert eine <code>import.json</code> (z. B. aus einer umgewandelten Excel-Liste) in dein Konto. Bereits vorhandene gleiche Einträge werden übersprungen.</p>
  <form method="post" enctype="multipart/form-data" class="row end">
    <?= csrf_field() ?><input type="hidden" name="action" value="import">
    <label class="grow">Datei<input type="file" name="file" accept=".json,application/json" required></label>
    <button class="btn">Importieren</button>
  </form>
</section>

<?php else: ?>
<section class="card">
  <h2>Mein Name</h2>
  <form method="post" class="row end">
    <?= csrf_field() ?><input type="hidden" name="action" value="my_account">
    <label class="grow">Vollständiger Name (erscheint im PDF)<input name="fullname" value="<?= h($u['fullname']) ?>"></label>
    <button class="btn primary">Speichern</button>
  </form>
</section>
<section class="card">
  <h2>Passwort ändern</h2>
  <form method="post" class="settings">
    <?= csrf_field() ?><input type="hidden" name="action" value="my_pw">
    <input type="hidden" name="username" value="<?= h($u['username']) ?>" autocomplete="username">
    <label>Aktuelles Passwort<input type="password" name="current" required autocomplete="current-password"></label>
    <label>Neues Passwort (mind. 10 Zeichen)<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <label>Neues Passwort wiederholen<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
    <button class="btn primary">Passwort ändern</button>
  </form>
</section>
<?php endif;
page_foot();
