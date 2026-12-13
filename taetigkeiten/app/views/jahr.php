<?php
defined('APP') or exit;
$u = current_user();
$y = (int)($_GET['y'] ?? date('Y'));
if ($y < 2000 || $y > 2100) $y = (int)date('Y');

$st = db()->prepare('SELECT * FROM entries WHERE user_id = ? AND day BETWEEN ? AND ?');
$st->execute([$u['id'], "$y-01-01", "$y-12-31"]);
$m = []; $rowSum = []; $colSum = []; $total = 0.0;
$abs = []; $absDays = []; $absSum = []; $absCol = [];
$showAbs = show_absences();
$absTypes = absence_types();
foreach (expand_entries($st->fetchAll()) as $e) {
    if ($e['absence_id']) {
        $t = (int)$e['absence_id']; $mo = (int)substr($e['day'], 5, 2);
        $d = absence_days($e['hours'] === null ? null : (float)$e['hours'], (float)($absTypes[$t]['hours'] ?? 7.9));
        $abs[$t][$mo]['days'] = ($abs[$t][$mo]['days'] ?? 0) + $d;
        $abs[$t][$mo]['h'] = ($abs[$t][$mo]['h'] ?? 0) + (float)$e['hours'];
        $absDays[$t] = ($absDays[$t] ?? 0) + $d;
        $absSum[$t] = ($absSum[$t] ?? 0) + (float)$e['hours'];
        $absCol[$mo] = ($absCol[$mo] ?? 0) + (float)$e['hours'];
        continue;
    }
    $a = (int)($e['area_id'] ?? 0); $mo = (int)substr($e['day'], 5, 2); $h = (float)$e['hours'];
    $m[$a][$mo] = ($m[$a][$mo] ?? 0) + $h;
    $rowSum[$a] = ($rowSum[$a] ?? 0) + $h;
    $colSum[$mo] = ($colSum[$mo] ?? 0) + $h;
    $total += $h;
}
$rows = [];
foreach (areas() as $a) if (isset($m[$a['id']]) || $a['active']) $rows[$a['id']] = $a;
if (isset($m[0])) $rows[0] = null;

page_head("Jahr $y", 'jahr');
?>
<div class="daynav">
  <a class="btn icon" href="?p=jahr&y=<?= $y - 1 ?>">‹</a>
  <h1 class="dayname"><?= $y ?></h1>
  <a class="btn icon" href="?p=jahr&y=<?= $y + 1 ?>">›</a>
  <a class="btn ghost push" href="?p=jahr&amp;y=<?= $y ?>&amp;abw=<?= $showAbs ? 0 : 1 ?>"><?= $showAbs ? 'Abwesenheiten ausblenden' : 'Abwesenheiten einblenden' ?></a>
  <a class="btn primary" href="?p=nachweis&amp;y=<?= $y ?>">Stundennachweis erstellen</a>
</div>
<section class="card scroll">
  <table class="matrix">
    <thead><tr><th>Fachbereich</th><?php for ($i = 1; $i <= 12; $i++): ?><th class="num"><a href="?p=monat&m=<?= sprintf('%d-%02d', $y, $i) ?>"><?= mb_substr(MONATE[$i], 0, 3) ?></a></th><?php endfor; ?><th class="num">Summe</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $aid => $a): ?>
      <tr class="<?= empty($rowSum[$aid]) ? 'empty' : '' ?>">
        <th><?= $a ? h(area_label($a)) : '<em>ohne Fachbereich</em>' ?></th>
        <?php for ($i = 1; $i <= 12; $i++): $v = $m[$aid][$i] ?? null; ?>
          <td class="num"><?php if ($v !== null): ?><a href="?p=monat&m=<?= sprintf('%d-%02d', $y, $i) ?>&area=<?= $aid ?: 'none' ?>"><?= fmt_h($v) ?></a><?php endif; ?></td>
        <?php endfor; ?>
        <td class="num strong"><?= isset($rowSum[$aid]) ? fmt_h($rowSum[$aid]) : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><th>Gesamt Fachbereiche</th><?php for ($i = 1; $i <= 12; $i++): ?><td class="num"><?= isset($colSum[$i]) ? fmt_h($colSum[$i]) : '' ?></td><?php endfor; ?><td class="num strong"><?= fmt_h($total) ?></td></tr></tfoot>
  </table>
  <?php if ($showAbs): ?>
  <table class="matrix abs-matrix">
    <thead><tr><th>Abwesenheit (Tage)</th><?php for ($i = 1; $i <= 12; $i++): ?><th class="num"><?= mb_substr(MONATE[$i], 0, 3) ?></th><?php endfor; ?><th class="num">Tage</th><th class="num">Std.</th></tr></thead>
    <tbody>
    <?php foreach ($absTypes as $tid => $t): if (!$t['active'] && empty($absDays[$tid])) continue; ?>
      <tr class="<?= empty($absDays[$tid]) ? 'empty' : '' ?>">
        <th><span class="tag absence"><?= h($t['name']) ?></span></th>
        <?php for ($i = 1; $i <= 12; $i++): $v = $abs[$tid][$i] ?? null; ?>
          <td class="num"><?= $v ? fmt_h($v['days']) : '' ?></td>
        <?php endfor; ?>
        <td class="num strong"><?= isset($absDays[$tid]) ? fmt_h($absDays[$tid]) : '' ?></td>
        <td class="num"><?= isset($absSum[$tid]) ? ($absSum[$tid] > 0 ? fmt_h($absSum[$tid]) : '–') : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><th>Gesamt inkl. Abwesenheit (Std.)</th><?php for ($i = 1; $i <= 12; $i++): $v = ($colSum[$i] ?? 0) + ($absCol[$i] ?? 0); ?><td class="num"><?= $v ? fmt_h($v) : '' ?></td><?php endfor; ?><td></td><td class="num strong"><?= fmt_h($total + array_sum($absSum)) ?></td></tr></tfoot>
  </table>
  <?php endif; ?>
</section>
<?php page_foot();
