<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

header('Content-Type: application/json; charset=utf-8');

function antwort(array $d, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!eingeloggt()) {
    antwort(['fehler' => 'Nicht angemeldet – bitte Seite neu laden.'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    antwort(['fehler' => 'POST erwartet'], 405);
}
csrf_check();
session_write_close();   // Sitzung freigeben, damit parallele Anfragen nicht blockieren

$aktion = $_POST['aktion'] ?? '';
$K = ansicht();   // Liste, die gerade bearbeitet wird

/** Empfänger laden und prüfen, ob der angemeldete User ihn bearbeiten darf */
function empf_mit_recht(int $id): array
{
    $e = empfaenger_get($id);
    if (!$e) {
        antwort(['fehler' => 'Empfänger nicht gefunden'], 404);
    }
    if (!darf_empf($e)) {
        antwort(['fehler' => 'Dieser Empfänger gehört nicht zu deiner Liste.'], 403);
    }
    return $e;
}

try {
    switch ($aktion) {
        case 'umschalten':
            $feld = (string)$_POST['feld'];
            if (!preg_match('/^(a[1-6]|versenden)$/', $feld)) {
                antwort(['fehler' => 'Ungültiges Feld'], 400);
            }
            empf_mit_recht((int)$_POST['id']);
            db()->prepare("UPDATE empfaenger SET $feld = ? WHERE id = ?")->execute([$_POST['wert'] === '1' ? 1 : 0, (int)$_POST['id']]);
            $e = empfaenger_get((int)$_POST['id']);
            antwort(['ok' => true, 'faellig' => $e ? ist_faellig($e) : false, 'naechste' => $e ? naechster_termin($e) : '']);

        case 'umschalten_viele':   // „alle markieren“: Versenden für mehrere Empfänger an/aus
            $wert = ($_POST['wert'] ?? '') === '1' ? 1 : 0;
            $ids = array_map('intval', array_filter(explode(',', (string)($_POST['ids'] ?? ''))));
            $erg = [];
            $up = db()->prepare('UPDATE empfaenger SET versenden = ? WHERE id = ?');
            db()->beginTransaction();
            foreach ($ids as $id) {
                $e = empfaenger_get($id);
                if (!$e || !darf_empf($e)) {
                    continue;
                }
                $up->execute([$wert, $id]);
                $e['versenden'] = $wert;
                $erg[$id] = ['faellig' => ist_faellig($e), 'naechste' => naechster_termin($e)];
            }
            db()->commit();
            antwort(['ok' => true, 'zeilen' => $erg]);

        case 'vorschau':
            $e = empf_mit_recht((int)$_POST['id']);
            $m = mail_bauen($e);
            antwort([
                'betreff' => $m['betreff'],
                'von' => $m['absender'] ? ($m['absender']['name'] !== '' ? $m['absender']['name'] . ' <' . $m['absender']['email'] . '>' : $m['absender']['email']) : '(kein Absender)',
                'an' => implode(', ', emails_of($e['email'])),
                'anhaenge' => array_column($m['anhaenge'], 'name'),
                'html' => html_fuer_vorschau($m['html']),
            ]);

        case 'live':   // Vorschau des (noch ungespeicherten) Textes auf der Seite „Mailtext“
            $e = (int)($_POST['id'] ?? 0) > 0 ? empf_mit_recht((int)$_POST['id']) : null;
            $bsp = [];
            foreach (zusatzfelder() as $zn) {
                $bsp[$zn] = '[' . $zn . ']';
            }
            $e = $e ?? ['anrede' => 'Frau', 'ap' => 'Müller', 'kunde' => 'Beispiel e. V.', 'absender' => $K, 'email' => '',
                        'extra' => json_encode($bsp, JSON_UNESCAPED_UNICODE)];
            db()->beginTransaction();
            foreach (TEXT_EINSTELLUNGEN as $k) {
                if (isset($_POST[$k])) {
                    ts_set($k, empf_kuerzel($e), (string)$_POST[$k]);   // nur für die Vorschau, wird gleich zurückgerollt
                }
            }
            $m = mail_bauen($e);
            db()->rollBack();
            antwort(['html' => html_fuer_vorschau($m['html']), 'betreff' => $m['betreff'], 'anrede' => anrede_fuer($e)]);

        case 'liste':
            $modus = $_POST['modus'] === 'alle' ? 'alle' : 'faellig';
            antwort(['ids' => array_column(empfaenger_liste($modus, $K), 'id')]);

        case 'senden':
            $modus = $_POST['modus'] === 'alle' ? 'alle' : 'faellig';
            $e = empf_mit_recht((int)$_POST['id']);
            $lauf = preg_replace('/[^0-9a-f-]/', '', (string)($_POST['lauf'] ?? ''));
            // prüft nochmal, ob fällig – verhindert doppelten Versand, wenn zwei Fenster offen sind
            $r = versand_einzeln($e, $modus, $lauf);
            if ($r['status'] === 'ok') {
                antwort(['ok' => true, 'an' => $r['an']]);
            }
            if ($r['status'] === 'uebersprungen') {
                antwort(['uebersprungen' => true, 'an' => $r['an']]);
            }
            antwort(['fehler' => $r['fehler'], 'an' => $r['an']]);

        case 'erneut':   // fehlgeschlagene Mail aus dem Protokoll noch einmal senden
            $st = db()->prepare("SELECT * FROM log WHERE id = ? AND status = 'fehler'");
            $st->execute([(int)$_POST['id']]);
            $l = $st->fetch();
            if (!$l || !$l['empfaenger_id'] || !in_array($l['modus'], ['faellig', 'alle'], true)) {
                antwort(['fehler' => 'Dieser Eintrag lässt sich nicht erneut senden.']);
            }
            $e = empf_mit_recht((int)$l['empfaenger_id']);
            $r = versand_einzeln($e, $l['modus'], (string)$l['lauf']);
            if ($r['status'] === 'uebersprungen') {
                antwort(['fehler' => 'Dieser Empfänger hat die Mail inzwischen schon bekommen.']);
            }
            antwort($r['status'] === 'ok' ? ['ok' => true, 'an' => $r['an']] : ['fehler' => $r['fehler']]);

        case 'lauf_start':
            antwort(['lauf' => neuer_lauf()]);

        case 'lauf_ende':
            $lauf = preg_replace('/[^0-9a-f-]/', '', (string)($_POST['lauf'] ?? ''));
            $erg = bericht_senden($lauf, 'von Hand gestartet');
            antwort(['ok' => true, 'bericht' => $erg]);

        case 'planen':
            $zeit = str_replace('T', ' ', substr((string)($_POST['zeit'] ?? ''), 0, 16));
            $modus = ($_POST['modus'] ?? '') === 'alle' ? 'alle' : 'faellig';
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $zeit)) {
                antwort(['fehler' => 'Bitte Datum und Uhrzeit angeben.']);
            }
            if ($zeit < date('Y-m-d H:i')) {
                antwort(['fehler' => 'Der Zeitpunkt liegt in der Vergangenheit.']);
            }
            db()->prepare('INSERT INTO planung (zeit, modus, erstellt, absender) VALUES (?,?,?,?)')->execute([$zeit, $modus, date('Y-m-d H:i:s'), $K]);
            antwort(['ok' => true]);

        case 'plan_weg':
            db()->prepare("UPDATE planung SET status = 'abgebrochen' WHERE id = ? AND status IN ('geplant','laeuft') AND (lower(absender) = lower(?) OR ?)")
                ->execute([(int)$_POST['id'], ich(), ist_admin() ? 1 : 0]);
            antwort(['ok' => true]);

        case 'bericht_schalter':
            if (ist_admin()) {
                setting_set('bericht_an_absender', ($_POST['wert'] ?? '') === '1' ? '1' : '0');
            }
            antwort(['ok' => true]);

        case 'test':
            $e = empf_mit_recht((int)$_POST['id']);
            $an = trim((string)$_POST['an']);
            if (!filter_var($an, FILTER_VALIDATE_EMAIL)) {
                antwort(['fehler' => 'Bitte Empfänger und gültige Testadresse angeben.']);
            }
            try {
                mit_wiederholung(fn() => mail_senden($e, [$an]));
                log_eintrag((int)$e['id'], $an, 'test', 'ok', '', '', empf_kuerzel($e));
                antwort(['ok' => true]);
            } catch (Throwable $ex) {
                log_eintrag((int)$e['id'], $an, 'test', 'fehler', $ex->getMessage(), '', empf_kuerzel($e));
                antwort(['fehler' => $ex->getMessage()]);
            }

        case 'smtp_test':
            $st = db()->prepare('SELECT * FROM absender WHERE id = ?');
            $st->execute([(int)$_POST['id']]);
            $a = $st->fetch();
            if (!$a || (!ist_admin() && strcasecmp($a['kuerzel'], ich()) !== 0)) {
                antwort(['fehler' => 'Absender nicht gefunden']);
            }
            $smtp = new PHPMailer\PHPMailer\SMTP();
            $smtp->Timeout = 15;
            [$host0, $port, $sec] = smtp_absender($a);
            if ($host0 === '' || $host0 === 'smtp.example.de') {
                antwort(['fehler' => 'Bitte zuerst SMTP-Server eintragen und speichern.']);
            }
            $host = ($sec === 'ssl' ? 'ssl://' : '') . $host0;
            if (!$smtp->connect($host, $port)) {
                antwort(['fehler' => 'Server ' . $host0 . ':' . $port . ' nicht erreichbar.']);
            }
            $smtp->hello(gethostname() ?: 'localhost');
            if ($sec === 'tls' && (!$smtp->startTLS() || !$smtp->hello(gethostname() ?: 'localhost'))) {
                antwort(['fehler' => 'Verschlüsselung (STARTTLS) fehlgeschlagen.']);
            }
            $user = $a['smtp_user'] !== '' ? $a['smtp_user'] : $a['email'];
            if (!$smtp->authenticate($user, $a['smtp_pass'])) {
                $err = $smtp->getError();
                antwort(['fehler' => 'Anmeldung abgelehnt – Benutzer oder Passwort prüfen. ' . ($err['detail'] ?? '')]);
            }
            $smtp->quit();
            antwort(['ok' => true]);
    }
    antwort(['fehler' => 'Unbekannte Aktion'], 400);
} catch (Throwable $ex) {
    antwort(['fehler' => $ex->getMessage()], 500);
}
