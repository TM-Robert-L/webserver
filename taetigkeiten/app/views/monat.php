<?php
defined('APP') or exit;
$u = current_user();
$uid = (int)$u['id'];
$offen = !empty($_GET['offen']);
$m = (string)($_GET['m'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) $m = date('Y-m');
$areaF = (string)($_GET['area'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));

$where = ['e.user_id = ?'];
$args = [$uid];
if ($offen) {
    $where[] = str_replace(['hours', 'area_id', 'group_id'], ['e.hours', 'e.area_id', 'e.group_id'], INCOMPLETE_SQL);
} else {
    $where[] = 'e.day BETWEEN ? AND ?';
    $args[] = "$m-01";
    $args[] = date('Y-m-t', strtotime("$m-01"));
}
if ($q !== '') { $where[] = '(e.text LIKE ? OR e.note LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }

$st = db()->prepare('SELECT e.* FROM entries e WHERE ' . implode(' AND ', $where) . ' ORDER BY e.day, COALESCE(e.t_from, \'99\'), e.id');
$st->execute($args);
$raw = $st->fetchAll();
$showAbs = show_absences();
if (!$showAbs) $raw = array_values(array_filter($raw, fn($e) => !$e['absence_id']));
$expanded = expand_entries($raw);
$absTypes = absence_types();

// Mit Fachbereichs-Filter: Anteile zeigen; ohne Filter: Einträge wie erfasst
if ($areaF === 'none') $rows = array_values(array_filter($raw, fn($e) => !$e['area_id'] && !$e['group_id'] && !$e['absence_id']));
elseif ($areaF !== '') $rows = array_values(array_filter($expanded, fn($e) => (string)$e['area_id'] === $areaF));
else $rows = $raw;

$byDay = [];
$total = 0.0;
foreach ($rows as $r) {
    $byDay[$r['day']][] = $r;
    $total += (float)$r['hours'];
}
$byArea = [];
$byAbs = [];
foreach ($expanded as $r) {
    if ($r['absence_id']) {
        $byAbs[$r['absence_id']]['days'] = ($byAbs[$r['absence_id']]['days'] ?? 0) + absence_days($r['hours'] === null ? null : (float)$r['hours'], (float)($absTypes[$r['absence_id']]['hours'] ?? 7.9));
        $byAbs[$r['absence_id']]['h'] = ($byAbs[$r['absence_id']]['h'] ?? 0) + (float)$r['hours'];
        continue;
    }
    $k = $r['area_id'] ?? 0;
    $byArea[$k] = ($byArea[$k] ?? 0) + (float)$r['hours'];
}
$groupsAll = groups_all();
arsort($byArea);
$amap = area_map();
$ts = strtotime("$m-01");
$prev = date('Y-m', strtotime('-1 month', $ts));
$next = date('Y-m', strtotime('+1 month', $ts));
$title = $offen ? 'Unvollständige Einträge' : MONATE[(int)date('n', $ts)] . ' ' . date('Y', $ts);
$qs = fn(array $over) => '?' . http_build_query(array_merge(['p' => 'monat', 'm' => $m, 'area' => $areaF, 'q' => $q], $over));

page_head($title, 'monat');
?>
<div class="daynav">
  <?php if (!$offen): ?>
    <a class="btn icon" href="<?= h($qs(['m' => $prev])) ?>" title="Vormonat">‹</a>
    <form method="get" class="inline datepick">
      <input type="hidden" name="p" value="monat"><input type="hidden" name="area" value="<?= h($areaF) ?>">
      <input type="month" name="m" value="<?= h($m) ?>" data-autosubmit>
    </form>
    <a class="btn icon" href="<?= h($qs(['m' => $next])) ?>" title="Nächster Monat">›</a>
  <?php else: ?>
    <a class="btn ghost" href="?p=monat">‹ Zurück zur Monatsansicht</a>
  <?php endif; ?>
  <h1 class="dayname"><?= h($title) ?></h1>
</div>

<form method="get" class="filters card">
  <input type="hidden" name="p" value="monat">
  <?php if ($offen): ?><input type="hidden" name="offen" value="1"><?php else: ?><input type="hidden" name="m" value="<?= h($m) ?>"><?php endif; ?>
  <label>Fachbereich
    <select name="area" data-autosubmit>
      <option value="">Alle</option>
      <option value="none" <?= $areaF === 'none' ? 'selected' : '' ?>>– ohne Fachbereich –</option>
      <?php foreach (areas() as $a): ?>
        <option value="<?= $a['id'] ?>" <?= (string)$a['id'] === $areaF ? 'selected' : '' ?>><?= h(area_label($a)) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="grow">Suche<input name="q" value="<?= h($q) ?>" placeholder="Text in Tätigkeit oder Bemerkung"></label>
  <button class="btn">Filtern</button>
  <a class="btn ghost abs-toggle" href="<?= h($qs(['abw' => $showAbs ? '0' : '1']) . ($offen ? '&offen=1' : '')) ?>"><?= $showAbs ? 'Abwesenheiten ausblenden' : 'Abwesenheiten einblenden' ?></a>
  <a class="btn ghost" href="<?= h('?' . http_build_query(['p' => 'export', 'm' => $offen ? '' : $m, 'area' => $areaF, 'q' => $q, 'offen' => $offen ? 1 : ''])) ?>">CSV</a>
</form>

<div class="grid2 wide-left">
  <section class="card">
    <?php if (!$rows): ?>
      <p class="muted">Keine Einträge gefunden.</p>
    <?php else: ?>
    <table class="list">
      <thead><tr><th>Datum</th><th>Tätigkeit</th><th>Fachbereich</th><th class="num">Std.</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($byDay as $d => $list): $first = true; $sum = array_sum(array_map(fn($e) => (float)$e['hours'], $list)); ?>
        <?php foreach ($list as $e): $a = $amap[$e['area_id']] ?? null; $g = (!empty($e['group_id']) && empty($e['group_name'])) ? ($groupsAll[$e['group_id']] ?? null) : null; $x = $e['absence_id'] ? ($absTypes[$e['absence_id']] ?? null) : null; ?>
          <tr class="<?= $first ? 'daystart' : '' ?> <?= $e['hours'] === null || (!$a && !$g && !$x) ? 'incomplete' : '' ?> <?= $x ? 'absence' : '' ?>">
            <td class="nowrap"><?php if ($first): ?><a href="?p=tag&d=<?= $d ?>"><?= h(fmt_day($d)) ?></a><?php endif; ?></td>
            <td><?= h($e['text']) ?><?php if ($e['note'] !== ''): ?><div class="muted small"><?= h($e['note']) ?></div><?php endif; ?></td>
            <td><?php if ($x): ?><span class="tag absence"><?= h($x['name']) ?> · <?= fmt_h(absence_days($e['hours'] === null ? null : (float)$e['hours'], (float)$x['hours'])) ?> Tag</span><?php elseif ($g): ?><span class="tag group">◆ <?= h($g['name']) ?></span><?php elseif ($a): ?><span class="tag"><?= h(area_label($a)) ?></span><?php if (!empty($e['group_name'])): ?><span class="share-note">Anteil aus ◆ <?= h($e['group_name']) ?> (<?= fmt_h($e['total_hours']) ?> h ges.)</span><?php endif; ?><?php else: ?><span class="tag missing">fehlt</span><?php endif; ?></td>
            <td class="num"><?= $e['hours'] === null ? '<span class="tag missing">?</span>' : fmt_h($e['hours']) ?></td>
            <td class="nowrap"><a class="btn small ghost" href="?p=tag&amp;edit=<?= $e['id'] ?>">Ändern</a></td>
          </tr>
        <?php $first = false; endforeach; ?>
        <?php if (count($list) > 1): ?>
          <tr class="daysum"><td></td><td colspan="2">Summe <?= h(date('d.m.', strtotime($d))) ?></td><td class="num"><?= fmt_h($sum) ?></td><td></td></tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><td></td><td colspan="2"><strong>Gesamt (<?= count($rows) ?> <?= $areaF !== '' && $areaF !== 'none' ? 'Einträge/Anteile' : 'Einträge' ?>)</strong></td><td class="num"><strong><?= fmt_h($total) ?></strong></td><td></td></tr></tfoot>
    </table>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Stunden nach Fachbereich</h2>
    <?php if (!$byArea): ?><p class="muted">–</p><?php else: ?>
    <table class="list compact">
      <?php foreach ($byArea as $aid => $hrs): $a = $amap[$aid] ?? null; ?>
        <tr>
          <td><a href="<?= h($qs(['area' => $aid ?: 'none'])) ?>"><?= $a ? h(area_label($a)) : '<em>ohne Fachbereich</em>' ?></a></td>
          <td class="num"><?= fmt_h($hrs) ?> h</td>
        </tr>
      <?php endforeach; ?>
      <tr class="sum"><td>Gesamt Fachbereiche</td><td class="num"><?= fmt_h(array_sum($byArea)) ?> h</td></tr>
    </table>
    <?php endif; ?>
    <?php if ($showAbs && $byAbs): $absH = 0; ?>
      <h2 class="mt">Abwesenheiten</h2>
      <table class="list compact">
        <?php foreach ($byAbs as $tid => $v): $absH += $v['h']; ?>
          <tr><td><span class="tag absence"><?= h($absTypes[$tid]['name'] ?? '?') ?></span></td><td class="num"><?= fmt_h($v['days']) ?> <?= $v['days'] <= 1 ? 'Tag' : 'Tage' ?></td><td class="num"><?= $v['h'] > 0 ? fmt_h($v['h']) . ' h' : '<span class="muted">ohne Zeit</span>' ?></td></tr>
        <?php endforeach; ?>
        <tr class="sum"><td>Gesamt inkl. Abwesenheit</td><td></td><td class="num"><?= fmt_h(array_sum($byArea) + $absH) ?> h</td></tr>
      </table>
    <?php endif; ?>
  </section>
</div>
<?php page_foot();
