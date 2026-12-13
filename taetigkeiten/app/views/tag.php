<?php
defined('APP') or exit;
$u = current_user();
$uid = (int)$u['id'];

$day = (string)($_POST['day'] ?? $_GET['d'] ?? date('Y-m-d'));
if (!valid_day($day)) $day = date('Y-m-d');

function own_entry(int $id, int $uid): ?array {
    $st = db()->prepare('SELECT * FROM entries WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    return $st->fetch() ?: null;
}

$errors = [];
$form = ['id' => '', 'text' => '', 'hours' => '', 'target' => setting('default_area') ? 'a:' . setting('default_area') : '', 't_from' => '', 't_to' => '', 'note' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'delete') {
        $e = own_entry((int)$_POST['id'], $uid);
        if ($e) {
            db()->prepare('DELETE FROM entries WHERE id = ?')->execute([$e['id']]);
            flash('Eintrag gelöscht.');
        }
        redirect('?p=tag&d=' . $day);
    }
    if ($action === 'absence') {
        $t = absence_types()[(int)($_POST['absence_id'] ?? 0)] ?? null;
        if ($t) {
            $st = db()->prepare('SELECT COUNT(*) FROM entries WHERE user_id = ? AND day = ? AND absence_id = ?');
            $st->execute([$uid, $day, $t['id']]);
            if ($st->fetchColumn()) flash("„{$t['name']}“ ist für diesen Tag schon eingetragen.", 'err');
            else {
                db()->prepare('INSERT INTO entries(user_id, day, text, hours, absence_id) VALUES(?, ?, ?, ?, ?)')
                    ->execute([$uid, $day, $t['name'], $t['hours'], $t['id']]);
                flash("{$t['name']} eingetragen (" . abs_hours_label($t['hours']) . ').');
            }
        }
        redirect('?p=tag&d=' . $day);
    }
    if ($action === 'save') {
        $form = [
            'id' => (string)($_POST['id'] ?? ''),
            'text' => trim((string)($_POST['text'] ?? '')),
            'hours' => trim((string)($_POST['hours'] ?? '')),
            'target' => (string)($_POST['target'] ?? ''),
            't_from' => trim((string)($_POST['t_from'] ?? '')),
            't_to' => trim((string)($_POST['t_to'] ?? '')),
            'note' => trim((string)($_POST['note'] ?? '')),
        ];
        $absence = null;
        if (preg_match('/^x:(\d+)$/', $form['target'], $mm)) {
            $absence = absence_types()[(int)$mm[1]] ?? null;
            if (!$absence) $errors[] = 'Unbekannte Abwesenheitsart.';
            elseif ($form['text'] === '') $form['text'] = $absence['name'];
            if ($absence && $form['hours'] === '' && $form['t_from'] === '') $form['hours'] = fmt_h($absence['hours'], false);
        }
        if ($form['text'] === '') $errors[] = 'Bitte eine Tätigkeit eintragen.';
        if (mb_strlen($form['text']) > 500) $errors[] = 'Die Tätigkeit ist zu lang (max. 500 Zeichen).';
        foreach (['t_from' => 'Von', 't_to' => 'Bis'] as $k => $l) {
            if ($form[$k] !== '' && !valid_time($form[$k])) $errors[] = "$l-Zeit bitte als HH:MM angeben.";
        }
        $hours = parse_hours($form['hours']);
        if ($form['hours'] !== '' && $hours === null) $errors[] = 'Stunden bitte als Zahl angeben, z. B. 1,5 oder 1:30.';
        if ($hours === null && $form['t_from'] !== '' && $form['t_to'] !== '' && !$errors) {
            [$h1, $m1] = array_map('intval', explode(':', $form['t_from']));
            [$h2, $m2] = array_map('intval', explode(':', $form['t_to']));
            $mins = ($h2 * 60 + $m2) - ($h1 * 60 + $m1);
            if ($mins > 0) $hours = round($mins / 60, 2);
        }
        $area = null; $group = null;
        if (preg_match('/^a:(\d+)$/', $form['target'], $mm)) $area = (int)$mm[1];
        elseif (preg_match('/^g:(\d+)$/', $form['target'], $mm)) $group = (int)$mm[1];
        if ($area !== null && !isset(area_map()[$area])) $errors[] = 'Unbekannter Fachbereich.';
        if ($group !== null && empty(groups_all()[$group]['members'])) $errors[] = 'Diese Gruppe hat keine Fachbereiche.';
        if (!$errors) {
            if ($form['id'] !== '') {
                $e = own_entry((int)$form['id'], $uid);
                if (!$e) redirect('?p=tag&d=' . $day);
                db()->prepare("UPDATE entries SET day=?, text=?, hours=?, area_id=?, group_id=?, absence_id=?, t_from=?, t_to=?, note=?, updated_at=datetime('now','localtime') WHERE id=?")
                    ->execute([$day, $form['text'], $hours, $area, $group, $absence['id'] ?? null, $form['t_from'] ?: null, $form['t_to'] ?: null, $form['note'], $e['id']]);
                flash('Eintrag geändert.');
            } else {
                db()->prepare('INSERT INTO entries(user_id, day, text, hours, area_id, group_id, absence_id, t_from, t_to, note) VALUES(?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$uid, $day, $form['text'], $hours, $area, $group, $absence['id'] ?? null, $form['t_from'] ?: null, $form['t_to'] ?: null, $form['note']]);
                flash('Eintrag gespeichert.');
            }
            if ($form['target'] !== '' && !$absence) $_SESSION['last_target'] = $form['target'];
            redirect('?p=tag&d=' . $day);
        }
    }
}

if (isset($_GET['edit']) && !$errors) {
    $e = own_entry((int)$_GET['edit'], $uid);
    if ($e) {
        $day = $e['day'];
        $form = ['id' => $e['id'], 'text' => $e['text'], 'hours' => fmt_h($e['hours'], false), 'target' => $e['absence_id'] ? 'x:' . $e['absence_id'] : ($e['group_id'] ? 'g:' . $e['group_id'] : ($e['area_id'] ? 'a:' . $e['area_id'] : '')),
                 't_from' => (string)$e['t_from'], 't_to' => (string)$e['t_to'], 'note' => $e['note']];
    }
} elseif ($form['id'] === '' && !$errors && !empty($_SESSION['last_target']) && !setting('default_area')) {
    $form['target'] = (string)$_SESSION['last_target'];
}

$st = db()->prepare('SELECT * FROM entries WHERE user_id = ? AND day = ? ORDER BY COALESCE(t_from, \'99\'), id');
$st->execute([$uid, $day]);
$entries = $st->fetchAll();
$dayTotal = array_sum(array_map(fn($e) => (float)$e['hours'], $entries));

// Wochenleiste
$ts = strtotime($day);
$monday = strtotime('monday this week', $ts);
$weekDays = [];
for ($i = 0; $i < 7; $i++) $weekDays[] = date('Y-m-d', strtotime("+$i day", $monday));
$st = db()->prepare('SELECT e.day, SUM(e.hours) h, COUNT(*) n, GROUP_CONCAT(t.name, \', \') abs FROM entries e LEFT JOIN absence_types t ON t.id = e.absence_id WHERE e.user_id = ? AND e.day BETWEEN ? AND ? GROUP BY e.day');
$st->execute([$uid, $weekDays[0], $weekDays[6]]);
$weekSums = [];
foreach ($st as $r) $weekSums[$r['day']] = $r;
$weekTotal = array_sum(array_map(fn($r) => (float)$r['h'], $weekSums));

// Offene (unvollständige) Einträge
$st = db()->prepare('SELECT COUNT(*) FROM entries WHERE user_id = ? AND ' . INCOMPLETE_SQL);
$st->execute([$uid]);
$incomplete = (int)$st->fetchColumn();

$prev = date('Y-m-d', strtotime('-1 day', $ts));
$next = date('Y-m-d', strtotime('+1 day', $ts));
$step = (float)setting('hour_step') ?: 0.25;
$showTimes = setting('show_times') === '1';
$amap = area_map();
$groupsAll = groups_all();
$absTypes = absence_types();

page_head(fmt_day($day), 'tag');
?>
<div class="daynav">
  <a class="btn icon" href="?p=tag&d=<?= $prev ?>" title="Vortag">‹</a>
  <form method="get" class="inline datepick">
    <input type="hidden" name="p" value="tag">
    <input type="date" name="d" value="<?= h($day) ?>" data-autosubmit>
  </form>
  <a class="btn icon" href="?p=tag&d=<?= $next ?>" title="Nächster Tag">›</a>
  <?php if ($day !== date('Y-m-d')): ?><a class="btn ghost" href="?p=tag">Heute</a><?php endif; ?>
  <h1 class="dayname"><?= h(fmt_day($day, true)) ?></h1>
</div>

<div class="week">
  <?php foreach ($weekDays as $wd): $s = $weekSums[$wd] ?? null; $w = (int)date('w', strtotime($wd)); ?>
    <a href="?p=tag&d=<?= $wd ?>" class="wd <?= $wd === $day ? 'on' : '' ?> <?= $w === 0 || $w === 6 ? 'we' : '' ?> <?= $wd === date('Y-m-d') ? 'today' : '' ?>">
      <span class="wd-name"><?= WOCHENTAGE[$w] ?> <?= date('d.', strtotime($wd)) ?></span>
      <span class="wd-h"><?= $s ? fmt_h($s['h']) . ' h' : '·' ?></span>
      <?php if (!empty($s['abs'])): ?><span class="wd-abs"><?= h($s['abs']) ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
  <div class="wd total"><span class="wd-name">KW <?= (int)date('W', $ts) ?></span><span class="wd-h"><?= fmt_h($weekTotal) ?> h</span></div>
</div>

<?php if ($incomplete): ?>
  <div class="flash warn"><?= $incomplete ?> Eintrag/Einträge ohne Stunden oder Fachbereich. <a href="?p=monat&offen=1">Anzeigen</a></div>
<?php endif; ?>

<div class="grid2">
  <section class="card">
    <h2><?= $form['id'] ? 'Eintrag bearbeiten' : 'Neue Tätigkeit' ?></h2>
    <?php foreach ($errors as $e): ?><div class="flash err"><?= h($e) ?></div><?php endforeach; ?>
    <form method="post" action="?p=tag&d=<?= h($day) ?>" class="entry-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= h($form['id']) ?>">
      <?php if ($form['id']): ?>
        <label>Datum<input type="date" name="day" value="<?= h($day) ?>" required></label>
      <?php else: ?>
        <input type="hidden" name="day" value="<?= h($day) ?>">
      <?php endif; ?>
      <label>Tätigkeit
        <input name="text" id="text" list="texts" value="<?= h($form['text']) ?>" required maxlength="500" autocomplete="off" <?= $form['id'] ? '' : 'autofocus' ?>>
      </label>
      <datalist id="texts"><?php foreach (recent_texts($uid) as $t): ?><option value="<?= h($t) ?>"><?php endforeach; ?></datalist>
      <div class="row">
        <label class="grow">Fachbereich / Gruppe / Abwesenheit <?= target_select('target', $form['target']) ?></label>
        <label class="hours">Stunden
          <input name="hours" id="hours" inputmode="decimal" value="<?= h($form['hours']) ?>" placeholder="z. B. 1,5" data-step="<?= h((string)$step) ?>">
        </label>
      </div>
      <div class="quick" data-quick-hours>
        <?php foreach (quick_hours() as $q): ?><button type="button" class="chip" data-h="<?= $q ?>"><?= fmt_h($q) ?> h</button><?php endforeach; ?>
      </div>
      <?php $activeAbs = absence_types(true); if ($activeAbs && !$form['id']): ?>
      <div class="abs-buttons">
        <span class="muted small">Ganzer Tag:</span>
        <?php foreach ($activeAbs as $t): ?>
          <button type="button" class="btn small abs" data-abs-target="x:<?= $t['id'] ?>" data-abs-name="<?= h($t['name']) ?>" data-abs-hours="<?= h(fmt_h($t['hours'], false) ?: '0') ?>"><?= h($t['name']) ?></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if ($showTimes): ?>
      <details <?= $form['t_from'] || $form['t_to'] ? 'open' : '' ?>>
        <summary>Uhrzeit von–bis (optional, berechnet die Stunden)</summary>
        <div class="row">
          <label>Von<input type="time" name="t_from" id="t_from" value="<?= h($form['t_from']) ?>"></label>
          <label>Bis<input type="time" name="t_to" id="t_to" value="<?= h($form['t_to']) ?>"></label>
        </div>
      </details>
      <?php endif; ?>
      <label>Bemerkung (optional)<input name="note" value="<?= h($form['note']) ?>" maxlength="500"></label>
      <div class="actions">
        <button class="btn primary"><?= $form['id'] ? 'Änderung speichern' : 'Speichern' ?></button>
        <?php if ($form['id']): ?><a class="btn ghost" href="?p=tag&d=<?= h($day) ?>">Abbrechen</a><?php endif; ?>
      </div>
    </form>
  </section>

  <section class="card">
    <h2>Einträge am <?= h(date('d.m.', $ts)) ?> <span class="pill"><?= fmt_h($dayTotal) ?> h</span></h2>
    <?php if (!$entries): ?>
      <p class="muted">Noch nichts eingetragen.</p>
    <?php else: ?>
      <ul class="entries">
      <?php foreach ($entries as $e): $a = $amap[$e['area_id']] ?? null; $g = $e['group_id'] ? ($groupsAll[$e['group_id']] ?? null) : null; $x = $e['absence_id'] ? ($absTypes[$e['absence_id']] ?? null) : null; ?>
        <li class="<?= $e['hours'] === null || (!$a && !$g && !$x) ? 'incomplete' : '' ?> <?= $x ? 'absence' : '' ?> <?= (string)$e['id'] === (string)$form['id'] ? 'editing' : '' ?>">
          <div class="e-main">
            <strong><?= h($e['text']) ?></strong>
            <span class="e-meta">
              <?php if ($x): ?><span class="tag absence">Abwesenheit · <?= fmt_h(absence_days($e['hours'] === null ? null : (float)$e['hours'], (float)$x['hours'])) ?> Tag</span>
              <?php elseif ($g): ?><span class="tag group">◆ <?= h($g['name']) ?></span>
              <?php elseif ($a): ?><span class="tag"><?= h(area_label($a)) ?></span><?php else: ?><span class="tag missing">kein Fachbereich</span><?php endif; ?>
              <?php if ($e['t_from']): ?><span class="muted"><?= h($e['t_from']) ?>–<?= h($e['t_to']) ?></span><?php endif; ?>
              <?php if ($e['note'] !== ''): ?><span class="muted">· <?= h($e['note']) ?></span><?php endif; ?>
            </span>
            <?php if ($g): ?><div class="split"><?php foreach (split_hours($e['hours'] === null ? null : (float)$e['hours'], $g['members']) as $aid => $sh): ?><span><?= h($amap[$aid]['name'] ?? '?') ?> <b><?= fmt_h($sh) ?></b></span><?php endforeach; ?></div><?php endif; ?>
          </div>
          <div class="e-h"><?= $e['hours'] === null ? '<span class="tag missing">? h</span>' : ($x && (float)$e['hours'] == 0 ? '<span class="muted small">ohne Zeit</span>' : fmt_h($e['hours']) . ' h') ?></div>
          <div class="e-act">
            <a class="btn small ghost" href="?p=tag&edit=<?= $e['id'] ?>">Ändern</a>
            <form method="post" action="?p=tag&d=<?= h($day) ?>" class="inline" data-confirm="Eintrag wirklich löschen?">
              <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $e['id'] ?>">
              <button class="btn small danger-ghost">Löschen</button>
            </form>
          </div>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>
<?php page_foot();
