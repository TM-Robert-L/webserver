<?php
// ============================================================
//  Rundmail – Einstellungen
//  Entweder hier eintragen ODER (Docker / QNAP Container Station)
//  als Umgebungsvariable in docker-compose.yml setzen.
//  Umgebungsvariablen haben Vorrang.
// ============================================================

$env = fn(string $k, $default) => (getenv($k) !== false && getenv($k) !== '') ? getenv($k) : $default;

return [
    // Passwort für die Anmeldung im Rundmail-System (bitte ändern!)
    'passwort' => $env('RUNDMAIL_PASSWORT', 'bitte-aendern'),

    // SMTP-Server eures Mail-Anbieters (steht in den Postfach-Einstellungen
    // eures Hosters, z. B. smtp.ionos.de, smtp.strato.de, w0123456.kasserver.com)
    'smtp_host'   => $env('SMTP_HOST', 'smtp.example.de'),
    'smtp_port'   => (int)$env('SMTP_PORT', 587),      // 587 = STARTTLS, 465 = SSL
    'smtp_secure' => $env('SMTP_SECURE', 'tls'),       // 'tls' (Port 587) oder 'ssl' (Port 465)

    // Pause beim Versenden: nach je X Mails Y Sekunden warten
    // (wie im Excel-Makro: 20 Mails, dann 90 Sekunden). Schützt vor Spam-Sperren.
    'pause_nach'     => (int)$env('PAUSE_NACH', 20),
    'pause_sekunden' => (int)$env('PAUSE_SEKUNDEN', 90),

    // Ordner für Datenbank, Anhänge und Bilder. Am sichersten außerhalb des
    // Web-Verzeichnisses. Im Docker-Container: /var/www/data
    'daten_ordner' => $env('RUNDMAIL_DATEN', __DIR__ . '/data'),
];
