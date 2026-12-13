<?php
defined('APP') or exit;
require_once __DIR__ . '/../lib/pdf.php';
$u = current_user();

$y = (int)($_REQUEST['y'] ?? date('Y'));
if ($y < 2000 || $y > 2100) $y = (int)date('Y');
$mode = ($_REQUEST['range'] ?? 'year') === 'custom' ? 'custom' : 'year';
$from = (string)($_REQUEST['from'] ?? "$y-01-01");
$to = (string)($_REQUEST['to'] ?? "$y-12-31");
if ($mode === 'year' || !valid_day($from) || !valid_day($to)) { $from = "$y-01-01"; $to = "$y-12-31"; if ($mode === 'custom') $mode = 'year'; }
if ($from > $to) [$from, $to] = [$to, $from];

$uid = (int)$u['id'];
if ($u['is_admin'] && !empty($_REQUEST['user'])) $uid = (int)$_REQUEST['user'];
$st = db()->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$uid]);
$person = $st->fetch() ?: $u;
$uid = (int)$person['id'];

$period = $mode === 'year' ? "01.01.$y – 31.12.$y" : date('d.m.Y', strtotime($from)) . ' – ' . date('d.m.Y', strtotime($to));
$personName = $person['fullname'] ?: $person['username'];

// ---- Probe-PDF
if (!empty($_GET['probe'])) {
    $rows = [];
    $samples = ['Beispiel: Notebook eingerichtet', 'Beispiel: Besprechung mit dem Team', 'Beispiel: Reparatur und Wartung', 'Beispiel: Vorbereitung Veranstaltung mit längerem Text, damit man sieht, wie ein Zeilenumbruch in der Tabelle aussieht'];
    for ($i = 0; $i < 14; $i++) {
        $rows[] = ['day' => date('Y-m-d', strtotime("$y-01-05 +" . ($i * 9) . ' day')), 'text' => $samples[$i % 4], 'hours' => [1, 2.5, 0.75, 4][$i % 4],
                   'area_id' => null, 't_from' => '08:00', 't_to' => '10:00', 'note' => 'Beispiel-Bemerkung'];
    }
    $pdf = build_nachweis([['title' => 'Beispiel-Fachbereich', 'subtitle' => '', 'rows' => $rows]], ['person' => $personName, 'period' => "01.01.$y – 31.12.$y", 'signatures' => setting('pdf_signatures') === '1']);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="probe-nachweis.pdf"');
    echo $pdf; exit;
}

// ---- Stunden je Fachbereich im Zeitraum (Gruppen-Einträge anteilig)
$st = db()->prepare("SELECT * FROM entries WHERE user_id = ? AND day BETWEEN ? AND ? ORDER BY day, COALESCE(t_from, '99'), id");
$st->execute([$uid, $from, $to]);
$allRows = array_values(array_filter(expand_entries($st->fetchAll()), fn($r) => empty($r['absence_id'])));
$stats = [];
foreach ($allRows as $r) {
    $k = (int)($r['area_id'] ?? 0);
    $stats[$k] ??= ['n' => 0, 'h' => 0.0, 'nohours' => 0, 'shares' => 0];
    $stats[$k]['n']++;
    $stats[$k]['h'] += (float)$r['hours'];
    if ($r['hours'] === null) $stats[$k]['nohours']++;
    if (!empty($r['group_name'])) $stats[$k]['shares']++;
}
$amap = area_map();

// ---- PDF erzeugen
$err = '';
if (!empty($_REQUEST['pdf'])) {
    $sel = array_values(array_filter(array_map('intval', (array)($_REQUEST['areas'] ?? [])), fn($id) => isset($amap[$id])));
    $withEmpty = !empty($_REQUEST['with_empty']);
    $combined = ($_REQUEST['layout'] ?? 'sep') === 'combined';
    if (!$sel) $err = 'Bitte mindestens einen Fachbereich auswählen.';
    else {
        $fetch = function (array $ids) use ($allRows, $withEmpty) {
            return array_values(array_filter($allRows, fn($r) => in_array((int)$r['area_id'], $ids, true) && ($withEmpty || $r['hours'] !== null)));
        };
        $sections = [];
        if ($combined || count($sel) === 1) {
            $names = array_map(fn($id) => $amap[$id]['name'], $sel);
            $sections[] = ['title' => count($sel) === 1 ? $names[0] : '', 'subtitle' => implode(', ', $names), 'rows' => $fetch($sel)];
        } else {
            foreach ($sel as $id) $sections[] = ['title' => $amap[$id]['name'], 'subtitle' => '', 'rows' => $fetch([$id])];
        }
        $pdf = build_nachweis($sections, ['person' => $personName, 'period' => $period, 'combined' => $combined && count($sel) > 1, 'signatures' => !empty($_REQUEST['signatures'])]);
        $slug = count($sel) === 1 ? preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $amap[$sel[0]]['name'])) : 'Fachbereiche';
        $fname = 'Stundennachweis-' . trim($slug, '-') . '-' . ($mode === 'year' ? $y : $from . '_' . $to) . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (!empty($_REQUEST['download']) ? 'attachment' : 'inline') . '; filename="' . $fname . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf; exit;
    }
}

