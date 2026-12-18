<?php
declare(strict_types=1);

// CLI-only request harness; never shipped in the generated installer or package.
if (PHP_SAPI !== 'cli' || $argc !== 4) {
    exit(1);
}
$script = $argv[1];
$mode = $argv[2];
$origin = $argv[3];
$_SERVER = [
    'HTTPS' => 'on', 'HTTP_HOST' => substr($origin, 8), 'QUERY_STRING' => '',
    'REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => $origin,
    'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    'DOCUMENT_ROOT' => dirname($script),
];
$_POST = ['setup_token' => str_repeat('a', 64)];
switch ($mode) {
    case 'get': $_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = []; break;
    case 'wrong-token': $_POST['setup_token'] = str_repeat('b', 64); break;
    case 'foreign-origin': $_SERVER['HTTP_ORIGIN'] = 'https://foreign.example.test'; break;
    case 'foreign-host': $_SERVER['HTTP_HOST'] = 'foreign.example.test'; break;
    case 'query': $_SERVER['QUERY_STRING'] = 'token=ignored'; break;
    case 'http': $_SERVER['HTTPS'] = 'off'; $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https'; break;
    case 'extra-field': $_POST['release_base'] = 'https://foreign.example.test'; break;
    case 'check-host': $_POST['action'] = 'check-host'; break;
    case 'check-host-bad-token': $_POST['action'] = 'check-host'; $_POST['setup_token'] = str_repeat('b', 64); break;
    case 'check-host-extra': $_POST['action'] = 'check-host'; $_POST['path'] = '/tmp'; break;
    case 'check-host-foreign': $_POST['action'] = 'check-host'; $_SERVER['HTTP_ORIGIN'] = 'https://foreign.example.test'; break;
    case 'valid': break;
    default: exit(1);
}
require $script;
echo "\nSTATUS=" . http_response_code() . "\n";
