<?php
declare(strict_types=1);

require __DIR__ . '/PHPMailer/Exception.php';
require __DIR__ . '/PHPMailer/PHPMailer.php';
require __DIR__ . '/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

const ANHANG_SLOTS = 6;

$CFG = require __DIR__ . '/../config.php';
date_default_timezone_set('Europe/Berlin');

if (PHP_SAPI !== 'cli') {
session_name('rundmail');
session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
    'cookie_secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
}

// ------------------------------------------------------------ Hilfsfunktionen

function cfg(string $k)
{
    global $CFG;
    return $CFG[$k] ?? null;
}

/** SMTP-Einstellung: zuerst aus der Website (Seite „Absender“), sonst aus config.php */
function smtp_wert(string $k)
{
    $v = setting($k);
    return $v !== '' ? $v : cfg($k);
}

/** Mailserver eines Absenders: [host, port, secure] */
function smtp_absender(array $abs): array
{
    $host = trim((string)($abs['smtp_host'] ?? ''));
    if ($host === '') {
        return [(string)smtp_wert('smtp_host'), (int)smtp_wert('smtp_port'), (string)smtp_wert('smtp_secure')];
    }
    return [$host, (int)($abs['smtp_port'] ?: 587), (string)($abs['smtp_secure'] ?? 'tls')];
}

const SMTP_VORLAGEN = [
    'goneo'     => ['goneo', 'smtp.goneo.de', 587, 'tls'],
    'ionos'     => ['IONOS (1&1)', 'smtp.ionos.de', 587, 'tls'],
    'strato'    => ['Strato', 'smtp.strato.de', 465, 'ssl'],
    'allinkl'   => ['all-inkl.com (Server steht im KAS, z. B. w0123456.kasserver.com)', '', 587, 'tls'],
    'ms365'     => ['Microsoft 365 / Outlook', 'smtp.office365.com', 587, 'tls'],
    'google'    => ['Google Workspace / Gmail', 'smtp.gmail.com', 587, 'tls'],
    'gmx'       => ['GMX', 'mail.gmx.net', 587, 'tls'],
    'webde'     => ['WEB.DE', 'smtp.web.de', 587, 'tls'],
    'anderer'   => ['Anderer Anbieter', '', 587, 'tls'],
];

