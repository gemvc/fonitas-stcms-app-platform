<?php
declare(strict_types=1);

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

try {
    Environment::load($root);
    $manager = RuntimeGate::manager($root);
    $operation = $argv[1] ?? '';
    if ($operation === 'enroll' && ($argc === 2 || ($argc === 3 && $argv[2] === '--rotate'))) {
        // Read via STDIN, never a command-line argument, environment variable, URL or log.
        $key = trim((string) fgets(STDIN, 256));
        $ok = $manager->enroll($key, time(), $argc === 3);
    } elseif ($operation === 'refresh' && $argc === 2) {
        $ok = $manager->check(time(), true);
    } elseif ($operation === 'status' && $argc === 2) {
        $ok = $manager->check(time());
    } elseif ($operation === 'deactivate' && $argc === 2) {
        $ok = $manager->deactivate(time());
        fwrite($ok ? STDOUT : STDERR, $ok ? "Runtime license deactivated.\n" : "Runtime license deactivation failed or unsupported.\n");
        exit($ok ? 0 : 1);
    } else {
        fwrite(STDERR, "Usage: php bin/selfhosted-license.php enroll [--rotate] (key via stdin) | refresh | status | deactivate\n");
        exit(1);
    }
    fwrite($ok ? STDOUT : STDERR, $ok ? "Runtime license valid.\n" : "Runtime disabled. Check private configuration, DNS proof, current subscription or recover with refresh. Data retained.\n");
    exit($ok ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, "Runtime license unavailable. Check private configuration and entitlement. Data retained.\n");
    exit(1);
}
