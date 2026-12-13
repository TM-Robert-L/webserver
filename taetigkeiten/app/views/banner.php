<?php
defined('APP') or exit;
$f = banner_path();
if (!$f) { http_response_code(404); exit; }
$mime = (getimagesize($f)['mime'] ?? 'image/png');
header('Content-Type: ' . $mime);
header('Cache-Control: private, max-age=60');
readfile($f);
exit;
