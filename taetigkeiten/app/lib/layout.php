<?php
defined('APP') or exit;

function page_head(string $title, string $active = ''): void {
    $u = current_user();
    $app = setting('app_title');
    $nav = [
        'tag' => 'Erfassen', 'monat' => 'Monat', 'jahr' => 'Jahr', 'nachweis' => 'Nachweis (PDF)', 'einstellungen' => 'Einstellungen',
    ];
    ?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?> · <?= h($app) ?></title>
<link rel="stylesheet" href="assets/style.css?v=6">
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<script src="assets/app.js?v=6" defer></script>
</head>
<body>
<?php if ($u): ?>
<header class="top">
  <a class="brand" href="?p=tag"><span class="logo">✓</span><?= h($app) ?></a>
  <button class="menu-btn" type="button" aria-label="Menü" data-toggle-nav>☰</button>
  <nav id="nav">
    <?php foreach ($nav as $k => $label): ?>
      <a href="?p=<?= $k ?>" class="<?= $active === $k ? 'on' : '' ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
    <span class="who"><?= h($u['fullname'] ?: $u['username']) ?></span>
    <form method="post" action="?p=logout" class="inline"><?= csrf_field() ?><button class="link">Abmelden</button></form>
  </nav>
</header>
<?php endif; ?>
<main class="<?= $u ? '' : 'narrow' ?>">
<?php foreach (take_flashes() as [$type, $msg]): ?>
  <div class="flash <?= h($type) ?>"><?= h($msg) ?></div>
<?php endforeach;
}

function page_foot(): void {
    echo "</main>\n</body>\n</html>";
}

function area_select(string $name, $selected, bool $withEmpty = true, bool $onlyActive = true, string $emptyLabel = '– Fachbereich wählen –'): string {
    $o = '<select name="' . h($name) . '" id="' . h($name) . '">';
    if ($withEmpty) $o .= '<option value="">' . h($emptyLabel) . '</option>';
    foreach (areas(false) as $a) {
        if ($onlyActive && !$a['active'] && (string)$a['id'] !== (string)$selected) continue;
        $sel = (string)$a['id'] === (string)$selected ? ' selected' : '';
        $o .= '<option value="' . $a['id'] . '"' . $sel . '>' . h(area_label($a)) . ($a['active'] ? '' : ' (inaktiv)') . '</option>';
    }
    return $o . '</select>';
}

// Auswahl für Einträge: Fachbereich (a:ID) oder Gruppe (g:ID)
function target_select(string $name, string $selected): string {
    $o = '<select name="' . h($name) . '" id="' . h($name) . '"><option value="">– Fachbereich oder Gruppe wählen –</option>';
    $o .= '<optgroup label="Fachbereiche">';
    foreach (areas() as $a) {
        $v = 'a:' . $a['id'];
        if (!$a['active'] && $v !== $selected) continue;
        $o .= '<option value="' . $v . '"' . ($v === $selected ? ' selected' : '') . '>' . h($a['name']) . '</option>';
    }
    $o .= '</optgroup>';
    $groups = groups_all();
    if ($groups) {
        $amap = area_map();
        $o .= '<optgroup label="Gruppen (Stunden werden verteilt)">';
        foreach ($groups as $g) {
            $v = 'g:' . $g['id'];
            if ((!$g['active'] || !$g['members']) && $v !== $selected) continue;
            $o .= '<option value="' . $v . '"' . ($v === $selected ? ' selected' : '') . '>' . h($g['name']) . ' (' . count($g['members']) . ' Bereiche)</option>';
        }
        $o .= '</optgroup>';
    }
    $abs = absence_types();
    if ($abs) {
        $o .= '<optgroup label="Abwesenheit (ganzer Tag)">';
        foreach ($abs as $t) {
            $v = 'x:' . $t['id'];
            if (!$t['active'] && $v !== $selected) continue;
            $o .= '<option value="' . $v . '"' . ($v === $selected ? ' selected' : '') . ' data-hours="' . h(fmt_h($t['hours'], false)) . '">' . h($t['name']) . ' (' . abs_hours_label($t['hours']) . ')</option>';
        }
        $o .= '</optgroup>';
    }
    return $o . '</select>';
}