function smtp_eingerichtet(): bool
{
    $h = (string)smtp_wert('smtp_host');
    return $h !== '' && $h !== 'smtp.example.de';
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function data_dir(): string
{
    $d = rtrim((string)cfg('daten_ordner'), '/');
    foreach (['', '/anhaenge', '/bilder'] as $sub) {
        if (!is_dir($d . $sub)) {
            mkdir($d . $sub, 0750, true);
        }
    }
    if (!file_exists($d . '/.htaccess')) {
        file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    if (!file_exists($d . '/index.html')) {
        file_put_contents($d . '/index.html', '');
    }
    return $d;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $dir = data_dir();
    // Dateiname mit Zufallsanteil, damit die Datenbank auch ohne .htaccess nicht erratbar ist
    $existing = glob($dir . '/rundmail-*.sqlite');
    $file = $existing ? $existing[0] : $dir . '/rundmail-' . bin2hex(random_bytes(12)) . '.sqlite';
    $neu = !$existing;
    $pdo = new PDO('sqlite:' . $file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    if ($neu) {
        install($pdo);
    }
    migrate($pdo);
    return $pdo;
}

/** Ergänzt Spalten in bestehenden Datenbanken (Updates ohne Datenverlust) */
function migrate(PDO $pdo): void
{
    $spalten = array_column($pdo->query('PRAGMA table_info(absender)')->fetchAll(), 'name');
    if (!in_array('smtp_host', $spalten, true)) {
        $pdo->exec("ALTER TABLE absender ADD COLUMN smtp_host TEXT DEFAULT ''");
        $pdo->exec("ALTER TABLE absender ADD COLUMN smtp_port INTEGER DEFAULT 587");
        $pdo->exec("ALTER TABLE absender ADD COLUMN smtp_secure TEXT DEFAULT 'tls'");
        // bisher gemeinsam eingestellten Mailserver für alle Absender übernehmen
        $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
        $wert = function (string $k) use ($st) {
            $st->execute([$k]);
            $v = (string)$st->fetchColumn();
            return $v !== '' ? $v : (string)cfg($k);
        };
        $host = $wert('smtp_host');
        if ($host !== '' && $host !== 'smtp.example.de') {
            $pdo->prepare('UPDATE absender SET smtp_host = ?, smtp_port = ?, smtp_secure = ?')
                ->execute([$host, (int)$wert('smtp_port') ?: 587, $wert('smtp_secure') ?: 'tls']);
        }
    }
    $empSp = array_column($pdo->query('PRAGMA table_info(empfaenger)')->fetchAll(), 'name');
    if (!in_array('extra', $empSp, true)) {
        $pdo->exec("ALTER TABLE empfaenger ADD COLUMN extra TEXT DEFAULT '{}'");   // Zusatzfelder aus der CSV (JSON)
    }
    $logSp = array_column($pdo->query('PRAGMA table_info(log)')->fetchAll(), 'name');
    if (!in_array('lauf', $logSp, true)) {
        $pdo->exec("ALTER TABLE log ADD COLUMN lauf TEXT DEFAULT ''");
        $pdo->exec("ALTER TABLE log ADD COLUMN absender TEXT DEFAULT ''");
    }
    $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
    $st->execute(['anrede_version']);
    if ($st->fetchColumn() !== '2') {
        // bisher: Herr/Frau-Anrede + automatisch angehängter Ansprechpartner + Komma
        foreach (['anrede_herr', 'anrede_frau'] as $k) {
            $st->execute([$k]);
            $v = (string)$st->fetchColumn();
            if ($v !== '' && strpos($v, '{') === false) {
                $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')
                    ->execute([$k, rtrim($v) . ' {Ansprechpartner},']);
            }
        }
        // Ersatz-Anrede (falls Felder fehlen) = bisherige sonstige Anrede
        $st->execute(['anrede_sonst']);
        $sonst = (string)$st->fetchColumn();
        $pdo->prepare("INSERT OR IGNORE INTO settings (k, v) VALUES ('anrede_ersatz', ?)")->execute([$sonst !== '' ? $sonst : 'Hallo zusammen,']);
        $pdo->prepare("INSERT INTO settings (k, v) VALUES ('anrede_version', '2') ON CONFLICT(k) DO UPDATE SET v = '2'")->execute();
    }
    // Mehrere User: Login je Absender, Anhänge/Planung je Absender
    $absSp = array_column($pdo->query('PRAGMA table_info(absender)')->fetchAll(), 'name');
    if (!in_array('login_hash', $absSp, true)) {
        $pdo->exec("ALTER TABLE absender ADD COLUMN login_hash TEXT DEFAULT ''");
        $pdo->exec("ALTER TABLE absender ADD COLUMN ist_admin INTEGER DEFAULT 0");
    }
    $erster = (string)($pdo->query('SELECT kuerzel FROM absender ORDER BY id LIMIT 1')->fetchColumn() ?: '');
    if ($erster !== '') {
        // Empfänger ohne (gültigen) Absender gehören zur Liste des ersten Absenders
        $pdo->prepare("UPDATE empfaenger SET absender = ? WHERE trim(absender) = '' OR lower(absender) NOT IN (SELECT lower(kuerzel) FROM absender)")
            ->execute([$erster]);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS anhang (
        absender TEXT NOT NULL, slot INTEGER NOT NULL, datei TEXT DEFAULT '', originalname TEXT DEFAULT '',
        PRIMARY KEY (absender, slot)
    )");
    if ((int)$pdo->query('SELECT COUNT(*) FROM anhang')->fetchColumn() === 0) {
        // bisherige gemeinsame Anhänge bekommt jeder Absender
        foreach ($pdo->query('SELECT kuerzel FROM absender')->fetchAll(PDO::FETCH_COLUMN) as $k) {
            $pdo->prepare("INSERT OR IGNORE INTO anhang (absender, slot, datei, originalname)
                           SELECT ?, slot, datei, originalname FROM anhaenge WHERE datei <> ''")->execute([mb_strtolower($k)]);
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS planung (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        zeit TEXT NOT NULL,            -- Y-m-d H:i
        modus TEXT NOT NULL,           -- faellig | alle
        status TEXT NOT NULL DEFAULT 'geplant',   -- geplant | laeuft | erledigt | abgebrochen
        lauf TEXT DEFAULT '',
        ergebnis TEXT DEFAULT '',
        erstellt TEXT
    )");
    $plSp = array_column($pdo->query('PRAGMA table_info(planung)')->fetchAll(), 'name');
    if (!in_array('absender', $plSp, true)) {
        $pdo->exec("ALTER TABLE planung ADD COLUMN absender TEXT DEFAULT ''");   // '' = alle Listen (alte Einträge)
    }
}

function install(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE settings (k TEXT PRIMARY KEY, v TEXT);
        CREATE TABLE absender (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kuerzel TEXT UNIQUE NOT NULL,
            email TEXT NOT NULL,
            name TEXT DEFAULT '',
            smtp_user TEXT DEFAULT '',
            smtp_pass TEXT DEFAULT '',
            signatur TEXT DEFAULT ''
        );
        CREATE TABLE empfaenger (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nr INTEGER,
            absender TEXT DEFAULT '',
            kunde TEXT DEFAULT '',
            anrede TEXT DEFAULT '',
            ap TEXT DEFAULT '',
            email TEXT DEFAULT '',
            a1 INTEGER DEFAULT 0, a2 INTEGER DEFAULT 0, a3 INTEGER DEFAULT 0,
            a4 INTEGER DEFAULT 0, a5 INTEGER DEFAULT 0, a6 INTEGER DEFAULT 0,
            versenden INTEGER DEFAULT 0,
            intervall INTEGER,
            letzte TEXT,
            notiz TEXT DEFAULT ''
        );
        CREATE TABLE anhaenge (slot INTEGER PRIMARY KEY, bezeichnung TEXT DEFAULT '', datei TEXT DEFAULT '', originalname TEXT DEFAULT '');
        CREATE TABLE log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            zeit TEXT, empfaenger_id INTEGER, an TEXT, betreff TEXT, modus TEXT, status TEXT, fehler TEXT
        );
    ");
    $seedFile = __DIR__ . '/seed.php';
    $seed = file_exists($seedFile) ? require $seedFile : [];
    foreach (($seed['settings'] ?? []) as $k => $v) {
        setting_set($k, $v, $pdo);
    }
    $labels = $seed['anhang_namen'] ?? [];
    for ($i = 1; $i <= ANHANG_SLOTS; $i++) {
        $pdo->prepare('INSERT INTO anhaenge (slot, bezeichnung) VALUES (?, ?)')->execute([$i, $labels[$i - 1] ?? "Anhang $i"]);
    }
    foreach (($seed['absender'] ?? []) as $a) {
        $pdo->prepare('INSERT INTO absender (kuerzel, email, name, signatur) VALUES (?,?,?,?)')
            ->execute([$a['kuerzel'], $a['email'], $a['name'] ?? '', $a['signatur'] ?? '']);
    }
    foreach (($seed['empfaenger'] ?? []) as $e) {
        empfaenger_save($e, $pdo);
    }
}

function setting(string $k, string $default = ''): string
{
    $st = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function setting_set(string $k, string $v, ?PDO $pdo = null): void
{
    ($pdo ?? db())->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
}

const EMPF_FELDER = ['nr', 'absender', 'kunde', 'anrede', 'ap', 'email', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'versenden', 'intervall', 'letzte', 'notiz'];

function empfaenger_save(array $e, ?PDO $pdo = null): int
{
    $pdo = $pdo ?? db();
    $row = [];
    foreach (EMPF_FELDER as $f) {
        $v = $e[$f] ?? null;
        if (in_array($f, ['a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'versenden'], true)) {
            $v = !empty($v) ? 1 : 0;
        } elseif ($f === 'nr' || $f === 'intervall') {
            $v = ($v === null || $v === '') ? null : (int)$v;
        } elseif ($f === 'letzte') {
            $v = parse_datum((string)$v);
        } else {
            $v = trim((string)$v);
        }
        $row[$f] = $v;
    }
    if (in_array($row['anrede'], ['Hr.', 'Hr', 'hr.', 'hr', 'herrn', 'Herrn'], true)) {
        $row['anrede'] = 'Herr';
    } elseif (in_array($row['anrede'], ['Fr.', 'Fr', 'fr.', 'fr'], true)) {
        $row['anrede'] = 'Frau';
    }
    // Zusatzfelder: neue Werte über die bisherigen legen, damit Felder außerhalb des Formulars erhalten bleiben
    $extra = [];
    if (!empty($e['id'])) {
        $st = $pdo->prepare('SELECT extra FROM empfaenger WHERE id = ?');
        $st->execute([(int)$e['id']]);
        $extra = json_decode((string)$st->fetchColumn(), true) ?: [];
    }
    foreach ((array)($e['extra'] ?? []) as $k => $v) {
        $k = trim((string)$k);
        if ($k !== '') {
            $extra[$k] = trim((string)$v);
        }
    }
    $row['extra'] = json_encode((object)$extra, JSON_UNESCAPED_UNICODE);
    if (!empty($e['id'])) {
        $set = implode(', ', array_map(fn($f) => "$f = :$f", [...EMPF_FELDER, 'extra']));
        $row['id'] = (int)$e['id'];
        $pdo->prepare("UPDATE empfaenger SET $set WHERE id = :id")->execute($row);
        return (int)$e['id'];
    }
    if ($row['nr'] === null) {
        $row['nr'] = (int)$pdo->query('SELECT COALESCE(MAX(nr), 0) + 1 FROM empfaenger')->fetchColumn();
    }
    $cols = implode(', ', [...EMPF_FELDER, 'extra']);
    $ph = implode(', ', array_map(fn($f) => ":$f", [...EMPF_FELDER, 'extra']));
    $pdo->prepare("INSERT INTO empfaenger ($cols) VALUES ($ph)")->execute($row);
    return (int)$pdo->lastInsertId();
}

/** akzeptiert 2025-12-16, 16.12.2025, 16.12.25 – gibt Y-m-d oder null zurück */
function parse_datum(string $s): ?string
{
    $s = trim($s);
    if ($s === '') {
        return null;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
        return "$m[1]-$m[2]-$m[3]";
    }
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{2,4})$/', $s, $m)) {
        $y = strlen($m[3]) === 2 ? '20' . $m[3] : $m[3];
        return sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]);
    }
    return null;
}

function datum_de(?string $ymd): string
{
    if (!$ymd) {
        return '';
    }
    $d = DateTime::createFromFormat('Y-m-d', $ymd);
    return $d ? $d->format('d.m.Y') : $ymd;
}

function emails_of(string $feld): array
{
    $parts = preg_split('/[;,\s]+/', $feld) ?: [];
    return array_values(array_filter(array_map('trim', $parts), fn($x) => $x !== ''));
}

// ------------------------------------------------------------ Versandlogik (wie im Excel-Makro)

/** Ist der Empfänger beim Knopf "Fällige senden" dran? */
function ist_faellig(array $e, ?string $heute = null): bool
{
    if (!$e['versenden'] || !emails_of($e['email'])) {
        return false;
    }
    if (!$e['letzte']) {
        return true;                          // neuer Eintrag ohne Datum
    }
    if ($e['intervall'] === null || (int)$e['intervall'] <= 0) {
        return false;                         // kein Intervall = nur einmal senden
    }
    $heute = $heute ?? date('Y-m-d');
    $naechste = (new DateTime($e['letzte']))->modify('+' . (int)$e['intervall'] . ' days')->format('Y-m-d');
    return $heute >= $naechste;
}

function naechster_termin(array $e): string
{
    if (!$e['versenden']) {
        return '–';
    }
    if (!$e['letzte']) {
        return 'sofort';
    }
    if ($e['intervall'] === null || (int)$e['intervall'] <= 0) {
        return 'erledigt';
    }
    return datum_de((new DateTime($e['letzte']))->modify('+' . (int)$e['intervall'] . ' days')->format('Y-m-d'));
}

function empfaenger_liste(string $modus, ?string $kuerzel = null): array
{
    if ($kuerzel !== null && $kuerzel !== '') {
        $st = db()->prepare('SELECT * FROM empfaenger WHERE lower(absender) = lower(?) ORDER BY nr, id');
        $st->execute([$kuerzel]);
        $alle = $st->fetchAll();
    } else {
        $alle = db()->query('SELECT * FROM empfaenger ORDER BY nr, id')->fetchAll();
    }
    return array_values(array_filter($alle, function ($e) use ($modus) {
        if ($modus === 'alle') {
            return $e['versenden'] && emails_of($e['email']);
        }
        return ist_faellig($e);
    }));
}

function empfaenger_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM empfaenger WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function absender_get(string $kuerzel): ?array
{
    $st = db()->prepare('SELECT * FROM absender WHERE lower(kuerzel) = lower(?)');
    $st->execute([trim($kuerzel)]);
    $a = $st->fetch();
    if (!$a) {
        $a = db()->query('SELECT * FROM absender ORDER BY id LIMIT 1')->fetch();
    }
    return $a ?: null;
}

/** Die 6 Anhang-Plätze eines Absenders */
function anhaenge(string $kuerzel): array
{
    $st = db()->prepare('SELECT * FROM anhang WHERE absender = ? ORDER BY slot');
    $st->execute([mb_strtolower($kuerzel)]);
    $da = [];
    foreach ($st->fetchAll() as $a) {
        $da[(int)$a['slot']] = $a;
    }
    $liste = [];
    for ($i = 1; $i <= ANHANG_SLOTS; $i++) {
        $liste[] = $da[$i] ?? ['absender' => mb_strtolower($kuerzel), 'slot' => $i, 'datei' => '', 'originalname' => ''];
    }
    return $liste;
}

function anhang_setzen(string $kuerzel, int $slot, string $datei, string $name): void
{
    db()->prepare('INSERT INTO anhang (absender, slot, datei, originalname) VALUES (?,?,?,?)
                   ON CONFLICT(absender, slot) DO UPDATE SET datei = excluded.datei, originalname = excluded.originalname')
        ->execute([mb_strtolower($kuerzel), $slot, $datei, $name]);
}

/** Entfernt einen Anhang; die Datei wird erst gelöscht, wenn kein anderer Absender sie noch nutzt */
function anhang_loeschen(string $kuerzel, int $slot): void
{
    $st = db()->prepare('SELECT datei FROM anhang WHERE absender = ? AND slot = ?');
    $st->execute([mb_strtolower($kuerzel), $slot]);
    $d = (string)$st->fetchColumn();
    db()->prepare('DELETE FROM anhang WHERE absender = ? AND slot = ?')->execute([mb_strtolower($kuerzel), $slot]);
    if ($d !== '') {
        $n = db()->prepare('SELECT COUNT(*) FROM anhang WHERE datei = ?');
        $n->execute([$d]);
        if ((int)$n->fetchColumn() === 0) {
            @unlink(data_dir() . '/anhaenge/' . basename($d));
        }
    }
}

/** Mailtext-Einstellungen (Betreff, Anreden, Text) gelten je Absender.
 *  Hat ein Absender noch nichts eigenes gespeichert, gilt der bisherige gemeinsame Text. */
const TEXT_EINSTELLUNGEN = ['betreff', 'anrede_herr', 'anrede_frau', 'anrede_sonst', 'anrede_ersatz', 'text'];

function ts(string $k, string $kuerzel, string $default = ''): string
{
    $v = setting($k . '@' . mb_strtolower($kuerzel), "\0");
    return $v !== "\0" ? $v : setting($k, $default);
}

function ts_set(string $k, string $kuerzel, string $v): void
{
    setting_set($k . '@' . mb_strtolower($kuerzel), $v);
}

/** Kürzel des Absenders, zu dem ein Empfänger gehört */
function empf_kuerzel(array $e): string
{
    $a = absender_get((string)($e['absender'] ?? ''));
    return (string)($a['kuerzel'] ?? '');
}

/** Felder aus der Adressliste, die in Anrede, Betreff und Text eingesetzt werden können */
const PLATZHALTER = [
    'Ansprechpartner' => 'ap',
    'Kunde'           => 'kunde',
    'Anrede'          => 'anrede',   // „Herr“ / „Frau“, bei „sonstig“ leer
];

/** Namen der Zusatzfelder (Spalten aus der CSV, die keine Standardspalten sind) */
function zusatzfelder(): array
{
    $l = json_decode(setting('zusatzfelder', '[]'), true);
    return is_array($l) ? array_values(array_filter($l, 'is_string')) : [];
}

function zusatzfelder_setzen(array $namen): void
{
    $sauber = [];
    $belegt = array_map('mb_strtolower', array_keys(PLATZHALTER));
    foreach ($namen as $n) {
        $n = trim(preg_replace('/[{}\r\n]+/', '', (string)$n));
        if ($n !== '' && mb_strlen($n) <= 60 && !in_array(mb_strtolower($n), $belegt, true)) {
            $belegt[] = mb_strtolower($n);
            $sauber[] = $n;
        }
    }
    setting_set('zusatzfelder', json_encode($sauber, JSON_UNESCAPED_UNICODE));
}

/** Alle Felder, die als Platzhalter angeboten werden: Name => Spalte (Zusatzfelder: '#extra') */
function platzhalter_felder(): array
{
    $f = PLATZHALTER;
    foreach (zusatzfelder() as $n) {
        $f[$n] = '#extra';
    }
    return $f;
}

function extra_wert(array $e, string $name): string
{
    $x = json_decode((string)($e['extra'] ?? '{}'), true) ?: [];
    foreach ($x as $k => $v) {
        if (mb_strtolower((string)$k) === mb_strtolower($name)) {
            return trim((string)$v);
        }
    }
    return '';
}

/** Ersetzt {Ansprechpartner}, {Kunde}, {Anrede} und alle Zusatzfelder durch die Werte des Empfängers.
 *  $leer wird true, wenn ein verwendetes Feld beim Empfänger leer ist. */
function platzhalter(string $text, array $e, bool $html, ?bool &$leer = null): string
{
    $leer = false;
    $felder = platzhalter_felder();
    $muster = implode('|', array_map(fn($n) => preg_quote($n, '/'), array_keys($felder)));
    return preg_replace_callback('/\{(' . $muster . ')\}/iu', function ($m) use ($e, $html, &$leer, $felder) {
        $name = '';
        foreach ($felder as $k => $f) {
            if (mb_strtolower($k) === mb_strtolower($m[1])) {
                $name = $k;
            }
        }
        $feld = $felder[$name];
        $wert = $feld === '#extra' ? extra_wert($e, $name) : trim((string)($e[$feld] ?? ''));
        if ($feld === 'anrede' && !in_array(mb_strtolower($wert), ['herr', 'frau'], true)) {
            $wert = '';
        } elseif ($feld === 'anrede') {
            $wert = mb_strtolower($wert) === 'herr' ? 'Herr' : 'Frau';
        }
        if ($wert === '') {
            $leer = true;
        }
        return $html ? h($wert) : $wert;
    }, $text) ?? $text;
}

/** Doppelte Leerzeichen und „ ,“ entfernen, die durch leere Felder entstehen können */
function text_aufraeumen(string $s): string
{
    $s = preg_replace('/[ \t]{2,}/', ' ', $s);
    $s = preg_replace('/\s+([,.!?;:])/u', '$1', $s);
    return trim($s);
}

/** Anrede für einen Empfänger: Vorlage für Herr/Frau/sonstig mit eingesetzten Feldern.
 *  Fehlt ein verwendetes Feld, wird die sonstige Anrede genommen. */
function anrede_fuer(array $e): string
{
    $art = mb_strtolower(trim((string)($e['anrede'] ?? '')));
    $k = empf_kuerzel($e);
    $vorlage = $art === 'herr' ? ts('anrede_herr', $k) : ($art === 'frau' ? ts('anrede_frau', $k) : ts('anrede_sonst', $k));
    $leer = false;
    $anrede = platzhalter($vorlage, $e, false, $leer);
    if ($leer && ($art === 'herr' || $art === 'frau')) {
        $anrede = platzhalter(ts('anrede_sonst', $k), $e, false, $leer);
    }
    if ($leer) {
        $anrede = ts('anrede_ersatz', $k, 'Hallo zusammen,');   // letzte Stufe, ohne Felder
    }
    return text_aufraeumen($anrede);
}

/** Baut Betreff + HTML für einen Empfänger */
function mail_bauen(array $e): array
{
    $anrede = anrede_fuer($e);
    $k = empf_kuerzel($e);

    $text = '';
    foreach (preg_split("/\r\n|\n|\r/", ts('text', $k)) as $zeile) {
        if (trim($zeile) === 'na') {
            continue;                        // Kompatibilität mit der Excel-Vorlage
        }
        $text .= '<br>' . platzhalter($zeile, $e, true);
    }

    $abs = absender_get($e['absender']);
    $sig = $abs['signatur'] ?? '';

    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head>'
        . '<body style="font-size:11pt;font-family:Arial,sans-serif">'
        . h($anrede) . '<br>' . $text
        . ($sig !== '' ? '<br><br>' . $sig : '')
        . '</body></html>';

    $dateien = [];
    foreach (anhaenge($k) as $a) {
        if ($a['datei'] !== '' && is_file(data_dir() . '/anhaenge/' . $a['datei'])) {
            $dateien[] = ['pfad' => data_dir() . '/anhaenge/' . $a['datei'], 'name' => $a['originalname']];
        }
    }

    return ['betreff' => text_aufraeumen(platzhalter(ts('betreff', $k), $e, false)), 'html' => $html, 'absender' => $abs, 'anhaenge' => $dateien];
}

/** Namen der Bilder, die im HTML stehen, aber nicht hochgeladen sind */
function bilder_fehlend(string $html): array
{
    preg_match_all('/<img[^>]+src=(["\']?)bilder\/([^"\'\s>]+)\1/i', $html, $m);
    $fehlt = [];
    foreach (array_unique($m[2]) as $n) {
        $n = urldecode($n);
        if (!is_file(data_dir() . '/bilder/' . basename($n))) {
            $fehlt[] = $n;
        }
    }
    return $fehlt;
}

/** Entfernt <img>-Tags für Bilder, die nicht hochgeladen sind (sonst „?“-Symbol beim Empfänger) */
function fehlende_bilder_entfernen(string $html): string
{
    return preg_replace_callback('/<img[^>]+src=(["\']?)bilder\/([^"\'\s>]+)\1[^>]*>/i', function ($m) {
        return is_file(data_dir() . '/bilder/' . basename(urldecode($m[2]))) ? $m[0] : '';
    }, $html);
}

/** Für die Vorschau im Browser: Bild-Pfade auf bild.php umbiegen */
function html_fuer_vorschau(string $html): string
{
    return preg_replace_callback('/<img([^>]+)src=(["\']?)bilder\/([^"\'\s>]+)\2([^>]*)>/i', function ($m) {
        $name = urldecode($m[3]);
        if (!is_file(data_dir() . '/bilder/' . basename($name))) {
            return '<span style="display:inline-block;padding:10px 14px;border:2px dashed #c77700;border-radius:6px;'
                . 'background:#fff4dc;color:#8a5a00;font:13px Arial,sans-serif">⚠ Bild „' . h($name)
                . '“ fehlt – unter <b>Mailtext → Bilder</b> hochladen. Ohne Bild wird diese Stelle beim Versand weggelassen.</span>';
        }
        return '<img' . $m[1] . 'src="bild.php?f=' . rawurlencode($name) . '"' . $m[4] . '>';
    }, $html);
}

/** Versendet eine Mail. Wirft Exception bei Fehler. */
function mail_senden(array $e, ?array $an_override = null): string
{
    $m = mail_bauen($e);
    $abs = $m['absender'];
    if (!$abs) {
        throw new RuntimeException('Kein Absender eingerichtet (Seite „Absender“).');
    }
    $an = $an_override ?? emails_of($e['email']);
    if (!$an) {
        throw new RuntimeException('Keine E-Mail-Adresse.');
    }

    $mail = mailer_fuer($abs);
    foreach ($an as $adr) {
        $mail->addAddress($adr);
    }
    $mail->Subject = $m['betreff'];
    // msgHTML bettet Bilder mit src="bilder/…" automatisch ein und erzeugt eine Textfassung
    $mail->msgHTML(fehlende_bilder_entfernen($m['html']), data_dir());
    foreach ($m['anhaenge'] as $a) {
        $mail->addAttachment($a['pfad'], $a['name']);
    }
    $mail->send();
    return implode(', ', $an);
}

/** PHPMailer, fertig eingerichtet für das Postfach eines Absenders */
function mailer_fuer(array $abs): PHPMailer
{
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    [$host, $port, $sec] = smtp_absender($abs);
    if ($host === '' || $host === 'smtp.example.de') {
        throw new RuntimeException('Für Absender ' . $abs['kuerzel'] . ' ist kein Mailserver eingetragen (Seite „Absender“).');
    }
    $mail->Host = $host;
    $mail->Port = $port;
    $mail->SMTPSecure = $sec === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : ($sec === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : '');
    $mail->SMTPAutoTLS = $sec === 'tls';
    $user = $abs['smtp_user'] !== '' ? $abs['smtp_user'] : $abs['email'];
    if ($abs['smtp_pass'] !== '') {
        $mail->SMTPAuth = true;
        $mail->Username = $user;
        $mail->Password = $abs['smtp_pass'];
    }
    $mail->Timeout = 30;
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->setFrom($abs['email'], $abs['name']);
    return $mail;
}

function log_eintrag(?int $id, string $an, string $modus, string $status, string $fehler = '', string $lauf = '', string $absender = ''): void
{
    db()->prepare('INSERT INTO log (zeit, empfaenger_id, an, betreff, modus, status, fehler, lauf, absender) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([date('Y-m-d H:i:s'), $id, $an, ts('betreff', $absender), $modus, $status, $fehler, $lauf, $absender]);
}

function neuer_lauf(): string
{
    return date('Ymd-His') . '-' . bin2hex(random_bytes(3));
}

/** Führt $f aus und wiederholt es bei vorübergehenden Verbindungsfehlern
 *  (DNS „Temporary failure in name resolution“, Zeitüberschreitung, Verbindung abgelehnt).
 *  Falsches Passwort o. Ä. wird nicht wiederholt. */
function mit_wiederholung(callable $f, int $versuche = 3)
{
    for ($i = 1; ; $i++) {
        try {
            return $f();
        } catch (Throwable $ex) {
            $voruebergehend = preg_match('/could not connect|failed to connect|name resolution|getaddrinfo|timed? ?out|connection refused|connection reset|stream_socket_client/i', $ex->getMessage());
            if (!$voruebergehend || $i >= $versuche) {
                throw $ex;
            }
            sleep(3 * $i);   // 3 s, dann 6 s
        }
    }
}

/** Versendet an einen Empfänger (gemeinsam für Browser-Versand und Zeitsteuerung) */
function versand_einzeln(array $e, string $modus, string $lauf): array
{
    if ($modus === 'faellig' && !ist_faellig($e)) {
        return ['status' => 'uebersprungen', 'an' => $e['email']];
    }
    $abs = absender_get($e['absender']);
    $kuerzel = $abs['kuerzel'] ?? $e['absender'];
    try {
        $an = mit_wiederholung(fn() => mail_senden($e));
        if ($modus === 'faellig') {
            db()->prepare('UPDATE empfaenger SET letzte = ? WHERE id = ?')->execute([date('Y-m-d'), $e['id']]);
        }
        log_eintrag((int)$e['id'], $an, $modus, 'ok', '', $lauf, $kuerzel);
        return ['status' => 'ok', 'an' => $an];
    } catch (Throwable $ex) {
        log_eintrag((int)$e['id'], $e['email'], $modus, 'fehler', $ex->getMessage(), $lauf, $kuerzel);
        return ['status' => 'fehler', 'an' => $e['email'], 'fehler' => $ex->getMessage()];
    }
}

/** Schickt jedem beteiligten Absender eine Mail mit dem Protokoll dieses Versandlaufs */
function bericht_senden(string $lauf, string $art): array
{
    if ($lauf === '' || setting('bericht_an_absender', '1') !== '1') {
        return [];
    }
    $st = db()->prepare('SELECT * FROM log WHERE lauf = ? ORDER BY id');
    $st->execute([$lauf]);
    $gruppen = [];
    foreach ($st->fetchAll() as $l) {
        $gruppen[$l['absender']][] = $l;
    }
    $ergebnis = [];
    foreach ($gruppen as $kuerzel => $zeilen) {
        $abs = absender_get((string)$kuerzel);
        if (!$abs) {
            continue;
        }
        $ok = count(array_filter($zeilen, fn($z) => $z['status'] === 'ok'));
        $fehler = count($zeilen) - $ok;
        $betreff = $zeilen[0]['betreff'];
        $rows = '';
        foreach ($zeilen as $z) {
            $rows .= '<tr><td style="padding:4px 10px;border-bottom:1px solid #eee">' . h(date('d.m.Y H:i', strtotime($z['zeit']))) . '</td>'
                . '<td style="padding:4px 10px;border-bottom:1px solid #eee">' . h($z['an']) . '</td>'
                . '<td style="padding:4px 10px;border-bottom:1px solid #eee;color:' . ($z['status'] === 'ok' ? '#1d7a46">gesendet' : '#b3261e">Fehler: ' . h($z['fehler'])) . '</td></tr>';
        }
        $html = '<div style="font:14px Arial,sans-serif;color:#1c2430">'
            . '<h2 style="font-size:18px">Rundmail-Protokoll</h2>'
            . '<p><b>Betreff:</b> ' . h($betreff) . '<br><b>Art:</b> ' . h($art) . '<br><b>Absender:</b> ' . h($abs['email']) . '</p>'
            . '<p><b>' . $ok . ' gesendet</b>' . ($fehler ? ', <b style="color:#b3261e">' . $fehler . ' Fehler</b>' : '') . '</p>'
            . '<table style="border-collapse:collapse;font-size:13px"><tr><th align="left" style="padding:4px 10px">Zeit</th>'
            . '<th align="left" style="padding:4px 10px">An</th><th align="left" style="padding:4px 10px">Status</th></tr>' . $rows . '</table>'
            . '<p style="color:#6b7685;font-size:12px">Automatisch erstellt vom Rundmail-System.</p></div>';
        try {
            $mail = mailer_fuer($abs);
            $mail->addAddress($abs['email']);
            $mail->Subject = 'Rundmail-Protokoll: ' . $betreff . ' – ' . $ok . ' gesendet' . ($fehler ? ', ' . $fehler . ' Fehler' : '');
            $mail->msgHTML($html);
            mit_wiederholung(fn() => $mail->send());
            $ergebnis[$kuerzel] = 'ok';
        } catch (Throwable $ex) {
            $ergebnis[$kuerzel] = $ex->getMessage();
        }
    }
    return $ergebnis;
}

/** Zeitsteuerung: fällige geplante Versände abarbeiten (wird jede Minute von cron.php aufgerufen) */
function planung_abarbeiten(?callable $ausgabe = null): void
{
    $ausgabe = $ausgabe ?? function (string $t) {};
    setting_set('zeitsteuerung_zuletzt', date('Y-m-d H:i:s'));
    $st = db()->prepare("SELECT * FROM planung WHERE status = 'geplant' AND zeit <= ? ORDER BY zeit, id LIMIT 1");
    $st->execute([date('Y-m-d H:i')]);
    $plan = $st->fetch();
    if (!$plan) {
        return;
    }
    $lauf = neuer_lauf();
    db()->prepare("UPDATE planung SET status = 'laeuft', lauf = ? WHERE id = ? AND status = 'geplant'")->execute([$lauf, $plan['id']]);
    $ausgabe("Starte geplanten Versand #{$plan['id']} ({$plan['modus']})");
    $ids = array_column(empfaenger_liste($plan['modus'], (string)($plan['absender'] ?? '')), 'id');
    $ok = $fehler = $gesendet = 0;
    $statusSt = db()->prepare('SELECT status FROM planung WHERE id = ?');
    foreach ($ids as $i => $id) {
        $statusSt->execute([$plan['id']]);
        if ($statusSt->fetchColumn() !== 'laeuft') {
            $ausgabe('Abgebrochen.');
            break;
        }
        $e = empfaenger_get((int)$id);
        if (!$e) {
            continue;
        }
        $r = versand_einzeln($e, $plan['modus'], $lauf);
        if ($r['status'] === 'ok') {
            $ok++;
            $gesendet++;
        } elseif ($r['status'] === 'fehler') {
            $fehler++;
            $gesendet++;
        }
        setting_set('zeitsteuerung_zuletzt', date('Y-m-d H:i:s'));
        $ausgabe("{$r['status']}: {$r['an']}");
        if ($gesendet > 0 && $gesendet % max(1, (int)cfg('pause_nach')) === 0 && $i < count($ids) - 1 && $r['status'] !== 'uebersprungen') {
            sleep((int)cfg('pause_sekunden'));
        }
    }
    $erg = "$ok gesendet" . ($fehler ? ", $fehler Fehler" : '');
    db()->prepare("UPDATE planung SET status = CASE status WHEN 'laeuft' THEN 'erledigt' ELSE status END, ergebnis = ? WHERE id = ?")
        ->execute([$erg, $plan['id']]);
    bericht_senden($lauf, 'zeitgesteuert (' . datum_zeit_de($plan['zeit']) . ')');
    $ausgabe("Fertig: $erg");
}

function datum_zeit_de(string $ymdhi): string
{
    $t = strtotime($ymdhi);
    return $t ? date('d.m.Y H:i', $t) . ' Uhr' : $ymdhi;
}

function zeitsteuerung_aktiv(): bool
{
    $z = setting('zeitsteuerung_zuletzt');
    return $z !== '' && strtotime($z) > time() - 180;
}

// ------------------------------------------------------------ Anmeldung & CSRF

function eingeloggt(): bool
{
    return !empty($_SESSION['ok']);
}

/** Admin: Login „admin“ mit dem Passwort aus config.php, oder ein Absender mit Admin-Recht */
function ist_admin(): bool
{
    return !empty($_SESSION['admin']);
}

/** Absender-Kürzel des angemeldeten Users ('' beim reinen Admin-Login) */
function ich(): string
{
    return (string)($_SESSION['wer'] ?? '');
}

/** Die Liste, die gerade bearbeitet wird: beim User die eigene, beim Admin die gewählte Ansicht */
function ansicht(): string
{
    $alle = db()->query('SELECT kuerzel FROM absender ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    if (!ist_admin()) {
        return ich();
    }
    $a = (string)($_SESSION['ansicht'] ?? ich());
    foreach ($alle as $k) {
        if (strcasecmp($k, $a) === 0) {
            return $k;
        }
    }
    return (string)($alle[0] ?? '');
}

/** Darf der angemeldete User diesen Empfänger sehen/ändern/anschreiben? */
function darf_empf(?array $e): bool
{
    return $e !== null && (ist_admin() || strcasecmp(empf_kuerzel($e), ich()) === 0);
}

function login_pruefen(string $benutzer, string $pw): bool
{
    $benutzer = trim($benutzer);
    $ok = false;
    if ($benutzer === '' || strcasecmp($benutzer, 'admin') === 0) {
        if ($pw !== '' && hash_equals((string)cfg('passwort'), $pw)) {
            $ok = ['wer' => '', 'admin' => true];
        }
    } else {
        $st = db()->prepare("SELECT * FROM absender WHERE lower(kuerzel) = lower(?) AND login_hash <> ''");
        $st->execute([$benutzer]);
        $a = $st->fetch();
        if ($a && password_verify($pw, $a['login_hash'])) {
            $ok = ['wer' => $a['kuerzel'], 'admin' => (bool)$a['ist_admin']];
        }
    }
    if ($ok) {
        session_regenerate_id(true);
        $_SESSION['ok'] = true;
        $_SESSION['wer'] = $ok['wer'];
        $_SESSION['admin'] = $ok['admin'];
        $_SESSION['ansicht'] = $ok['wer'];
        return true;
    }
    usleep(800000);
    return false;
}

/** Kürzel umbenennen und alles mitziehen, was daran hängt */
function kuerzel_umbenennen(string $alt, string $neu): void
{
    if ($alt === '' || strcasecmp($alt, $neu) === 0) {
        if ($alt !== $neu) {
            db()->prepare('UPDATE empfaenger SET absender = ? WHERE lower(absender) = lower(?)')->execute([$neu, $alt]);
        }
        return;
    }
    $p = db();
    $p->prepare('UPDATE empfaenger SET absender = ? WHERE lower(absender) = lower(?)')->execute([$neu, $alt]);
    $p->prepare('UPDATE anhang SET absender = ? WHERE absender = ?')->execute([mb_strtolower($neu), mb_strtolower($alt)]);
    $p->prepare('UPDATE planung SET absender = ? WHERE lower(absender) = lower(?)')->execute([$neu, $alt]);
    $p->prepare('UPDATE log SET absender = ? WHERE lower(absender) = lower(?)')->execute([$neu, $alt]);
    foreach (TEXT_EINSTELLUNGEN as $k) {
        $p->prepare('UPDATE OR REPLACE settings SET k = ? WHERE k = ?')->execute([$k . '@' . mb_strtolower($neu), $k . '@' . mb_strtolower($alt)]);
    }
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): void
{
    $t = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '';
    if (!hash_equals(csrf(), (string)$t)) {
        http_response_code(403);
        exit('Sitzung abgelaufen – bitte Seite neu laden.');
    }
}

function sicherer_dateiname(string $name): string
{
    $name = basename($name);
    $name = preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $name);
    $name = trim((string)$name, '. ');
    return $name === '' ? 'datei' : $name;
}
