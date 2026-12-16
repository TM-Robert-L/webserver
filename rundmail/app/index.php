<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

$seite = $_GET['p'] ?? 'versand';
$aktion = $_GET['a'] ?? '';

// ------------------------------------------------------------ Login / Logout
if ($seite === 'logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}
if (!eingeloggt()) {
    $fehler = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (login_pruefen((string)($_POST['benutzer'] ?? ''), (string)($_POST['pw'] ?? ''))) {
            header('Location: index.php');
            exit;
        }
        $fehler = 'Benutzer oder Passwort falsch.';
    }
    seite_kopf('Anmelden', '', false); ?>
    <form method="post" class="karte login">
        <?php if (logo_html() !== ''): ?><div class="login-logo"><?= logo_html() ?></div><?php endif; ?>
        <h1>Rundmail</h1>
        <?php if (cfg('passwort') === 'bitte-aendern'): ?>
            <p class="hinweis warn">Bitte zuerst in <code>config.php</code> ein eigenes Passwort eintragen.</p>
        <?php endif; ?>
        <?php if ($fehler): ?><p class="hinweis fehler"><?= h($fehler) ?></p><?php endif; ?>
        <label>Benutzer <input name="benutzer" autocomplete="username" placeholder="Kürzel, z. B. TM – oder admin" value="<?= h($_POST['benutzer'] ?? '') ?>" autofocus></label>
        <label>Passwort <input type="password" name="pw" autocomplete="current-password" required></label>
        <button class="btn primaer">Anmelden</button>
    </form>
    <?php seite_fuss();
    exit;
}

// Admin: Liste umschalten
if (isset($_GET['ansicht']) && ist_admin()) {
    $_SESSION['ansicht'] = (string)$_GET['ansicht'];
    header('Location: index.php?p=' . urlencode($seite === 'adresse' ? 'adressen' : $seite));
    exit;
}
// Ein User, dessen Absender gelöscht wurde, wird abgemeldet
if (!ist_admin()) {
    $eigen = absender_get(ich());
    if (!$eigen || strcasecmp((string)$eigen['kuerzel'], ich()) !== 0) {
        $_SESSION = [];
        header('Location: index.php');
        exit;
    }
}
$K = ansicht();   // Kürzel der Liste, die gerade bearbeitet wird

