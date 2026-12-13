<?php
// Tätigkeitsnachweis – Grundfunktionen (Datenbank, Anmeldung, Hilfsfunktionen)
defined('APP') or exit;

date_default_timezone_set('Europe/Berlin');
mb_internal_encoding('UTF-8');

define('DATA_DIR', getenv('TN_DATA_DIR') ?: realpath(__DIR__ . '/../../data') ?: '/var/www/data');
define('DB_FILE', DATA_DIR . '/taetigkeiten.sqlite');

// ---------------------------------------------------------------- Datenbank
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0775, true);
    if (!is_writable(DATA_DIR)) {
        http_response_code(500);
        exit('Der Datenordner ' . h(DATA_DIR) . ' ist nicht beschreibbar. Bitte Rechte prüfen (siehe Anleitung).');
    }
    $pdo = new PDO('sqlite:' . DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void {
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE COLLATE NOCASE, fullname TEXT NOT NULL DEFAULT '',
        pw_hash TEXT NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), last_login TEXT);
    CREATE TABLE IF NOT EXISTS areas (
        id INTEGER PRIMARY KEY, nr INTEGER, name TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1,
        sort INTEGER NOT NULL DEFAULT 0, budget REAL);
    CREATE TABLE IF NOT EXISTS entries (
        id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id),
        day TEXT NOT NULL, text TEXT NOT NULL DEFAULT '', hours REAL, area_id INTEGER REFERENCES areas(id) ON DELETE SET NULL,
        t_from TEXT, t_to TEXT, note TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_at TEXT);
    CREATE INDEX IF NOT EXISTS idx_entries_user_day ON entries(user_id, day);
    CREATE INDEX IF NOT EXISTS idx_entries_area ON entries(area_id);
    CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT);
    CREATE TABLE IF NOT EXISTS login_attempts (id INTEGER PRIMARY KEY, ip TEXT, username TEXT, ts INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS absence_types (
        id INTEGER PRIMARY KEY, name TEXT NOT NULL, hours REAL NOT NULL DEFAULT 7.9, active INTEGER NOT NULL DEFAULT 1, sort INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE IF NOT EXISTS area_groups (
        id INTEGER PRIMARY KEY, name TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, sort INTEGER NOT NULL DEFAULT 0);
    CREATE TABLE IF NOT EXISTS group_members (
        group_id INTEGER NOT NULL REFERENCES area_groups(id) ON DELETE CASCADE,
        area_id INTEGER NOT NULL REFERENCES areas(id) ON DELETE CASCADE,
        weight REAL NOT NULL DEFAULT 1, PRIMARY KEY (group_id, area_id));
    ");
    $pdo->exec('UPDATE group_members SET weight = 1 WHERE weight <> 1');   // Verteilung immer gleichmäßig
    $cols = array_column($pdo->query('PRAGMA table_info(entries)')->fetchAll(), 'name');
    if (!in_array('group_id', $cols, true)) {
        $pdo->exec('ALTER TABLE entries ADD COLUMN group_id INTEGER REFERENCES area_groups(id) ON DELETE SET NULL');
    }
    if (!in_array('absence_id', $cols, true)) {
        $pdo->exec('ALTER TABLE entries ADD COLUMN absence_id INTEGER REFERENCES absence_types(id) ON DELETE SET NULL');
    }
    if (!(int)$pdo->query('SELECT COUNT(*) FROM absence_types')->fetchColumn()) {
        $ins = $pdo->prepare('INSERT INTO absence_types(name, hours, active, sort) VALUES(?, 7.9, 1, ?)');
        foreach (['Urlaub', 'FZA', 'Krank'] as $i => $n) $ins->execute([$n, ($i + 1) * 10]);
    }
    absence_types_v2($pdo);
    convert_alle_area($pdo);
    convert_absence_texts($pdo);
}

/**
 * Einmalig: Urlaub und Krank zählen nur als Tag ohne Stunden (0 h), dazu „Karenz“ (ebenfalls ohne Zeit).
 * FZA bleibt bei 7,9 h. Bereits erfasste Urlaubs-/Krank-Tage mit dem alten Standardwert 7,9 h werden auf 0 gesetzt.
 */
function absence_types_v2(PDO $pdo): void {
    if ($pdo->query("SELECT value FROM settings WHERE key = 'absence_v2'")->fetchColumn()) return;
    $pdo->beginTransaction();
    $ids = $pdo->query("SELECT id FROM absence_types WHERE lower(name) IN ('urlaub', 'krank')")->fetchAll(PDO::FETCH_COLUMN);
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("UPDATE absence_types SET hours = 0 WHERE id IN ($in)");
        $pdo->exec("UPDATE entries SET hours = 0 WHERE absence_id IN ($in) AND hours = 7.9");
    }
    if (!$pdo->query("SELECT 1 FROM absence_types WHERE lower(name) = 'karenz'")->fetchColumn()) {
        $sort = (int)$pdo->query('SELECT COALESCE(MAX(sort), 0) + 10 FROM absence_types')->fetchColumn();
        $pdo->prepare('INSERT INTO absence_types(name, hours, active, sort) VALUES(?, 0, 1, ?)')->execute(['Karenz', $sort]);
    }
    $pdo->exec("INSERT INTO settings(key, value) VALUES('absence_v2', '1') ON CONFLICT(key) DO UPDATE SET value = '1'");
    $pdo->commit();
}

