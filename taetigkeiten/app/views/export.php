<?php
defined('APP') or exit;
$u = current_user();
$where = ['e.user_id = ?']; $args = [$u['id']];
$m = (string)($_GET['m'] ?? '');
$y = (string)($_GET['y'] ?? '');
if (preg_match('/^\d{4}-\d{2}$/', $m)) { $where[] = 'e.day BETWEEN ? AND ?'; $args[] = "$m-01"; $args[] = date('Y-m-t', strtotime("$m-01")); }
elseif (preg_match('/^\d{4}$/', $y)) { $where[] = 'e.day BETWEEN ? AND ?'; $args[] = "$y-01-01"; $args[] = "$y-12-31"; }
if (!empty($_GET['offen'])) $where[] = str_replace(['hours', 'area_id', 'group_id'], ['e.hours', 'e.area_id', 'e.group_id'], INCOMPLETE_SQL);
$area = (string)($_GET['area'] ?? '');
if ($area === 'none') $where[] = '(e.area_id IS NULL AND e.group_id IS NULL AND e.absence_id IS NULL)';
elseif ($area !== '') { $where[] = '(e.area_id = ? OR e.group_id IN (SELECT group_id FROM group_members WHERE area_id = ?))'; $args[] = (int)$area; $args[] = (int)$area; }
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') { $where[] = '(e.text LIKE ? OR e.note LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }
$st = db()->prepare('SELECT e.*, a.name area_name, a.nr area_nr, g.name group_name, t.name absence_name FROM entries e LEFT JOIN absence_types t ON t.id = e.absence_id LEFT JOIN areas a ON a.id = e.area_id LEFT JOIN area_groups g ON g.id = e.group_id WHERE ' . implode(' AND ', $where) . ' ORDER BY e.day, e.id');
$st->execute($args);
$name = 'taetigkeiten' . ($m ? "-$m" : ($y ? "-$y" : '')) . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Datum', 'Tätigkeit', 'Stunden', 'Fachbereich-Nr', 'Fachbereich', 'Gruppe', 'Verteilung', 'Abwesenheit', 'Von', 'Bis', 'Bemerkung'], ';');
$groups = groups_all(); $amap = area_map();
foreach ($st as $r) {
    $dist = '';
    if ($r['group_id'] && isset($groups[$r['group_id']])) {
        $parts = [];
        foreach (split_hours($r['hours'] === null ? null : (float)$r['hours'], $groups[$r['group_id']]['members']) as $aid => $sh) $parts[] = ($amap[$aid]['name'] ?? '?') . ' ' . fmt_h($sh, false);
        $dist = implode(' | ', $parts);
    }
    fputcsv($out, [date('d.m.Y', strtotime($r['day'])), $r['text'], fmt_h($r['hours'], false), $r['area_nr'], $r['area_name'], $r['group_name'], $dist, $r['absence_name'], $r['t_from'], $r['t_to'], $r['note']], ';');
}
exit;