// ------------------------------------------------------------ Aktionen (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = $_POST;
    $zurueck = 'index.php?p=' . urlencode($seite);
    switch ($aktion) {
        case 'text':
            foreach (TEXT_EINSTELLUNGEN as $k) {
                if (isset($p[$k])) {
                    ts_set($k, $K, (string)$p[$k]);
                }
            }
            flash("Mailtext für {$K} gespeichert.");
            break;

        case 'anhang_hoch':
            $slot = (int)($p['slot'] ?? 0);
            $f = $_FILES['datei'] ?? null;
            if ($slot >= 1 && $slot <= ANHANG_SLOTS && $f && $f['error'] === UPLOAD_ERR_OK) {
                anhang_loeschen($K, $slot);
                $orig = sicherer_dateiname($f['name']);
                $ziel = $slot . '-' . bin2hex(random_bytes(6)) . '-' . $orig;
                move_uploaded_file($f['tmp_name'], data_dir() . '/anhaenge/' . $ziel);
                anhang_setzen($K, $slot, $ziel, $orig);
                flash("Anhang „{$orig}“ hochgeladen.");
            } else {
                flash('Upload fehlgeschlagen' . upload_fehler($f), 'fehler');
            }
            $zurueck .= '#anhaenge';
            break;

        case 'anhang_weg':
            anhang_loeschen($K, (int)$p['slot']);
            flash('Anhang entfernt.');
            $zurueck .= '#anhaenge';
            break;

        case 'bild_hoch':
            $f = $_FILES['bild'] ?? null;
            if ($f && $f['error'] === UPLOAD_ERR_OK && preg_match('/\.(jpe?g|png|gif|webp)$/i', $f['name'])
                && @getimagesize($f['tmp_name'])) {
                $name = str_replace(' ', '_', sicherer_dateiname($f['name']));
                move_uploaded_file($f['tmp_name'], data_dir() . '/bilder/' . $name);
                flash("Bild „{$name}“ hochgeladen. Einfügen mit dem Knopf daneben.");
            } else {
                flash('Bitte ein Bild (JPG, PNG, GIF) auswählen' . upload_fehler($f), 'fehler');
            }
            $zurueck .= '#bilder';
            break;

        case 'bild_weg':
            $name = basename((string)$p['name']);
            @unlink(data_dir() . '/bilder/' . $name);
            flash('Bild gelöscht.');
            $zurueck .= '#bilder';
            break;

        case 'empf':
            if (trim((string)($p['email'] ?? '')) === '' && trim((string)($p['kunde'] ?? '')) === '') {
                flash('Bitte mindestens Name oder E-Mail eintragen.', 'fehler');
                $zurueck = 'index.php?p=adresse&id=' . (int)($p['id'] ?? 0);
                break;
            }
            if (!empty($p['id']) && !darf_empf(empfaenger_get((int)$p['id']))) {
                flash('Keine Berechtigung für diesen Empfänger.', 'fehler');
                $zurueck = 'index.php?p=adressen';
                break;
            }
            if (!ist_admin() || trim((string)($p['absender'] ?? '')) === '') {
                $p['absender'] = $K;              // User: immer die eigene Liste
            }
            empfaenger_save($p);
            flash('Empfänger gespeichert.');
            $zurueck = 'index.php?p=adressen';
            break;

        case 'empf_weg':
            if (darf_empf(empfaenger_get((int)$p['id']))) {
                db()->prepare('DELETE FROM empfaenger WHERE id = ?')->execute([(int)$p['id']]);
                flash('Empfänger gelöscht.');
            }
            $zurueck = 'index.php?p=adressen';
            break;

        case 'import':
            $f = $_FILES['csv'] ?? null;
            if ($f && $f['error'] === UPLOAD_ERR_OK) {
                $erg = csv_import($f['tmp_name'], !empty($p['ersetzen']), $K);
                flash($erg['anzahl'] . " Empfänger in die Liste {$K} importiert." . ($erg['felder'] ? ' Zusatzfelder: ' . implode(', ', $erg['felder']) . '.' : ''));
                if (!in_array('email', $erg['erkannt'], true)) {
                    flash('Keine E-Mail-Spalte erkannt. Die Spalte sollte „eMail“, „E-Mail“ oder „Email“ heißen.', 'fehler');
                }
            } else {
                flash('Bitte eine CSV-Datei auswählen.', 'fehler');
            }
            $zurueck = 'index.php?p=adressen';
            break;

        case 'liste_leeren':
            $st = db()->prepare('DELETE FROM empfaenger WHERE lower(absender) = lower(?)');
            $st->execute([$K]);
            flash($st->rowCount() . " Adressen aus der Liste {$K} gelöscht.");
            $zurueck = 'index.php?p=adressen';
            break;

        case 'feld_neu':
            $name = trim((string)($p['name'] ?? ''));
            $vorher = zusatzfelder();
            zusatzfelder_setzen([...$vorher, $name]);
            if (count(zusatzfelder()) > count($vorher)) {
                flash("Feld „{$name}“ angelegt.");
            } else {
                flash('Diesen Feldnamen gibt es schon (oder er ist ungültig).', 'fehler');
            }
            $zurueck = 'index.php?p=adressen#felder';
            break;

        case 'feld_weg':
            $name = (string)($p['name'] ?? '');
            zusatzfelder_setzen(array_filter(zusatzfelder(), fn($n) => $n !== $name));
            flash("Feld „{$name}“ entfernt.");
            $zurueck = 'index.php?p=adressen#felder';
            break;

        case 'abs':
            $id = (int)($p['id'] ?? 0);
            $eigen = absender_get(ich());
            if (!ist_admin() && (!$eigen || $id !== (int)$eigen['id'])) {
                flash('Du kannst nur dein eigenes Postfach bearbeiten.', 'fehler');
                $zurueck = 'index.php?p=absender';
                break;
            }
            $altAbs = null;
            if ($id) {
                $st = db()->prepare('SELECT * FROM absender WHERE id = ?');
                $st->execute([$id]);
                $altAbs = $st->fetch() ?: null;
            }
            $k = ist_admin() ? trim((string)($p['kuerzel'] ?? '')) : (string)($altAbs['kuerzel'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $k) || strcasecmp($k, 'admin') === 0) {
                flash('Das Kürzel darf nur Buchstaben, Ziffern, - und _ enthalten (max. 20 Zeichen) und nicht „admin“ heißen.', 'fehler');
                $zurueck = 'index.php?p=absender&' . ($id ? 'id=' . $id : 'neu=1');
                break;
            }
            $mail = trim((string)$p['email']);
            if ($k === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                flash('Kürzel und gültige E-Mail-Adresse sind nötig.', 'fehler');
                $zurueck = 'index.php?p=absender&id=' . $id;
                break;
            }
            $sHost = trim((string)($p['smtp_host'] ?? ''));
            $sPort = (int)($p['smtp_port'] ?? 587);
            $sSec = in_array($p['smtp_secure'] ?? '', ['tls', 'ssl', 'none'], true) ? $p['smtp_secure'] : 'tls';
            if (!preg_match('/^[a-z0-9.-]+$/i', $sHost) || $sPort < 1 || $sPort > 65535) {
                flash('Bitte einen gültigen SMTP-Server und Port eintragen.', 'fehler');
                $zurueck = 'index.php?p=absender&' . ($id ? 'id=' . $id : 'neu=1');
                break;
            }
            $vals = [$k, $mail, trim((string)$p['name']), $sHost, $sPort, $sSec, trim((string)$p['smtp_user']), (string)$p['signatur']];
            try {
                if ($id) {
                    db()->prepare('UPDATE absender SET kuerzel=?, email=?, name=?, smtp_host=?, smtp_port=?, smtp_secure=?, smtp_user=?, signatur=? WHERE id=?')->execute([...$vals, $id]);
                } else {
                    db()->prepare('INSERT INTO absender (kuerzel, email, name, smtp_host, smtp_port, smtp_secure, smtp_user, signatur) VALUES (?,?,?,?,?,?,?,?)')->execute($vals);
                    $id = (int)db()->lastInsertId();
                }
                if (($p['smtp_pass'] ?? '') !== '') {
                    db()->prepare('UPDATE absender SET smtp_pass=? WHERE id=?')->execute([$p['smtp_pass'], $id]);
                }
                if (($p['login_pw'] ?? '') !== '') {
                    if (mb_strlen((string)$p['login_pw']) < 8) {
                        flash('Das Login-Passwort muss mindestens 8 Zeichen haben – es wurde nicht geändert.', 'fehler');
                    } else {
                        db()->prepare('UPDATE absender SET login_hash=? WHERE id=?')->execute([password_hash((string)$p['login_pw'], PASSWORD_DEFAULT), $id]);
                    }
                }
                if (ist_admin()) {
                    db()->prepare('UPDATE absender SET ist_admin=? WHERE id=?')->execute([!empty($p['ist_admin']) ? 1 : 0, $id]);
                    if (!empty($p['login_sperren'])) {
                        db()->prepare("UPDATE absender SET login_hash='' WHERE id=?")->execute([$id]);
                    }
                }
                if ($altAbs && $altAbs['kuerzel'] !== $k) {
                    kuerzel_umbenennen($altAbs['kuerzel'], $k);
                    foreach (['wer', 'ansicht'] as $sk) {
                        if (strcasecmp((string)($_SESSION[$sk] ?? ''), $altAbs['kuerzel']) === 0) {
                            $_SESSION[$sk] = $k;
                        }
                    }
                }
                flash('Gespeichert.');
            } catch (PDOException $ex) {
                flash('Das Kürzel gibt es schon.', 'fehler');
            }
            $zurueck = 'index.php?p=absender';
            break;

        case 'abs_weg':
            if (!ist_admin()) {
                break;
            }
            $st = db()->prepare('SELECT kuerzel FROM absender WHERE id = ?');
            $st->execute([(int)$p['id']]);
            $wk = (string)$st->fetchColumn();
            $n = db()->prepare('SELECT COUNT(*) FROM empfaenger WHERE lower(absender) = lower(?)');
            $n->execute([$wk]);
            if ((int)$n->fetchColumn() > 0) {
                flash("{$wk} hat noch Adressen. Bitte zuerst die Adressliste von {$wk} leeren.", 'fehler');
            } else {
                db()->prepare('DELETE FROM absender WHERE id = ?')->execute([(int)$p['id']]);
                flash("Absender {$wk} gelöscht.");
            }
            $zurueck = 'index.php?p=absender';
            break;

        case 'smtp':
            $host = trim((string)($p['smtp_host'] ?? ''));
            $port = (int)($p['smtp_port'] ?? 0);
            $sec = in_array($p['smtp_secure'] ?? '', ['tls', 'ssl', 'none'], true) ? $p['smtp_secure'] : 'tls';
            if (!preg_match('/^[a-z0-9.-]+$/i', $host) || $port < 1 || $port > 65535) {
                flash('Bitte einen gültigen Servernamen und Port eintragen.', 'fehler');
            } else {
                setting_set('smtp_host', $host);
                setting_set('smtp_port', (string)$port);
                setting_set('smtp_secure', $sec);
                flash('Mailserver gespeichert.');
            }
            $zurueck = 'index.php?p=absender';
            break;

        case 'log_leeren':
            if (ist_admin()) {
                db()->exec('DELETE FROM log');
            } else {
                db()->prepare('DELETE FROM log WHERE lower(absender) = lower(?)')->execute([$K]);
            }
            flash('Protokoll geleert.');
            break;
    }
    header('Location: ' . $zurueck);
    exit;
}

if ($seite === 'export') {
    csv_export();
    exit;
}

// ------------------------------------------------------------ Seiten
$titel = ['versand' => 'Versand', 'text' => 'Mailtext', 'adressen' => 'Adressen', 'adresse' => 'Adressen',
          'absender' => ist_admin() ? 'Absender & User' : 'Mein Postfach', 'protokoll' => 'Protokoll'][$seite] ?? 'Versand';
seite_kopf($titel, $seite);

switch ($seite) {
    case 'text':      seite_text(); break;
    case 'adressen':  seite_adressen(); break;
    case 'adresse':   seite_adresse((int)($_GET['id'] ?? 0)); break;
    case 'absender':  seite_absender(); break;
    case 'protokoll': seite_protokoll(); break;
    default:          seite_versand();
}
seite_fuss();

// ============================================================ Seitenfunktionen