// Anzeige des Stundenwerts einer Abwesenheit: 0 = „ohne Zeit“
function abs_hours_label($h): string {
    return ((float)$h > 0) ? fmt_h($h) . ' h' : 'ohne Zeit';
}

/**
 * Einmalige Umstellung: Der Fachbereich „alle“ (aus der Excel-Liste) wird zur Gruppe
 * „Alle Fachbereiche“, die gleichmäßig auf alle übrigen aktiven Fachbereiche verteilt.
 * Bestehende Einträge werden auf die Gruppe umgehängt, der Fachbereich „alle“ wird deaktiviert.
 */
function convert_alle_area(PDO $pdo): void {
    $done = $pdo->query("SELECT value FROM settings WHERE key = 'alle_converted'")->fetchColumn();
    if ($done) return;
    $alle = $pdo->query("SELECT id FROM areas WHERE lower(trim(name)) = 'alle' LIMIT 1")->fetchColumn();
    if (!$alle) return;
    $pdo->beginTransaction();
    $sort = (int)$pdo->query('SELECT COALESCE(MIN(sort), 10) - 10 FROM area_groups')->fetchColumn();
    $pdo->prepare('INSERT INTO area_groups(name, active, sort) VALUES(?, 1, ?)')->execute(['Alle Fachbereiche', $sort]);
    $gid = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO group_members(group_id, area_id, weight) SELECT ?, id, 1 FROM areas WHERE active = 1 AND id <> ?')->execute([$gid, $alle]);
    $pdo->prepare('UPDATE entries SET group_id = ?, area_id = NULL WHERE area_id = ?')->execute([$gid, $alle]);
    $pdo->prepare('UPDATE areas SET active = 0 WHERE id = ?')->execute([$alle]);
    $pdo->exec("INSERT INTO settings(key, value) VALUES('alle_converted', '1') ON CONFLICT(key) DO UPDATE SET value = '1'");
    $pdo->commit();
}

/**
 * Einmalig: Einträge ohne Fachbereich, deren Text genau einer Abwesenheitsart entspricht
 * (z. B. „Urlaub“ aus der Excel-Liste), werden zu Abwesenheiten; fehlende Stunden bekommen den Tageswert.
 */
function convert_absence_texts(PDO $pdo): void {
    if ($pdo->query("SELECT value FROM settings WHERE key = 'absence_converted'")->fetchColumn()) return;
    if (!(int)$pdo->query('SELECT COUNT(*) FROM entries')->fetchColumn()) return;   // noch nichts importiert
    $types = $pdo->query('SELECT id, name, hours FROM absence_types')->fetchAll(PDO::FETCH_ASSOC);
    $map = ['krank' => 'krank', 'krankheit' => 'krank', 'urlaub' => 'urlaub', 'fza' => 'fza', 'freizeitausgleich' => 'fza', 'karenz' => 'karenz'];
    $upd = $pdo->prepare('UPDATE entries SET absence_id = ?, hours = CASE WHEN ? = 0 THEN 0 ELSE COALESCE(hours, ?) END WHERE absence_id IS NULL AND area_id IS NULL AND group_id IS NULL AND lower(trim(text)) = ?');
    foreach ($types as $t) {
        foreach ($map as $txt => $key) if ($key === mb_strtolower($t['name'])) $upd->execute([$t['id'], $t['hours'], $t['hours'], $txt]);
    }
    $pdo->exec("INSERT INTO settings(key, value) VALUES('absence_converted', '1') ON CONFLICT(key) DO UPDATE SET value = '1'");
}

// Wie viele Tage ein Abwesenheits-Eintrag zählt: ganzer Tag = 1, halber Tag = 0,5
function absence_days(?float $hours, float $dayHours): float {
    if ($hours === null || $hours <= 0 || $dayHours <= 0) return 1.0;   // ohne Zeit = 1 Tag
    return max(0.5, round($hours / $dayHours * 2) / 2);
}

