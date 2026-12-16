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
        if (login_pruefen((string)($_POST['pw'] ?? ''))) {
            header('Location: index.php');
            exit;
        }
        $fehler = 'Passwort falsch.';
    }
    seite_kopf('Anmelden', '', false); ?>
    <form method="post" class="karte login">
        <?php if (logo_html() !== ''): ?><div class="login-logo"><?= logo_html() ?></div><?php endif; ?>
        <h1>Rundmail</h1>
        <?php if (cfg('passwort') === 'bitte-aendern'): ?>
            <p class="hinweis warn">Bitte zuerst in <code>config.php</code> ein eigenes Passwort eintragen.</p>
        <?php endif; ?>
        <?php if ($fehler): ?><p class="hinweis fehler"><?= h($fehler) ?></p><?php endif; ?>
        <label>Passwort <input type="password" name="pw" autofocus required></label>
        <button class="btn primaer">Anmelden</button>
    </form>
    <?php seite_fuss();
    exit;
}

// ------------------------------------------------------------ Aktionen (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = $_POST;
    $zurueck = 'index.php?p=' . urlencode($seite);
    switch ($aktion) {
        case 'text':
            foreach (['betreff', 'anrede_herr', 'anrede_frau', 'anrede_sonst', 'anrede_ersatz', 'text'] as $k) {
                setting_set($k, (string)($p[$k] ?? ''));
            }
            for ($i = 1; $i <= ANHANG_SLOTS; $i++) {
                if (isset($p["anhang_name_$i"])) {
                    db()->prepare('UPDATE anhaenge SET bezeichnung = ? WHERE slot = ?')->execute([trim($p["anhang_name_$i"]), $i]);
                }
            }
            flash('Mailtext gespeichert.');
            break;

        case 'anhang_hoch':
            $slot = (int)($p['slot'] ?? 0);
            $f = $_FILES['datei'] ?? null;
            if ($slot >= 1 && $slot <= ANHANG_SLOTS && $f && $f['error'] === UPLOAD_ERR_OK) {
                anhang_loeschen($slot);
                $orig = sicherer_dateiname($f['name']);
                $ziel = $slot . '-' . bin2hex(random_bytes(6)) . '-' . $orig;
                move_uploaded_file($f['tmp_name'], data_dir() . '/anhaenge/' . $ziel);
                db()->prepare('UPDATE anhaenge SET datei = ?, originalname = ? WHERE slot = ?')->execute([$ziel, $orig, $slot]);
                flash("Anhang „{$orig}“ hochgeladen.");
            } else {
                flash('Upload fehlgeschlagen' . upload_fehler($f), 'fehler');
            }
            $zurueck .= '#anhaenge';
            break;

        case 'anhang_weg':
            anhang_loeschen((int)$p['slot']);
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
            empfaenger_save($p);
            flash('Empfänger gespeichert.');
            $zurueck = 'index.php?p=adressen';
            break;

        case 'empf_weg':
            db()->prepare('DELETE FROM empfaenger WHERE id = ?')->execute([(int)$p['id']]);
            flash('Empfänger gelöscht.');
            $zurueck = 'index.php?p=adressen';
            break;

        case 'import':
            $f = $_FILES['csv'] ?? null;
            if ($f && $f['error'] === UPLOAD_ERR_OK) {
                $erg = csv_import($f['tmp_name'], !empty($p['ersetzen']));
                flash($erg['anzahl'] . ' Empfänger importiert.' . ($erg['felder'] ? ' Zusatzfelder: ' . implode(', ', $erg['felder']) . '.' : ''));
                if (!in_array('email', $erg['erkannt'], true)) {
                    flash('Keine E-Mail-Spalte erkannt. Die Spalte sollte „eMail“, „E-Mail“ oder „Email“ heißen.', 'fehler');
                }
            } else {
                flash('Bitte eine CSV-Datei auswählen.', 'fehler');
            }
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
            $k = trim((string)$p['kuerzel']);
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
                flash('Absender gespeichert.');
            } catch (PDOException $ex) {
                flash('Das Kürzel gibt es schon.', 'fehler');
            }
            $zurueck = 'index.php?p=absender';
            break;

        case 'abs_weg':
            db()->prepare('DELETE FROM absender WHERE id = ?')->execute([(int)$p['id']]);
            flash('Absender gelöscht.');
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
            db()->exec('DELETE FROM log');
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
          'absender' => 'Absender', 'protokoll' => 'Protokoll'][$seite] ?? 'Versand';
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
    $faellig = empfaenger_liste('faellig');
    $alle = empfaenger_liste('alle');
    $gesamt = (int)db()->query('SELECT COUNT(*) FROM empfaenger')->fetchColumn();
    $erster = db()->query("SELECT * FROM empfaenger WHERE email <> '' ORDER BY nr, id LIMIT 1")->fetch();
    $absender = db()->query('SELECT * FROM absender ORDER BY id LIMIT 1')->fetch();
    $ohnePw = db()->query("SELECT kuerzel FROM absender WHERE smtp_pass = ''")->fetchAll(PDO::FETCH_COLUMN);
    $ohneServer = [];
    foreach (db()->query('SELECT * FROM absender') as $ab) {
        [$sh] = smtp_absender($ab);
        if ($sh === '' || $sh === 'smtp.example.de') {
            $ohneServer[] = $ab['kuerzel'];
        }
    }
    $bildFehlt = bilder_fehlend(setting('text'));
    ?>
    <div class="kopfzeile">
        <div>
            <h1><?= h(setting('betreff')) ?: '<span class="leise">(kein Betreff)</span>' ?></h1>
            <p class="leise"><?= $gesamt ?> Adressen · <?= count($alle) ?> zum Versand markiert · <b><?= count($faellig) ?> jetzt fällig</b></p>
        </div>
        <a class="btn" href="index.php?p=text">Text bearbeiten</a>
    </div>

    <?php if ($ohneServer): ?>
        <p class="hinweis warn">Für <?= h(implode(', ', $ohneServer)) ?> ist noch kein Mailserver eingetragen → <a href="index.php?p=absender">Absender</a>.</p>
    <?php endif; ?>
    <?php if ($bildFehlt): ?>
        <p class="hinweis warn">Im Mailtext steht ein Bild, das noch nicht hochgeladen ist: <b><?= h(implode(', ', $bildFehlt)) ?></b> → <a href="index.php?p=text#bilder">Mailtext → Bilder</a>. Ohne Upload wird es beim Versand weggelassen.</p>
    <?php endif; ?>
    <?php if ($ohnePw): ?>
        <p class="hinweis warn">Für <?= h(implode(', ', $ohnePw)) ?> ist noch kein Postfach-Passwort hinterlegt → <a href="index.php?p=absender">Absender</a>.</p>
    <?php endif; ?>

    <div class="raster2">
        <section class="karte">
            <h2>1. Testmail</h2>
            <p class="leise">Schickt die Mail, so wie sie der gewählte Empfänger bekäme, an eine Testadresse. Es wird kein Datum eingetragen.</p>
            <label>Aussehen wie für
                <select id="test-empf">
                    <?php foreach (db()->query('SELECT * FROM empfaenger ORDER BY nr, id') as $e): ?>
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
        <?php $plaene = db()->query("SELECT * FROM planung WHERE status IN ('geplant','laeuft') OR zeit >= datetime('now','-14 days') ORDER BY zeit DESC LIMIT 20")->fetchAll(); ?>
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
    $bilder = array_map('basename', glob(data_dir() . '/bilder/*.{jpg,jpeg,png,gif,webp,JPG,JPEG,PNG,GIF}', GLOB_BRACE) ?: []);
    ?>
    <form method="post" action="index.php?p=text&a=text" id="text-form">
        <input type="hidden" name="csrf" value="<?= csrf() ?>">
        <div class="kopfzeile">
            <h1>Mailtext</h1>
            <button class="btn primaer">Speichern</button>
        </div>
        <div class="raster-text">
            <div>
                <section class="karte">
                    <label>Betreff <input name="betreff" id="f-betreff" data-ziel value="<?= h(setting('betreff')) ?>"></label>
                    <h2 style="margin-top:1rem">Anrede</h2>
                    <div class="raster3">
                        <label>bei Anrede „Herr“ <input name="anrede_herr" data-ziel value="<?= h(setting('anrede_herr')) ?>" placeholder="z. B. Lieber {Ansprechpartner},"></label>
                        <label>bei Anrede „Frau“ <input name="anrede_frau" data-ziel value="<?= h(setting('anrede_frau')) ?>" placeholder="z. B. Liebe {Ansprechpartner},"></label>
                        <label>bei „sonstig“ <input name="anrede_sonst" data-ziel value="<?= h(setting('anrede_sonst')) ?>" placeholder="z. B. Hallo {Kunde},"></label>
                    </div>
                    <label style="max-width:33%">wenn ein Feld leer ist (ohne Felder) <input name="anrede_ersatz" value="<?= h(setting('anrede_ersatz', 'Hallo zusammen,')) ?>" placeholder="z. B. Hallo zusammen,"></label>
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
                    <textarea name="text" id="f-text" data-ziel rows="22" spellcheck="true"><?= h(setting('text')) ?></textarea>
                    <p class="leise klein">Jede Zeile wird eine Zeile in der Mail, leere Zeilen werden Abstände. HTML ist erlaubt (wie in der Excel-Vorlage).</p>
                </section>
                <section class="karte" id="anhaenge">
                    <h2>Anhänge</h2>
                    <p class="leise klein">Alle Dateien hier gehen an <b>alle</b> Empfänger mit.</p>
                    <table class="tabelle">
                        <?php foreach (anhaenge() as $a): ?>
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
                            <?php foreach (db()->query('SELECT * FROM empfaenger ORDER BY nr, id') as $ve): ?>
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
                    <?php if (strpos(setting('text'), 'bilder/christ.jpg') !== false && !in_array('christ.jpg', $bilder, true)): ?>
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
    $liste = db()->query('SELECT * FROM empfaenger ORDER BY nr, id')->fetchAll();
    ?>
    <div class="kopfzeile">
        <h1>Adressen <small class="leise"><?= count($liste) ?></small></h1>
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
                <th class="mitte">Versenden</th><th class="rechts">Intervall</th><th>Letzte Mail</th><th>Nächste</th><th></th>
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
    $e = $e ?? array_fill_keys(EMPF_FELDER, '') + ['id' => 0, 'versenden' => 1, 'absender' => 'TM'];
    $abs = db()->query('SELECT kuerzel, email FROM absender ORDER BY id')->fetchAll();
    ?>
    <div class="kopfzeile"><h1><?= $id ? 'Empfänger bearbeiten' : 'Neuer Empfänger' ?></h1></div>
    <form method="post" action="index.php?p=adressen&a=empf" class="karte formular">
        <input type="hidden" name="csrf" value="<?= csrf() ?>">
        <input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
        <div class="raster3">
            <label>Nr <input type="number" name="nr" value="<?= h($e['nr']) ?>" placeholder="automatisch"></label>
            <label>Absender
                <select name="absender">
                    <?php foreach ($abs as $a): ?>
                        <option value="<?= h($a['kuerzel']) ?>" <?= strcasecmp($a['kuerzel'], (string)$e['absender']) === 0 ? 'selected' : '' ?>><?= h($a['kuerzel'] . ' – ' . $a['email']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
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
    $id = (int)($_GET['id'] ?? 0);
    $liste = db()->query('SELECT * FROM absender ORDER BY id')->fetchAll();
    $edit = null;
    foreach ($liste as $a) {
        if ((int)$a['id'] === $id) {
            $edit = $a;
        }
    }
    $neu = isset($_GET['neu']);
    ?>
    <div class="kopfzeile">
        <h1>Absender</h1>
        <a class="btn primaer" href="index.php?p=absender&neu=1">+ Neuer Absender</a>
    </div>
    <p class="leise">Die Postfächer, aus denen verschickt wird. Jedes Postfach hat eigenen Mailserver und eigene Anmeldedaten. Bei jedem Empfänger steht das Kürzel des Absenders.</p>

    <?php if ($edit || $neu): $a = $edit ?? ['id' => 0, 'kuerzel' => '', 'email' => '', 'name' => '', 'smtp_host' => '', 'smtp_port' => 587, 'smtp_secure' => 'tls', 'smtp_user' => '', 'smtp_pass' => '', 'signatur' => ''];
        [$sHost, $sPort, $sSec] = smtp_absender($a); if ($sHost === 'smtp.example.de') { $sHost = ''; } ?>
        <form method="post" action="index.php?p=absender&a=abs" class="karte formular">
            <input type="hidden" name="csrf" value="<?= csrf() ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <h2><?= $a['id'] ? h($a['kuerzel']) . ' bearbeiten' : 'Neuer Absender' ?></h2>
            <div class="raster3">
                <label>Kürzel <input name="kuerzel" value="<?= h($a['kuerzel']) ?>" required></label>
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
                    <label>Passwort <input type="password" name="smtp_pass" autocomplete="new-password" placeholder="<?= $a['smtp_pass'] !== '' ? '•••••• (gespeichert, leer lassen = behalten)' : 'noch nicht hinterlegt' ?>"></label>
                    <div></div>
                </div>
            </fieldset>
            <label>Signatur (HTML, ersetzt die Outlook-Signatur)
                <textarea name="signatur" rows="6"><?= h($a['signatur']) ?></textarea></label>
            <div class="knopfreihe">
                <button class="btn primaer">Speichern</button>
                <a class="btn" href="index.php?p=absender">Abbrechen</a>
                <?php if ($a['id']): ?>
                    <button type="button" class="btn" data-smtp-test="<?= (int)$a['id'] ?>">Verbindung testen</button>
                    <button class="btn gefahr rechts-aussen" form="abs-weg">Löschen</button>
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

    <section class="karte ohne-rand">
        <table class="tabelle">
            <thead><tr><th>Kürzel</th><th>E-Mail</th><th>Name</th><th>Mailserver</th><th>Passwort</th><th>Signatur</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($liste as $a): ?>
                <tr>
                    <td><b><?= h($a['kuerzel']) ?></b></td><td><?= h($a['email']) ?></td><td><?= h($a['name']) ?></td>
                    <td><?php [$lh, $lp] = smtp_absender($a); echo ($lh !== '' && $lh !== 'smtp.example.de') ? h("$lh:$lp") : '<span class="badge warn">fehlt</span>'; ?></td>
                    <td><?= $a['smtp_pass'] !== '' ? '<span class="badge ok">hinterlegt</span>' : '<span class="badge warn">fehlt</span>' ?></td>
                    <td><?= $a['signatur'] !== '' ? '✓' : '<span class="leise">–</span>' ?></td>
                    <td class="rechts"><a class="btn klein" href="index.php?p=absender&id=<?= $a['id'] ?>">Bearbeiten</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php
}

