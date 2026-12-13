<?php
define('APP', true);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

start_session();

$p = preg_replace('/[^a-z_]/', '', $_GET['p'] ?? 'tag');

if (!is_setup_done() && $p !== 'setup') redirect('?p=setup');

$public = ['login', 'setup'];
if (!in_array($p, $public, true)) require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') check_csrf();

$routes = [
    'login'         => 'views/login.php',
    'logout'        => 'views/logout.php',
    'setup'         => 'views/setup.php',
    'tag'           => 'views/tag.php',
    'monat'         => 'views/monat.php',
    'jahr'          => 'views/jahr.php',
    'nachweis'      => 'views/nachweis.php',
    'einstellungen' => 'views/einstellungen.php',
    'banner'        => 'views/banner.php',
    'export'        => 'views/export.php',
];
if (!isset($routes[$p])) { http_response_code(404); $p = 'tag'; }
require __DIR__ . '/' . $routes[$p];