function absence_types(bool $onlyActive = false): array {
    static $cache = null;
    if ($cache === null) { $cache = []; foreach (db()->query('SELECT * FROM absence_types ORDER BY sort, id') as $t) $cache[$t['id']] = $t; }
    return $onlyActive ? array_filter($cache, fn($t) => $t['active']) : $cache;
}

// Abwesenheiten in Übersichten anzeigen? (pro Sitzung umschaltbar)
function show_absences(): bool {
    if (isset($_GET['abw'])) $_SESSION['show_abs'] = $_GET['abw'] === '1';
    return $_SESSION['show_abs'] ?? (setting('absences_visible') === '1');
}

// ---------------------------------------------------------------- Einstellungen
const DEFAULT_SETTINGS = [
    'app_title'          => 'Tätigkeitsnachweis',
    'org_name'           => 'Deutscher Kinderschutzbund',
    'pdf_title'          => 'Stundennachweis',
    'pdf_intro'          => '',
    'pdf_footer'         => '',
    'pdf_sign_left'      => 'Datum, Unterschrift Mitarbeiter/in',
    'pdf_sign_right'     => 'Datum, Unterschrift Leitung',
    'pdf_signatures'     => '1',
    'pdf_month_totals'   => '1',
    'pdf_show_notes'     => '0',
    'pdf_show_times'     => '0',
    'pdf_banner_height'  => '30',
    'banner_file'        => '',
    'hour_step'          => '0.25',
    'default_area'       => '',
    'show_times'         => '1',
    'quick_hours'        => '0,25; 0,5; 1; 2; 4; 7,9',
    'absences_visible'   => '1',
    'session_hours'      => '12',
    'lock_after'         => '5',
    'lock_minutes'       => '15',
];

function setting(string $key): string {
    static $cache = null;
    if ($cache === null) {
        $cache = DEFAULT_SETTINGS;
        foreach (db()->query('SELECT key, value FROM settings') as $r) $cache[$r['key']] = (string)$r['value'];
    }
    return $cache[$key] ?? '';
}

function save_setting(string $key, string $value): void {
    db()->prepare('INSERT INTO settings(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}

// ---------------------------------------------------------------- Sitzung & Sicherheit
function is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    return strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function client_ip(): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    // Hinter dem Pförtner (privates Netz) die weitergereichte Adresse verwenden
    if (preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.|127\.)/', $remote)) {
        $fwd = $_SERVER['HTTP_X_REAL_IP'] ?? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')[0]);
        if ($fwd !== '' && filter_var($fwd, FILTER_VALIDATE_IP)) return $fwd;
    }
    return $remote;
}

function start_session(): void {
    session_name('TNSESS');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)(max(1, (int)setting('session_hours')) * 3600));
    session_start();

    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
    if (is_https()) header('Strict-Transport-Security: max-age=31536000');
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}
function check_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Sitzung abgelaufen oder ungültige Anfrage. Bitte die Seite neu laden.');
    }
}

function current_user(): ?array {
    static $user = false;
    if ($user !== false) return $user;
    $user = null;
    if (!empty($_SESSION['uid'])) {
        $limit = max(1, (int)setting('session_hours')) * 3600;
        if (time() - ($_SESSION['seen'] ?? 0) > $limit) { logout(); return null; }
        $_SESSION['seen'] = time();
        $st = db()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
        $st->execute([$_SESSION['uid']]);
        $user = $st->fetch() ?: null;
    }
    return $user;
}

function require_login(): array {
    $u = current_user();
    if (!$u) redirect('?p=login');
    return $u;
}
function require_admin(): array {
    $u = require_login();
    if (!$u['is_admin']) { http_response_code(403); exit('Keine Berechtigung.'); }
    return $u;
}

function login_locked(string $username): int {
    $window = max(1, (int)setting('lock_minutes')) * 60;
    $max = max(3, (int)setting('lock_after'));
    $since = time() - $window;
    db()->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([time() - 86400]);
    $st = db()->prepare('SELECT COUNT(*) c, MIN(ts) first FROM login_attempts WHERE ts >= ? AND (ip = ? OR username = ?)');
    $st->execute([$since, client_ip(), mb_strtolower($username)]);
    $r = $st->fetch();
    if ($r['c'] >= $max) return (int)ceil(($r['first'] + $window - time()) / 60);
    return 0;
}