function seite_protokoll(): void
{
    $liste = db()->query('SELECT * FROM log ORDER BY id DESC LIMIT 500')->fetchAll();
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
                    <td><?= $l['status'] === 'ok' ? '<span class="badge ok">gesendet</span>' : '<span class="badge fehler">Fehler</span> <small>' . h($l['fehler']) . '</small>' ?></td>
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
    <link rel="stylesheet" href="assets/style.css?v=4">
</head>
<body data-csrf="<?= h(csrf()) ?>" data-pause-nach="<?= max(1, (int)cfg('pause_nach')) ?>" data-pause-sek="<?= (int)cfg('pause_sekunden') ?>">
<?php if ($nav): ?>
<header class="leiste">
    <a class="logo" href="index.php"><?= logo_html() ?><span>Rundmail</span></a>
    <nav>
        <?php foreach (['versand' => 'Versand', 'text' => 'Mailtext', 'adressen' => 'Adressen', 'absender' => 'Absender', 'protokoll' => 'Protokoll'] as $k => $l): ?>
            <a href="index.php?p=<?= $k ?>" class="<?= ($aktiv === $k || ($k === 'adressen' && $aktiv === 'adresse')) ? 'aktiv' : '' ?>"><?= $l ?></a>
        <?php endforeach; ?>
    </nav>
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
<script src="assets/app.js?v=4"></script>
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

function anhang_loeschen(int $slot): void
{
    $st = db()->prepare('SELECT datei FROM anhaenge WHERE slot = ?');
    $st->execute([$slot]);
    $d = (string)$st->fetchColumn();
    if ($d !== '') {
        @unlink(data_dir() . '/anhaenge/' . basename($d));
    }
    db()->prepare("UPDATE anhaenge SET datei = '', originalname = '' WHERE slot = ?")->execute([$slot]);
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
    header('Content-Disposition: attachment; filename="rundmail-adressen-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");                       // BOM, damit Excel Umlaute richtig zeigt
    $sp = csv_spalten();
    $zf = zusatzfelder();
    fputcsv($out, [...array_keys($sp), ...$zf], ';', '"', '');
    foreach (db()->query('SELECT * FROM empfaenger ORDER BY nr, id') as $e) {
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

function csv_import(string $datei, bool $ersetzen): array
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
    $standardAbs = (string)($pdo->query('SELECT kuerzel FROM absender ORDER BY id LIMIT 1')->fetchColumn() ?: '');
    $pdo->beginTransaction();
    if ($ersetzen) {
        $pdo->exec('DELETE FROM empfaenger');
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
        if (($e['absender'] ?? '') === '') {
            $e['absender'] = $standardAbs;   // ohne Spalte „Absender“: erster Absender
        }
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
