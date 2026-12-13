<?php
defined('APP') or exit;
if ($_SERVER['REQUEST_METHOD'] === 'POST') logout();
redirect('?p=login');