function attempt_login(string $username, string $password): string {
    if ($mins = login_locked($username)) return "Zu viele Fehlversuche. Bitte in $mins Minute(n) erneut versuchen.";
    $st = db()->prepare('SELECT * FROM users WHERE username = ? AND active = 1');
    $st->execute([$username]);
    $u = $st->fetch();
    if (!$u || !password_verify($password, $u['pw_hash'])) {
        db()->prepare('INSERT INTO login_attempts(ip, username, ts) VALUES(?, ?, ?)')
            ->execute([client_ip(), mb_strtolower($username), time()]);
        usleep(400000);
        return 'Benutzername oder Passwort falsch.';
    }
    if (password_needs_rehash($u['pw_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET pw_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    db()->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([mb_strtolower($username)]);
    db()->prepare("UPDATE users SET last_login = datetime('now','localtime') WHERE id = ?")->execute([$u['id']]);
    session_regenerate_id(true);
    $_SESSION['uid'] = $u['id'];
    $_SESSION['seen'] = time();
    return '';
}

function logout(): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
}

function password_problem(string $pw): string {
    if (mb_strlen($pw) < 10) return 'Das Passwort muss mindestens 10 Zeichen lang sein.';
    return '';
}

// ---------------------------------------------------------------- Hilfsfunktionen
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function redirect(string $url): void { header('Location: ' . $url); exit; }

function flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'][] = [$type, $msg]; }
function take_flashes(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

function parse_hours($v): ?float {
    $v = trim(str_replace(',', '.', (string)$v));
    if ($v === '') return null;
    if (preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m)) return (int)$m[1] + (int)$m[2] / 60;
    if (!is_numeric($v)) return null;
    $f = round((float)$v, 2);
    return ($f < 0 || $f > 24) ? null : $f;
}

function fmt_h($h, bool $dash = true): string {
    if ($h === null || $h === '') return $dash ? '–' : '';
    $s = number_format((float)$h, 2, ',', '.');
    return rtrim(rtrim($s, '0'), ',');
}

function valid_day(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}
function valid_time(string $t): bool { return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t); }

const WOCHENTAGE = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
const WOCHENTAGE_LANG = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
const MONATE = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

function fmt_day(string $d, bool $long = false): string {
    $t = strtotime($d);
    $w = (int)date('w', $t);
    return ($long ? WOCHENTAGE_LANG[$w] . ', ' : WOCHENTAGE[$w] . ' ') . date('d.m.Y', $t);
}

function areas(bool $onlyActive = false): array {
    $sql = 'SELECT * FROM areas' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY sort, nr, name';
    return db()->query($sql)->fetchAll();
}
function area_map(): array {
    static $m = null;
    if ($m === null) { $m = []; foreach (areas() as $a) $m[$a['id']] = $a; }
    return $m;
}
function area_label(?array $a): string {
    if (!$a) return '';
    return $a['name'];
}

// ---------------------------------------------------------------- Gruppen (Stunden auf mehrere Fachbereiche verteilen)
function groups_all(bool $onlyActive = false): array {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (db()->query('SELECT * FROM area_groups ORDER BY sort, name') as $g) { $g['members'] = []; $cache[$g['id']] = $g; }
        foreach (db()->query('SELECT gm.* FROM group_members gm JOIN areas a ON a.id = gm.area_id ORDER BY a.sort, a.nr') as $m) {
            if (isset($cache[$m['group_id']])) $cache[$m['group_id']]['members'][(int)$m['area_id']] = (float)$m['weight'];
        }
    }
    return $onlyActive ? array_filter($cache, fn($g) => $g['active']) : $cache;
}

// Verteilt $hours gleichmäßig (bzw. nach Gewichten) in Hundertstel-Stunden.
// Restverfahren: Jeder bekommt den abgerundeten Anteil, die übrigen Hundertstel gehen
// der Reihe nach an die größten Reste – nie negativ, Summe stimmt immer exakt.
function split_hours(?float $hours, array $members): array {
    $sumW = array_sum($members);
    if (!$members || $sumW <= 0) return [];
    if ($hours === null) return array_fill_keys(array_keys($members), null);
    $cents = (int)round($hours * 100);
    $out = []; $rest = [];
    foreach ($members as $aid => $w) {
        $exact = $cents * $w / $sumW;
        $out[$aid] = (int)floor($exact + 1e-9);
        $rest[$aid] = $exact - $out[$aid];
    }
    $left = $cents - array_sum($out);
    arsort($rest);   // stabil: bei gleichem Rest bleibt die Reihenfolge der Fachbereiche
    foreach (array_keys($rest) as $aid) { if ($left <= 0) break; $out[$aid]++; $left--; }
    return array_map(fn($c) => $c / 100, $out);
}