page_head('Stundennachweis', 'nachweis');
?>
<h1>Stundennachweis als PDF</h1>
<?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
<?php if (!banner_path() && $u['is_admin']): ?>
  <div class="flash info">Noch kein Banner für die Kopfzeile hinterlegt. <a href="?p=einstellungen&amp;t=pdf">Banner hochladen</a></div>
<?php endif; ?>

<form method="get" class="card" id="nachweis-form">
  <input type="hidden" name="p" value="nachweis">
  <h2>1. Zeitraum<?= $u['is_admin'] ? ' und Person' : '' ?></h2>
  <div class="row wrap end">
    <label class="check"><input type="radio" name="range" value="year" <?= $mode === 'year' ? 'checked' : '' ?> data-autosubmit> Ganzes Jahr</label>
    <label>Jahr<input type="number" name="y" value="<?= $y ?>" min="2000" max="2100" class="w-year" data-autosubmit></label>
    <label class="check"><input type="radio" name="range" value="custom" <?= $mode === 'custom' ? 'checked' : '' ?>> Eigener Zeitraum</label>
    <label>von<input type="date" name="from" value="<?= h($from) ?>"></label>
    <label>bis<input type="date" name="to" value="<?= h($to) ?>"></label>
    <?php if ($u['is_admin'] && count(users_list()) > 1): ?>
      <label>Person
        <select name="user" data-autosubmit>
          <?php foreach (users_list() as $x): ?><option value="<?= $x['id'] ?>" <?= $x['id'] == $uid ? 'selected' : '' ?>><?= h($x['fullname'] ?: $x['username']) ?></option><?php endforeach; ?>
        </select>
      </label>
    <?php endif; ?>
    <button class="btn" name="refresh" value="1">Aktualisieren</button>
  </div>

  <h2>2. Fachbereiche <span class="muted small">Stunden im Zeitraum <?= h($period) ?></span></h2>
  <div class="row tight">
    <button type="button" class="btn small ghost" data-check-all="areas[]">alle mit Stunden</button>
    <button type="button" class="btn small ghost" data-check-none="areas[]">keine</button>
  </div>
  <div class="area-picks">
    <?php foreach (areas() as $a): $s = $stats[$a['id']] ?? null; if (!$s && !$a['active']) continue; ?>
      <label class="pick <?= $s ? '' : 'empty' ?>">
        <input type="checkbox" name="areas[]" value="<?= $a['id'] ?>" data-has="<?= $s ? 1 : 0 ?>" <?= in_array($a['id'], (array)($_REQUEST['areas'] ?? [])) ? 'checked' : '' ?>>
        <span class="pick-name"><?= h(area_label($a)) ?></span>
        <span class="pick-h"><?= $s ? fmt_h($s['h'], false) . ' h' : '–' ?></span>
        <?php if ($s && $s['shares']): ?><span class="pick-warn group" title="davon aus Gruppen verteilt"><?= (int)$s['shares'] ?> aus Gruppen</span><?php endif; ?>
        <?php if ($s && $s['nohours']): ?><span class="pick-warn" title="Einträge ohne Stunden"><?= (int)$s['nohours'] ?> ohne Std.</span><?php endif; ?>
      </label>
    <?php endforeach; ?>
  </div>
  <?php if (!empty($stats[0])): ?>
    <p class="flash warn"><?= (int)$stats[0]['n'] ?> Einträge in diesem Zeitraum haben keinen Fachbereich und erscheinen in keinem Nachweis. <a href="?p=monat&amp;offen=1">Nachtragen</a></p>
  <?php endif; ?>

  <h2>3. Aufbau</h2>
  <div class="row wrap">
    <label class="check"><input type="radio" name="layout" value="sep" <?= ($_REQUEST['layout'] ?? 'sep') !== 'combined' ? 'checked' : '' ?>> Je Fachbereich ein eigener Nachweis (neue Seite)</label>
    <label class="check"><input type="radio" name="layout" value="combined" <?= ($_REQUEST['layout'] ?? '') === 'combined' ? 'checked' : '' ?>> Alle gewählten in einer Liste</label>
    <label class="check"><input type="checkbox" name="signatures" value="1" <?= (isset($_REQUEST['refresh']) || isset($_REQUEST['pdf'])) ? (!empty($_REQUEST['signatures']) ? 'checked' : '') : (setting('pdf_signatures') === '1' ? 'checked' : '') ?>> Unterschriftsfelder drucken</label>
    <label class="check"><input type="checkbox" name="with_empty" value="1" <?= !empty($_REQUEST['with_empty']) ? 'checked' : '' ?>> Einträge ohne Stunden mitdrucken</label>
  </div>
  <p class="muted small">Überschrift, Unterschriftszeilen, Banner und Zwischensummen stellst du unter <a href="?p=einstellungen&amp;t=<?= $u['is_admin'] ? 'pdf' : 'konto' ?>">Einstellungen</a> ein.</p>
  <div class="actions">
    <button class="btn primary" name="pdf" value="1" formtarget="_blank">PDF ansehen</button>
    <button class="btn" name="pdf" value="1" data-download>PDF herunterladen</button>
  </div>
</form>
<?php page_foot();