function seite_versand(): void
{
    $K = ansicht();
    $faellig = empfaenger_liste('faellig', $K);
    $alle = empfaenger_liste('alle', $K);
    $liste = liste_von($K);
    $gesamt = count($liste);
    $absender = absender_get($K);
    $ohnePw = ($absender && $absender['smtp_pass'] === '') ? [$K] : [];
    $ohneServer = [];
    if ($absender) {
        [$sh] = smtp_absender($absender);
        if ($sh === '' || $sh === 'smtp.example.de') {
            $ohneServer[] = $K;
        }
    }
    $bildFehlt = bilder_fehlend(ts('text', $K));
    ?>
    <div class="kopfzeile">
        <div>
            <h1><?= h(ts('betreff', $K)) ?: '<span class="leise">(kein Betreff)</span>' ?></h1>
            <p class="leise"><?= $gesamt ?> Adressen · <?= count($alle) ?> zum Versand markiert · <b><?= count($faellig) ?> jetzt fällig</b></p>
        </div>
        <a class="btn" href="index.php?p=text">Text bearbeiten</a>
    </div>

    <?php if ($ohneServer): ?>
        <p class="hinweis warn">Für <?= h(implode(', ', $ohneServer)) ?> ist noch kein Mailserver eingetragen → <a href="index.php?p=absender"><?= ist_admin() ? 'Absender' : 'Mein Postfach' ?></a>.</p>
    <?php endif; ?>
    <?php if ($bildFehlt): ?>
        <p class="hinweis warn">Im Mailtext steht ein Bild, das noch nicht hochgeladen ist: <b><?= h(implode(', ', $bildFehlt)) ?></b> → <a href="index.php?p=text#bilder">Mailtext → Bilder</a>. Ohne Upload wird es beim Versand weggelassen.</p>
    <?php endif; ?>
    <?php if ($ohnePw): ?>
        <p class="hinweis warn">Für <?= h(implode(', ', $ohnePw)) ?> ist noch kein Postfach-Passwort hinterlegt → <a href="index.php?p=absender"><?= ist_admin() ? 'Absender' : 'Mein Postfach' ?></a>.</p>
    <?php endif; ?>

    <div class="raster2">
        <section class="karte">
            <h2>1. Testmail</h2>
            <p class="leise">Schickt die Mail, so wie sie der gewählte Empfänger bekäme, an eine Testadresse. Es wird kein Datum eingetragen.</p>
            <label>Aussehen wie für
                <select id="test-empf">
                    <?php foreach ($liste as $e): ?>
                        <option value="<?= $e['id'] ?>"><?= h(empf_label($e)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Testadresse
                <input type="email" id="test-an" value="<?= h($absender['email'] ?? '') ?>">
            </label>
            <div class="knopfreihe">
                <button class="btn" id="btn-vorschau">Vorschau</button>
                <button class="btn primaer" id="btn-test">Testmail senden</button>
            </div>
        </section>

        <section class="karte">
            <h2>2. Rundmail senden</h2>
            <div class="wahl">
                <label class="option">
                    <input type="radio" name="modus" value="faellig" checked>
                    <span><b>Fällige senden (<?= count($faellig) ?>)</b><br>
                    <small>Markierte Empfänger, die noch nie eine Mail bekommen haben oder deren Intervall abgelaufen ist. Das Datum „Letzte Mail“ wird gesetzt.</small></span>
                </label>
                <label class="option">
                    <input type="radio" name="modus" value="alle">
                    <span><b>Alle markierten senden (<?= count($alle) ?>)</b><br>
                    <small>Unabhängig vom Intervall. Das Datum „Letzte Mail“ bleibt unverändert (wie im Excel-Makro).</small></span>
                </label>
            </div>
            <div class="knopfreihe">
                <button class="btn primaer gross" id="btn-start">Versand starten</button>
                <button class="btn" id="btn-stop" hidden>Anhalten</button>
            </div>
            <p class="leise klein">Nach je <?= (int)cfg('pause_nach') ?> Mails wird <?= (int)cfg('pause_sekunden') ?> Sekunden pausiert. Fenster während des Versands offen lassen.</p>
            <label class="check"><input type="checkbox" id="bericht-schalter" <?= setting('bericht_an_absender', '1') === '1' ? 'checked' : '' ?>>
                Nach dem Versand Protokoll an den Absender mailen</label>
        </section>
    </div>

    <section class="karte" id="planung">
        <h2>3. Zeitgesteuert senden</h2>
        <?php if (!zeitsteuerung_aktiv()): ?>
            <p class="hinweis warn klein">Die Zeitsteuerung läuft auf dem Server noch nicht. Den Rundmail-Container einmal mit der neuen <code>docker-compose.yml</code> anlegen (siehe Anleitung) – bis dahin werden geplante Mails nicht verschickt.</p>
        <?php endif; ?>
        <p class="leise klein">Die QNAP verschickt die Rundmail zum gewählten Zeitpunkt selbst – dein Rechner muss nicht an sein. Verwendet wird der Mailtext und die Adressliste, wie sie <b>zu diesem Zeitpunkt</b> sind. Die Auswahl „Fällige“ / „Alle markierten“ von oben gilt.</p>
        <div class="knopfreihe">
            <input type="datetime-local" id="plan-zeit" style="width:auto;margin:0" min="<?= date('Y-m-d\TH:i') ?>">
            <button class="btn primaer" id="btn-planen">Versand planen</button>
        </div>
        <?php $pst = db()->prepare("SELECT * FROM planung WHERE (lower(absender) = lower(?) OR (absender = '' AND ?)) AND (status IN ('geplant','laeuft') OR zeit >= datetime('now','-14 days')) ORDER BY zeit DESC LIMIT 20");
              $pst->execute([$K, ist_admin() ? 1 : 0]); $plaene = $pst->fetchAll(); ?>
        <?php if ($plaene): ?>
            <table class="tabelle" style="margin-top:1rem">
                <thead><tr><th>Zeitpunkt</th><th>Art</th><th>Status</th><th>Ergebnis</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($plaene as $pl): ?>
                    <tr>
                        <td class="nowrap"><?= h(datum_zeit_de($pl['zeit'])) ?></td>
                        <td><?= $pl['modus'] === 'alle' ? 'alle markierten' : 'fällige' ?></td>
                        <td><?= ['geplant' => '<span class="badge">geplant</span>', 'laeuft' => '<span class="badge warn">läuft …</span>',
                                 'erledigt' => '<span class="badge ok">erledigt</span>', 'abgebrochen' => '<span class="badge fehler">abgebrochen</span>'][$pl['status']] ?? h($pl['status']) ?></td>
                        <td class="leise"><?= h($pl['ergebnis']) ?></td>
                        <td class="rechts"><?php if (in_array($pl['status'], ['geplant', 'laeuft'], true)): ?>
                            <button class="btn klein gefahr" data-plan-weg="<?= (int)$pl['id'] ?>"><?= $pl['status'] === 'laeuft' ? 'Anhalten' : 'Abbrechen' ?></button>
                        <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="karte" id="fortschritt" hidden>
        <h2>Versand läuft</h2>
        <div class="balken"><div id="balken-innen"></div></div>
        <p id="status-text" class="leise"></p>
        <ul id="versand-log" class="log"></ul>
    </section>

    <section class="karte">
        <h2>Jetzt fällig</h2>
        <?php if (!$faellig): ?>
            <p class="leise">Niemand ist gerade fällig. Unter <a href="index.php?p=adressen">Adressen</a> in der Spalte „Versenden“ Empfänger markieren.</p>
        <?php else: ?>
            <table class="tabelle">
                <thead><tr><th>Nr</th><th>Name</th><th>E-Mail</th><th>Absender</th><th>Letzte Mail</th></tr></thead>
                <tbody>
                <?php foreach ($faellig as $e): ?>
                    <tr><td><?= h($e['nr']) ?></td><td><?= h($e['kunde'] ?: $e['ap']) ?></td><td><?= h($e['email']) ?></td>
                        <td><?= h($e['absender']) ?></td><td><?= h(datum_de($e['letzte'])) ?: '<span class="badge">neu</span>' ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <dialog id="vorschau-dlg" class="dlg">
        <div class="dlg-kopf"><div id="vorschau-meta"></div><button class="btn" onclick="this.closest('dialog').close()">Schließen</button></div>
        <iframe id="vorschau-frame" sandbox="allow-same-origin"></iframe>
    </dialog>
    <?php
}

function seite_text(): void
{
    $K = ansicht();
    $bilder = array_map('basename', glob(data_dir() . '/bilder/*.{jpg,jpeg,png,gif,webp,JPG,JPEG,PNG,GIF}', GLOB_BRACE) ?: []);
    ?>
    <form method="post" action="index.php?p=text&a=text" id="text-form">
        <input type="hidden" name="csrf" value="<?= csrf() ?>">
        <div class="kopfzeile">
            <h1>Mailtext <span class="liste-name"><?= h($K) ?></span></h1>
            <button class="btn primaer">Speichern</button>
        </div>
        <div class="raster-text">
            <div>
                <section class="karte">
                    <label>Betreff <input name="betreff" id="f-betreff" data-ziel value="<?= h(ts('betreff', $K)) ?>"></label>
                    <h2 style="margin-top:1rem">Anrede</h2>
                    <div class="raster3">
                        <label>bei Anrede „Herr“ <input name="anrede_herr" data-ziel value="<?= h(ts('anrede_herr', $K)) ?>" placeholder="z. B. Lieber {Ansprechpartner},"></label>
                        <label>bei Anrede „Frau“ <input name="anrede_frau" data-ziel value="<?= h(ts('anrede_frau', $K)) ?>" placeholder="z. B. Liebe {Ansprechpartner},"></label>
                        <label>bei „sonstig“ <input name="anrede_sonst" data-ziel value="<?= h(ts('anrede_sonst', $K)) ?>" placeholder="z. B. Hallo {Kunde},"></label>
                    </div>
                    <label style="max-width:33%">wenn ein Feld leer ist (ohne Felder) <input name="anrede_ersatz" value="<?= h(ts('anrede_ersatz', $K, 'Hallo zusammen,')) ?>" placeholder="z. B. Hallo zusammen,"></label>
                    <div class="platzhalter">
                        <span class="leise klein">Feld aus der Adressliste einsetzen:</span>
                        <?php foreach (platzhalter_felder() as $pn => $pf): ?>
                            <button type="button" data-platzhalter="<?= h('{' . $pn . '}') ?>" class="<?= $pf === '#extra' ? 'extra' : '' ?>"><?= h($pn === 'Anrede' ? 'Herr / Frau' : $pn) ?></button>
                        <?php endforeach; ?>
                        <a class="klein" href="index.php?p=adressen#felder" style="margin-left:.3rem">Felder verwalten</a>
                    </div>
                    <p class="leise klein">Der Knopf setzt das Feld dort ein, wo zuletzt der Cursor stand – in Betreff, Anrede oder Text. Beispiele: <code>Liebe {Ansprechpartner},</code> · <code>Sehr geehrte Frau {Ansprechpartner},</code> · <code>Hallo liebes Team von {Kunde},</code>. Fehlt bei „Herr“/„Frau“ ein verwendetes Feld, gilt die Anrede für „sonstig“; fehlt auch dort etwas, die Ersatz-Anrede.</p>
                    <p class="leise klein">So sieht die Anrede gerade aus: <b id="anrede-probe">…</b></p>
                </section>
                <section class="karte">
                    <div class="werkzeuge" id="werkzeuge">
                        <button type="button" data-tag='<b>|</b>'><b>Fett</b></button>
                        <button type="button" data-tag='<font color="#2E74B5">|</font>' style="color:#2E74B5">Blau</button>
                        <button type="button" data-tag='<font color="#B30130"><b>|</b></font>' style="color:#B30130"><b>Rot fett</b></button>
                        <button type="button" data-tag='&nbsp;&nbsp;&nbsp;&nbsp;○ |'>○ Einrückung</button>
                        <button type="button" data-tag='&nbsp;&nbsp;&nbsp;&nbsp;&#10003; |'>✓ Einrückung</button>
                        <button type="button" data-tag='<a href="https://">|</a>'>Link</button>
                    </div>
                    <textarea name="text" id="f-text" data-ziel rows="22" spellcheck="true"><?= h(ts('text', $K)) ?></textarea>
                    <p class="leise klein">Jede Zeile wird eine Zeile in der Mail, leere Zeilen werden Abstände. HTML ist erlaubt (wie in der Excel-Vorlage).</p>
                </section>
                <section class="karte" id="anhaenge">
                    <h2>Anhänge</h2>
                    <p class="leise klein">Alle Dateien hier gehen an <b>alle</b> Empfänger mit.</p>
                    <table class="tabelle">
                        <?php foreach (anhaenge($K) as $a): ?>
                            <tr>
                                <td class="leise nowrap" style="width:1%">Anhang <?= $a['slot'] ?></td>
                                <td><?= $a['datei'] ? '📎 ' . h($a['originalname']) : '<span class="leise">keine Datei</span>' ?></td>
                                <td class="rechts nowrap">
                                    <button type="button" class="btn klein" onclick="anhangHoch(<?= $a['slot'] ?>)"><?= $a['datei'] ? 'Ersetzen' : 'Datei wählen' ?></button>
                                    <?php if ($a['datei']): ?>
                                        <button type="submit" class="btn klein gefahr" form="anhang-weg-<?= $a['slot'] ?>">Entfernen</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                </section>
            </div>
            <div>
                <section class="karte klebt">
                    <h2>Vorschau</h2>
                    <label>Vorschau für
                        <select id="vorschau-fuer">
                            <option value="0">Beispiel: Frau Müller, Beispiel e. V.</option>
                            <?php foreach (liste_von($K) as $ve): ?>
                                <option value="<?= (int)$ve['id'] ?>"><?= h(empf_label($ve)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <p class="leise klein" style="margin:-.3rem 0 .6rem">Betreff: <b id="betreff-probe">…</b></p>
                    <iframe id="live-vorschau" sandbox="allow-same-origin"></iframe>
                </section>
                <section class="karte" id="bilder">
                    <h2>Bilder</h2>
                    <?php if (!$bilder): ?><p class="leise klein">Noch keine Bilder hochgeladen.</p><?php endif; ?>
                    <ul class="bildliste">
                        <?php foreach ($bilder as $b): ?>
                            <li>
                                <img src="bild.php?f=<?= rawurlencode($b) ?>" alt="">
                                <span><?= h($b) ?></span>
                                <button type="button" class="btn klein" data-bild="<?= h($b) ?>">Einfügen</button>
                                <button type="submit" class="btn klein gefahr" form="bild-weg" name="name" value="<?= h($b) ?>">×</button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <button type="button" class="btn" onclick="document.getElementById('bild-datei').click()">Bild hochladen</button>
                    <?php if (strpos(ts('text', $K), 'bilder/christ.jpg') !== false && !in_array('christ.jpg', $bilder, true)): ?>
                        <p class="hinweis warn klein">Der Text verwendet <code>christ.jpg</code> aus der Excel-Vorlage. Bitte dieses Bild hier hochladen.</p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </form>

    <?php for ($i = 1; $i <= ANHANG_SLOTS; $i++): ?>
        <form method="post" action="index.php?p=text&a=anhang_weg" id="anhang-weg-<?= $i ?>" onsubmit="return confirm('Anhang entfernen?')">
            <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="slot" value="<?= $i ?>">
        </form>
    <?php endfor; ?>
    <form method="post" action="index.php?p=text&a=anhang_hoch" enctype="multipart/form-data" id="anhang-form" hidden>
        <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="slot" id="anhang-slot">
        <input type="file" name="datei" id="anhang-datei" onchange="this.form.submit()">
    </form>
    <form method="post" action="index.php?p=text&a=bild_hoch" enctype="multipart/form-data" hidden>
        <input type="hidden" name="csrf" value="<?= csrf() ?>">
        <input type="file" name="bild" id="bild-datei" accept="image/*" onchange="this.form.submit()">
    </form>
    <form method="post" action="index.php?p=text&a=bild_weg" id="bild-weg" onsubmit="return confirm('Bild löschen?')">
        <input type="hidden" name="csrf" value="<?= csrf() ?>">
    </form>
    <?php
}

function seite_adressen(): void
{
    $liste = liste_von(ansicht());
    ?>
    <div class="kopfzeile">
        <h1>Adressen <span class="liste-name"><?= h(ansicht()) ?></span> <small class="leise"><?= count($liste) ?></small></h1>
        <div class="knopfreihe">
            <input type="search" id="suche" placeholder="Suchen …">
            <a class="btn" href="index.php?p=export">CSV exportieren</a>
            <button class="btn" onclick="document.getElementById('import-dlg').showModal()">CSV importieren</button>
            <a class="btn primaer" href="index.php?p=adresse">+ Neuer Empfänger</a>
        </div>
    </div>
    <section class="karte ohne-rand">
        <div class="scroll">
        <table class="tabelle adressen" id="adress-tabelle">
            <thead>
            <tr>
                <th>Nr</th><th>Abs.</th><th>Kunde</th><th>Anrede</th><th>Ansprechp.</th><th>E-Mail</th>
                <?php foreach (zusatzfelder() as $zn): ?><th><?= h($zn) ?></th><?php endforeach; ?>
                <th class="mitte"><label class="alle-schalter" title="Alle sichtbaren Adressen an- oder abhaken"><input type="checkbox" id="alle-versenden"> Versenden</label></th><th class="rechts">Intervall</th><th>Letzte Mail</th><th>Nächste</th><th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($liste as $e): ?>
                <tr data-id="<?= $e['id'] ?>" class="<?= ist_faellig($e) ? 'faellig' : '' ?>">
                    <td><?= h($e['nr']) ?></td>
                    <td><?= h($e['absender']) ?></td>
                    <td><?= h($e['kunde']) ?><?php if ($e['notiz']): ?> <span class="notiz" title="<?= h($e['notiz']) ?>">ⓘ</span><?php endif; ?></td>
                    <td><?= h($e['anrede']) ?></td>
                    <td><?= h($e['ap']) ?></td>
                    <td><?= h($e['email']) ?></td>
                    <?php foreach (zusatzfelder() as $zn): ?><td><?= h(extra_wert($e, $zn)) ?></td><?php endforeach; ?>
                    <td class="mitte"><input type="checkbox" class="toggle" data-feld="versenden" <?= $e['versenden'] ? 'checked' : '' ?>></td>
                    <td class="rechts"><?= $e['intervall'] !== null ? (int)$e['intervall'] . ' T' : '' ?></td>
                    <td><?= h(datum_de($e['letzte'])) ?></td>
                    <td class="leise"><?= h(naechster_termin($e)) ?></td>
                    <td class="rechts"><a class="btn klein" title="Bearbeiten" href="index.php?p=adresse&id=<?= $e['id'] ?>">✎</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
    <section class="karte" id="felder">
        <h2>Felder für Anrede und Text</h2>
        <p class="leise klein">Fest: <b>Kunde</b>, <b>Ansprechpartner</b>, <b>Herr / Frau</b>. Dazu kommen die <b>Zusatzfelder</b> – jede weitere Spalte einer importierten CSV wird automatisch eines. Auf der Seite Mailtext erscheint für jedes Feld ein Knopf.</p>
        <div class="feldliste">
            <?php foreach (zusatzfelder() as $zn): ?>
                <form method="post" action="index.php?p=adressen&a=feld_weg" class="feld-chip" onsubmit="return confirm('Feld „' + this.dataset.n + '“ entfernen? Die Werte bleiben gespeichert und kommen zurück, wenn du das Feld wieder anlegst.')" data-n="<?= h($zn) ?>">
                    <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="name" value="<?= h($zn) ?>">
                    <span>{<?= h($zn) ?>}</span><button title="Feld entfernen">×</button>
                </form>
            <?php endforeach; ?>
            <form method="post" action="index.php?p=adressen&a=feld_neu" class="knopfreihe">
                <input type="hidden" name="csrf" value="<?= csrf() ?>">
                <input name="name" placeholder="neues Feld, z. B. Vorname" style="width:220px;margin:0" maxlength="60" required>
                <button class="btn klein">Feld anlegen</button>
            </form>
        </div>
    </section>
    <?php if ($liste): ?>
        <form method="post" action="index.php?p=adressen&a=liste_leeren" class="rechts" style="margin-bottom:.6rem"
              onsubmit="return confirm('Wirklich ALLE <?= count($liste) ?> Adressen der Liste <?= h(ansicht()) ?> löschen? Das lässt sich nicht rückgängig machen. Tipp: vorher „CSV exportieren“.')">
            <input type="hidden" name="csrf" value="<?= csrf() ?>">
            <button class="btn klein gefahr">Liste <?= h(ansicht()) ?> leeren</button>
        </form>
    <?php endif; ?>
    <p class="leise klein">„Versenden“ angehakt = bekommt die Rundmail. Hellgrün = ist beim nächsten „Fällige senden“ dabei. Häkchen werden sofort gespeichert.</p>

    <dialog id="import-dlg" class="dlg klein">
        <form method="post" action="index.php?p=adressen&a=import" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= csrf() ?>">
            <h2>Adressen aus CSV importieren</h2>
            <p class="leise klein">Die erste Zeile muss die Spaltennamen enthalten. Erkannt werden u. a. <b>Kunde</b> (oder Firma, Organisation), <b>Anrede</b>, <b>AP</b> (oder Ansprechpartner), <b>eMail</b> (oder E-Mail, Email). <b>Jede andere Spalte</b> – z. B. Vorname, Funktion, Ort – wird als Zusatzfeld übernommen und steht danach als Platzhalter zur Verfügung.</p>
            <p class="leise klein">Aus Excel als <b>CSV (Trennzeichen-getrennt)</b> oder <b>CSV UTF-8</b> speichern. Fehlt die Spalte „Versenden“, sind alle importierten Empfänger zum Versand markiert.</p>
            <input type="file" name="csv" accept=".csv,text/csv" required>
            <label class="check"><input type="checkbox" name="ersetzen" value="1"> Vorhandene Adressen vorher löschen</label>
            <div class="knopfreihe rechts">
                <button type="button" class="btn" onclick="this.closest('dialog').close()">Abbrechen</button>
                <button class="btn primaer">Importieren</button>
            </div>
        </form>
    </dialog>
    <?php
}

function seite_adresse(int $id): void
{
    $e = $id ? empfaenger_get($id) : null;
    if ($e && !darf_empf($e)) {
        echo '<p class="hinweis fehler">Dieser Empfänger gehört nicht zu deiner Liste.</p>';
        return;
    }
    $e = $e ?? array_fill_keys(EMPF_FELDER, '') + ['id' => 0, 'versenden' => 1, 'absender' => ansicht(), 'extra' => '{}'];
    $abs = db()->query('SELECT kuerzel, email FROM absender ORDER BY id')->fetchAll();
    ?>
    <div class="kopfzeile"><h1><?= $id ? 'Empfänger bearbeiten' : 'Neuer Empfänger' ?></h1></div>
    <form method="post" action="index.php?p=adressen&a=empf" class="karte formular">
        <input type="hidden" name="csrf" value="<?= csrf() ?>">
        <input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
        <div class="raster3">
            <label>Nr <input type="number" name="nr" value="<?= h($e['nr']) ?>" placeholder="automatisch"></label>
            <?php if (!ist_admin()): ?>
                <label>Liste <input value="<?= h(ansicht()) ?>" disabled></label>
            <?php else: ?>
            <label>Liste (Absender)
                <select name="absender">
                    <?php foreach ($abs as $a): ?>
                        <option value="<?= h($a['kuerzel']) ?>" <?= strcasecmp($a['kuerzel'], (string)$e['absender']) === 0 ? 'selected' : '' ?>><?= h($a['kuerzel'] . ' – ' . $a['email']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label>Kunde / Organisation <input name="kunde" value="<?= h($e['kunde']) ?>"></label>
        </div>
        <div class="raster3">
            <label>Anrede
                <select name="anrede">
                    <?php foreach (['Herr', 'Frau', 'sonstig'] as $o): ?>
                        <option <?= strcasecmp($o, (string)$e['anrede']) === 0 ? 'selected' : '' ?>><?= $o ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Ansprechpartner (Nachname) <input name="ap" value="<?= h($e['ap']) ?>"></label>
            <label>E-Mail <input name="email" value="<?= h($e['email']) ?>" placeholder="mehrere mit Komma trennen"></label>
        </div>
        <div class="raster3">
            <label class="check gross"><input type="checkbox" name="versenden" value="1" <?= $e['versenden'] ? 'checked' : '' ?>> Versenden</label>
            <label>Intervall in Tagen <input type="number" min="0" name="intervall" value="<?= h($e['intervall']) ?>" placeholder="leer = nur einmal"></label>
            <label>Letzte Mail am <input type="date" name="letzte" value="<?= h($e['letzte']) ?>"></label>
        </div>
        <?php if (zusatzfelder()): ?>
            <fieldset>
                <legend>Zusatzfelder aus der CSV</legend>
                <div class="raster3">
                    <?php foreach (zusatzfelder() as $zn): ?>
                        <label><?= h($zn) ?> <input name="extra[<?= h($zn) ?>]" value="<?= h(extra_wert($e, $zn)) ?>"></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        <?php endif; ?>
        <label>Notiz <textarea name="notiz" rows="3"><?= h($e['notiz']) ?></textarea></label>
        <div class="knopfreihe">
            <button class="btn primaer">Speichern</button>
            <a class="btn" href="index.php?p=adressen">Abbrechen</a>
            <?php if ($id): ?>
                <button class="btn gefahr rechts-aussen" form="empf-weg">Löschen</button>
            <?php endif; ?>
        </div>
    </form>
    <?php if ($id): ?>
        <form method="post" action="index.php?p=adressen&a=empf_weg" id="empf-weg" onsubmit="return confirm('Empfänger wirklich löschen?')">
            <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="id" value="<?= $id ?>">
        </form>
    <?php endif;
}

function seite_absender(): void
{
    $admin = ist_admin();
    $id = (int)($_GET['id'] ?? 0);
    $liste = db()->query('SELECT * FROM absender ORDER BY id')->fetchAll();
    $edit = null;
    foreach ($liste as $a) {
        if ((int)$a['id'] === $id) {
            $edit = $a;
        }
    }
    $neu = $admin && isset($_GET['neu']);
    if ($admin && !$edit && !$neu) {
        $edit = null;
    }
    if (!$admin) {
        $edit = absender_get(ich());     // ein User sieht nur sein eigenes Postfach
        $liste = [];
    }
    ?>
    <div class="kopfzeile">
        <h1><?= $admin ? 'Absender &amp; User' : 'Mein Postfach' ?></h1>
        <?php if ($admin): ?><a class="btn primaer" href="index.php?p=absender&neu=1">+ Neuer Absender / User</a><?php endif; ?>
    </div>
    <?php if ($admin): ?>
        <p class="leise">Jeder Absender ist auch ein <b>User</b>: Er meldet sich mit seinem Kürzel und seinem Login-Passwort an und sieht nur seine eigene Adressliste, seinen Mailtext und sein Protokoll. Du als Admin siehst alles und wählst oben rechts, welche Liste du bearbeitest.</p>
    <?php else: ?>
        <p class="leise">Dein Postfach, aus dem deine Rundmails verschickt werden, und dein Login für Rundmail.</p>
    <?php endif; ?>

    <?php if ($edit || $neu): $a = $edit ?? ['id' => 0, 'kuerzel' => '', 'email' => '', 'name' => '', 'smtp_host' => '', 'smtp_port' => 587, 'smtp_secure' => 'tls', 'smtp_user' => '', 'smtp_pass' => '', 'signatur' => ''];
        [$sHost, $sPort, $sSec] = smtp_absender($a); if ($sHost === 'smtp.example.de') { $sHost = ''; } ?>
        <form method="post" action="index.php?p=absender&a=abs" class="karte formular">
            <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <h2><?= $a['id'] ? h($a['kuerzel']) . ($admin ? ' bearbeiten' : '') : 'Neuer Absender / User' ?></h2>
            <div class="raster3">
                <label>Kürzel = Benutzername <input name="kuerzel" value="<?= h($a['kuerzel']) ?>" pattern="[A-Za-z0-9_\-]{1,20}" required <?= $admin ? '' : 'disabled' ?>></label>
                <label>E-Mail-Adresse <input type="email" name="email" value="<?= h($a['email']) ?>" required></label>
                <label>Anzeigename <input name="name" value="<?= h($a['name']) ?>" placeholder="z. B. Kinderschutzbund Zittau"></label>
            </div>
            <fieldset>
                <legend>Mailserver &amp; Anmeldung für dieses Postfach</legend>
                <label>Anbieter (füllt Server, Port und Verschlüsselung aus)
                    <select id="smtp-vorlage">
                        <option value="">– auswählen oder unten selbst eintragen –</option>
                        <?php foreach (SMTP_VORLAGEN as [$label, $vh, $vp, $vs]): ?>
                            <option value="<?= h("$vh|$vp|$vs") ?>"><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="raster3">
                    <label>SMTP-Server <input name="smtp_host" id="smtp-host" value="<?= h($sHost) ?>" placeholder="z. B. smtp.goneo.de" required></label>
                    <label>Port <input type="number" name="smtp_port" id="smtp-port" value="<?= (int)$sPort ?: 587 ?>" min="1" max="65535" required></label>
                    <label>Verschlüsselung
                        <select name="smtp_secure" id="smtp-secure">
                            <?php foreach (['tls' => 'STARTTLS (meist Port 587)', 'ssl' => 'SSL/TLS (meist Port 465)', 'none' => 'keine (nicht empfohlen)'] as $k => $l): ?>
                                <option value="<?= $k ?>" <?= ($sSec ?: 'none') === $k ? 'selected' : '' ?>><?= $l ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <div class="raster3">
                    <label>Benutzername <input name="smtp_user" value="<?= h($a['smtp_user']) ?>" placeholder="leer = E-Mail-Adresse"></label>
                    <label>Postfach-Passwort <input type="password" name="smtp_pass" autocomplete="new-password" placeholder="<?= $a['smtp_pass'] !== '' ? '•••••• (gespeichert, leer lassen = behalten)' : 'noch nicht hinterlegt' ?>"></label>
                    <div></div>
                </div>
            </fieldset>
            <fieldset>
                <legend>Login für Rundmail</legend>
                <div class="raster3">
                    <label>Login-Passwort <input type="password" name="login_pw" autocomplete="new-password" minlength="8"
                        placeholder="<?= ($a['login_hash'] ?? '') !== '' ? '•••••• (gesetzt, leer lassen = behalten)' : 'noch keins – kein Login möglich' ?>"></label>
                    <?php if ($admin): ?>
                        <label class="check gross"><input type="checkbox" name="ist_admin" value="1" <?= !empty($a['ist_admin']) ? 'checked' : '' ?>> darf alles (Admin)</label>
                        <?php if (($a['login_hash'] ?? '') !== ''): ?>
                            <label class="check gross"><input type="checkbox" name="login_sperren" value="1"> Login sperren</label>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <p class="leise klein">Anmelden mit Benutzer <b><?= h($a['kuerzel'] ?: 'Kürzel') ?></b> und diesem Passwort (mindestens 8 Zeichen). Das ist nicht das Postfach-Passwort oben.</p>
            </fieldset>
            <label>Signatur (HTML, ersetzt die Outlook-Signatur)
                <textarea name="signatur" rows="6"><?= h($a['signatur']) ?></textarea></label>
            <div class="knopfreihe">
                <button class="btn primaer">Speichern</button>
                <?php if ($admin): ?><a class="btn" href="index.php?p=absender">Abbrechen</a><?php endif; ?>
                <?php if ($a['id']): ?>
                    <button type="button" class="btn" data-smtp-test="<?= (int)$a['id'] ?>">Verbindung testen</button>
                    <?php if ($admin): ?><button class="btn gefahr rechts-aussen" form="abs-weg">Löschen</button><?php endif; ?>
                <?php endif; ?>
            </div>
            <p class="leise klein">„Verbindung testen“ prüft die <b>gespeicherten</b> Daten – also erst speichern, dann testen.</p>
            <p id="smtp-ergebnis" class="leise"></p>
        </form>
        <?php if ($a['id']): ?>
            <form method="post" action="index.php?p=absender&a=abs_weg" id="abs-weg" onsubmit="return confirm('Absender löschen?')">
                <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            </form>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($admin): ?>
    <section class="karte ohne-rand">
        <table class="tabelle">
            <thead><tr><th>Kürzel</th><th>E-Mail</th><th>Name</th><th>Mailserver</th><th>Postfach-PW</th><th>Login</th><th class="rechts">Adressen</th><th>Signatur</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($liste as $a): ?>
                <tr>
                    <td><b><?= h($a['kuerzel']) ?></b></td><td><?= h($a['email']) ?></td><td><?= h($a['name']) ?></td>
                    <td><?php [$lh, $lp] = smtp_absender($a); echo ($lh !== '' && $lh !== 'smtp.example.de') ? h("$lh:$lp") : '<span class="badge warn">fehlt</span>'; ?></td>
                    <td><?= $a['smtp_pass'] !== '' ? '<span class="badge ok">hinterlegt</span>' : '<span class="badge warn">fehlt</span>' ?></td>
                    <td><?= $a['login_hash'] !== '' ? '<span class="badge ok">' . (!empty($a['ist_admin']) ? 'Admin' : 'aktiv') . '</span>' : '<span class="badge">kein Login</span>' ?></td>
                    <td class="rechts"><?= count(liste_von($a['kuerzel'])) ?></td>
                    <td><?= $a['signatur'] !== '' ? '✓' : '<span class="leise">–</span>' ?></td>
                    <td class="rechts"><a class="btn klein" href="index.php?p=absender&id=<?= $a['id'] ?>">Bearbeiten</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php endif; ?>
    <?php
}

function seite_protokoll(): void
{
    if (ist_admin()) {
        $liste = db()->query('SELECT * FROM log ORDER BY id DESC LIMIT 500')->fetchAll();
    } else {
        $st = db()->prepare('SELECT * FROM log WHERE lower(absender) = lower(?) ORDER BY id DESC LIMIT 500');
        $st->execute([ansicht()]);
        $liste = $st->fetchAll();
    }
    ?>
    <div class="kopfzeile">
        <h1>Protokoll</h1>
        <?php if ($liste): ?>
            <form method="post" action="index.php?p=protokoll&a=log_leeren" onsubmit="return confirm('Protokoll leeren?')">
                <input type="hidden" name="csrf" value="<?= csrf() ?>"><button class="btn">Protokoll leeren</button>
            </form>
        <?php endif; ?>
    </div>
    <section class="karte ohne-rand">
        <?php if (!$liste): ?><p class="leise innen">Noch nichts versendet.</p><?php else: ?>
        <table class="tabelle">
            <thead><tr><th>Zeit</th><th>An</th><th>Betreff</th><th>Art</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($liste as $l): ?>
                <tr>
                    <td class="nowrap"><?= h(date('d.m.Y H:i', strtotime($l['zeit']))) ?></td>
                    <td><?= h($l['an']) ?></td><td><?= h($l['betreff']) ?></td>
                    <td><?= h(['faellig' => 'fällig', 'alle' => 'alle', 'test' => 'Test'][$l['modus']] ?? $l['modus']) ?></td>
                    <td><?php if ($l['status'] === 'ok'): ?><span class="badge ok">gesendet</span>
                        <?php else: ?><span class="badge fehler">Fehler</span> <small><?= h($l['fehler']) ?></small>
                            <?php if (in_array($l['modus'], ['faellig', 'alle'], true) && $l['empfaenger_id']):
                                $sp = db()->prepare("SELECT COUNT(*) FROM log WHERE empfaenger_id = ? AND status = 'ok' AND id > ? AND lauf = ?");
                                $sp->execute([$l['empfaenger_id'], $l['id'], $l['lauf']]);
                                if ((int)$sp->fetchColumn() > 0): ?>
                                    <span class="badge ok">später gesendet</span>
                                <?php else: ?>
                                    <button class="btn klein" data-erneut="<?= (int)$l['id'] ?>">Erneut senden</button>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
    <?php
}

// ============================================================ Layout & Helfer

function seite_kopf(string $titel, string $aktiv, bool $nav = true): void
{
    ?><!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h($titel) ?> · Rundmail</title>
    <link rel="stylesheet" href="assets/style.css?v=5">
</head>
<body data-csrf="<?= h(csrf()) ?>" data-pause-nach="<?= max(1, (int)cfg('pause_nach')) ?>" data-pause-sek="<?= (int)cfg('pause_sekunden') ?>">
<?php if ($nav): ?>
<header class="leiste">
    <a class="logo" href="index.php"><?= logo_html() ?><span>Rundmail</span></a>
    <nav>
        <?php foreach (['versand' => 'Versand', 'text' => 'Mailtext', 'adressen' => 'Adressen', 'absender' => ist_admin() ? 'Absender & User' : 'Mein Postfach', 'protokoll' => 'Protokoll'] as $k => $l): ?>
            <a href="index.php?p=<?= $k ?>" class="<?= ($aktiv === $k || ($k === 'adressen' && $aktiv === 'adresse')) ? 'aktiv' : '' ?>"><?= $l ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (ist_admin()): ?>
        <form class="ansicht" method="get" action="index.php">
            <input type="hidden" name="p" value="<?= h($aktiv === 'adresse' ? 'adressen' : ($aktiv ?: 'versand')) ?>">
            <label>Liste
                <select name="ansicht" onchange="this.form.submit()">
                    <?php foreach (db()->query('SELECT kuerzel FROM absender ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $ak): ?>
                        <option <?= strcasecmp($ak, ansicht()) === 0 ? 'selected' : '' ?>><?= h($ak) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </form>
    <?php endif; ?>
    <span class="wer"><?= ist_admin() ? (ich() !== '' ? h(ich()) . ' · Admin' : 'Admin') : h(ich()) ?></span>
    <a class="abmelden" href="index.php?p=logout">Abmelden</a>
</header>
<?php endif; ?>
<main>
<?php foreach (($_SESSION['flash'] ?? []) as [$t, $art]): ?>
    <p class="hinweis <?= h($art) ?> flash"><?= h($t) ?></p>
<?php endforeach; unset($_SESSION['flash']);
}

function seite_fuss(): void
{
    ?>
</main>
<script src="assets/app.js?v=6"></script>
</body>
</html>
<?php
}

/** Logo aus assets/logo.svg oder assets/logo.png (falls vorhanden) */
function logo_html(): string
{
    foreach (['logo.svg', 'logo.png', 'logo.jpg'] as $f) {
        if (is_file(__DIR__ . '/assets/' . $f)) {
            return '<span class="logo-bild"><img src="assets/' . $f . '?v=' . filemtime(__DIR__ . '/assets/' . $f) . '" alt="Logo"></span>';
        }
    }
    return '';
}

function flash(string $t, string $art = 'ok'): void
{
    $_SESSION['flash'][] = [$t, $art];
}

function upload_fehler(?array $f): string
{
    if (!$f) {
        return '.';
    }
    return match ($f['error']) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => ': Datei zu groß (Server-Limit ' . ini_get('upload_max_filesize') . ').',
        UPLOAD_ERR_NO_FILE => ': keine Datei gewählt.',
        default => '.',
    };
}

/** Alle Empfänger einer Liste */
function liste_von(string $kuerzel): array
{
    $st = db()->prepare('SELECT * FROM empfaenger WHERE lower(absender) = lower(?) ORDER BY nr, id');
    $st->execute([$kuerzel]);
    return $st->fetchAll();
}

function empf_label(array $e): string
{
    return trim(($e['nr'] !== null ? $e['nr'] . ' · ' : '') . ($e['kunde'] ?: $e['ap']) . ' <' . $e['email'] . '>');
}

function csv_spalten(): array
{
    $sp = ['Nr' => 'nr', 'Absender' => 'absender', 'Kunde' => 'kunde', 'Anrede' => 'anrede', 'AP' => 'ap', 'eMail' => 'email'];
    return $sp + ['Versenden' => 'versenden', 'Intervall in Tagen' => 'intervall', 'Letzte Mail am' => 'letzte', 'Notiz' => 'notiz'];
}

/** Andere übliche Spaltennamen für die Standardfelder (klein geschrieben) */
function csv_aliase(): array
{
    return [
        'nr' => 'nr', 'nummer' => 'nr', 'lfd. nr.' => 'nr', 'lfd nr' => 'nr',
        'absender' => 'absender',
        'kunde' => 'kunde', 'firma' => 'kunde', 'organisation' => 'kunde', 'einrichtung' => 'kunde', 'institution' => 'kunde',
        'anrede' => 'anrede',
        'ap' => 'ap', 'ansprechpartner' => 'ap', 'nachname' => 'ap', 'ansprechpartnerin' => 'ap', 'ansprechperson' => 'ap',
        'email' => 'email', 'e-mail' => 'email', 'mail' => 'email', 'e-mail-adresse' => 'email', 'emailadresse' => 'email', 'e-mail adresse' => 'email',
        'versenden' => 'versenden',
        'intervall in tagen' => 'intervall', 'intervall' => 'intervall',
        'letzte mail am' => 'letzte', 'letzte mail' => 'letzte',
        'notiz' => 'notiz', 'bemerkung' => 'notiz',
    ];
}

function csv_export(): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rundmail-adressen-' . preg_replace('/[^A-Za-z0-9_-]/', '', ansicht()) . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");                       // BOM, damit Excel Umlaute richtig zeigt
    $sp = csv_spalten();
    $zf = zusatzfelder();
    fputcsv($out, [...array_keys($sp), ...$zf], ';', '"', '');
    foreach (liste_von(ansicht()) as $e) {
        $row = [];
        foreach ($sp as $f) {
            $v = $e[$f];
            if (preg_match('/^a\d$|^versenden$/', $f)) {
                $v = $v ? 'x' : '';
            } elseif ($f === 'letzte') {
                $v = datum_de($v);
            }
            $row[] = $v;
        }
        foreach ($zf as $n) {
            $row[] = extra_wert($e, $n);
        }
        fputcsv($out, $row, ';', '"', '');
    }
}

function csv_import(string $datei, bool $ersetzen, string $kuerzel): array
{
    $inhalt = (string)file_get_contents($datei);
    $inhalt = preg_replace('/^\xEF\xBB\xBF/', '', $inhalt);
    if (!mb_check_encoding($inhalt, 'UTF-8')) {
        $inhalt = mb_convert_encoding($inhalt, 'UTF-8', 'Windows-1252');
    }
    $ersteZeile = strtok($inhalt, "\r\n") ?: '';
    $zaehl = [';' => substr_count($ersteZeile, ';'), ',' => substr_count($ersteZeile, ','), "\t" => substr_count($ersteZeile, "\t")];
    arsort($zaehl);
    $trenner = (string)array_key_first($zaehl);

    // über einen Stream lesen, damit Zeilenumbrüche in Anführungszeichen nicht stören
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $inhalt);
    rewind($fh);
    $kopf = fgetcsv($fh, 0, $trenner, '"', '') ?: [];
    $aliase = csv_aliase();
    $map = [];
    $extraSpalten = [];
    foreach ($kopf as $i => $name) {
        $name = trim((string)$name);
        $klein = mb_strtolower($name);
        if ($name === '') {
            continue;
        }
        if (isset($aliase[$klein]) && !in_array($aliase[$klein], $map, true)) {
            $map[$i] = $aliase[$klein];
        } else {
            $extraSpalten[$i] = $name;
        }
    }

    $pdo = db();
    $pdo->beginTransaction();
    if ($ersetzen) {
        $pdo->prepare('DELETE FROM empfaenger WHERE lower(absender) = lower(?)')->execute([$kuerzel]);   // nur die eigene Liste
    }
    $n = 0;
    while (($w = fgetcsv($fh, 0, $trenner, '"', '')) !== false) {
        if ($w === [null] || trim(implode('', $w)) === '') {
            continue;
        }
        $e = ['extra' => []];
        foreach ($map as $i => $feld) {
            $v = trim((string)($w[$i] ?? ''));
            if (preg_match('/^a\d$|^versenden$/', $feld)) {
                $v = in_array(mb_strtolower($v), ['x', '1', 'ja', 'true', 'wahr'], true);
            }
            $e[$feld] = $v;
        }
        if (!in_array('versenden', $map, true)) {
            $e['versenden'] = true;          // Liste ohne Spalte „Versenden“: alle bekommen die Rundmail
        }
        $e['absender'] = $kuerzel;           // Import landet immer in der gerade gewählten Liste
        foreach ($extraSpalten as $i => $name) {
            $e['extra'][$name] = trim((string)($w[$i] ?? ''));
        }
        if (($e['email'] ?? '') === '' && ($e['kunde'] ?? '') === '') {
            continue;
        }
        empfaenger_save($e, $pdo);
        $n++;
    }
    fclose($fh);
    $neu = array_values($extraSpalten);
    zusatzfelder_setzen($ersetzen ? $neu : [...zusatzfelder(), ...$neu]);
    $pdo->commit();
    return ['anzahl' => $n, 'felder' => $neu, 'erkannt' => array_values(array_unique($map))];
}