/**
 * Löst Gruppen-Einträge in Anteile je Fachbereich auf.
 * Ergebnis: Zeilen wie entries, aber mit area_id = Ziel-Fachbereich, hours = Anteil,
 * dazu group_name, total_hours und share_count bei Gruppen-Anteilen.
 */
function expand_entries(array $entries): array {
    $groups = groups_all();
    $out = [];
    foreach ($entries as $e) {
        $g = $e['group_id'] ? ($groups[$e['group_id']] ?? null) : null;
        if (!$g || !$g['members']) { $e['group_name'] = null; $out[] = $e; continue; }
        $hours = $e['hours'] === null ? null : (float)$e['hours'];
        foreach (split_hours($hours, $g['members']) as $aid => $share) {
            $out[] = array_merge($e, ['area_id' => $aid, 'hours' => $share, 'group_name' => $g['name'],
                                      'total_hours' => $hours, 'share_count' => count($g['members'])]);
        }
    }
    return $out;
}

function entry_target_label(array $e): string {
    if (!empty($e['group_id']) && ($g = groups_all()[$e['group_id']] ?? null)) return $g['name'];
    if (!empty($e['area_id']) && ($a = area_map()[$e['area_id']] ?? null)) return $a['name'];
    return '';
}

const INCOMPLETE_SQL = '(hours IS NULL OR (area_id IS NULL AND group_id IS NULL AND absence_id IS NULL))';

function quick_hours(): array {
    $out = [];
    foreach (preg_split('/[;\s]+/', setting('quick_hours')) as $v) { $h = parse_hours($v); if ($h !== null && $h > 0) $out[] = $h; }
    return array_values(array_unique($out, SORT_REGULAR));
}

function users_list(): array { return db()->query('SELECT * FROM users ORDER BY fullname, username')->fetchAll(); }

function banner_path(): string {
    $f = setting('banner_file');
    return ($f && is_file(DATA_DIR . '/' . $f)) ? DATA_DIR . '/' . $f : '';
}

function recent_texts(int $uid): array {
    $st = db()->prepare("SELECT text FROM entries WHERE user_id = ? AND text <> '' GROUP BY text ORDER BY MAX(day) DESC LIMIT 300");
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function is_setup_done(): bool {
    return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

// Import aus JSON-Datei (z. B. übernommene Excel-Daten)
function import_json(string $file, int $uid): array {
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data) || !isset($data['entries'])) throw new RuntimeException('Datei hat nicht das erwartete Format.');
    $pdo = db();
    $pdo->beginTransaction();
    $nrToId = [];
    foreach (areas() as $a) if ($a['nr'] !== null) $nrToId[(int)$a['nr']] = (int)$a['id'];
    $sort = (int)$pdo->query('SELECT COALESCE(MAX(sort), 0) FROM areas')->fetchColumn();
    $newAreas = 0;
    foreach (($data['areas'] ?? []) as $a) {
        $nr = (int)$a['nr'];
        if (isset($nrToId[$nr])) continue;
        $pdo->prepare('INSERT INTO areas(nr, name, active, sort) VALUES(?, ?, ?, ?)')
            ->execute([$nr, $a['name'], (int)($a['active'] ?? 1), $sort += 10]);
        $nrToId[$nr] = (int)$pdo->lastInsertId();
        $newAreas++;
    }
    $ins = $pdo->prepare('INSERT INTO entries(user_id, day, text, hours, area_id, note) VALUES(?, ?, ?, ?, ?, ?)');
    $dup = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE user_id = ? AND day = ? AND text = ? AND IFNULL(hours, -1) = IFNULL(?, -1)');
    $n = 0; $skipped = 0;
    foreach ($data['entries'] as $e) {
        if (!valid_day((string)$e['day'])) { $skipped++; continue; }
        $hours = isset($e['hours']) && $e['hours'] !== null ? (float)$e['hours'] : null;
        $dup->execute([$uid, $e['day'], $e['text'], $hours]);
        if ($dup->fetchColumn()) { $skipped++; continue; }
        $area = isset($e['area_nr']) && $e['area_nr'] !== null ? ($nrToId[(int)$e['area_nr']] ?? null) : null;
        $ins->execute([$uid, $e['day'], (string)$e['text'], $hours, $area, (string)($e['note'] ?? '')]);
        $n++;
    }
    $pdo->commit();
    convert_alle_area($pdo);
    convert_absence_texts($pdo);
    return [$n, $skipped, $newAreas];
}
