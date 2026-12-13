<?php
// Zeitsteuerung für Rundmail: wird im Container jede Minute aufgerufen
// (siehe docker-compose.yml). Im Browser nicht aufrufbar.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/lib/app.php';

$lock = fopen(data_dir() . '/zeitsteuerung.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);   // läuft schon (z. B. langer Versand mit Pausen)
}
planung_abarbeiten(function (string $t) {
    echo date('Y-m-d H:i:s') . ' ' . $t . "\n";
});
flock($lock, LOCK_UN);
