<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';

if (!eingeloggt()) {
    http_response_code(403);
    exit;
}
$name = basename((string)($_GET['f'] ?? ''));
$pfad = data_dir() . '/bilder/' . $name;
if ($name === '' || !is_file($pfad)) {
    http_response_code(404);
    exit;
}
$info = @getimagesize($pfad);
header('Content-Type: ' . ($info['mime'] ?? 'application/octet-stream'));
header('Cache-Control: private, max-age=300');
readfile($pfad);
