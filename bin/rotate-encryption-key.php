#!/usr/bin/env php
<?php

declare(strict_types=1);

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Security\{DataCipher, KeyRotator};

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Environment::load($root);

$args = array_slice($argv ?? [], 1);
$dryRun = in_array('--dry-run', $args, true);
$dbOnly = in_array('--db-only', $args, true);
$filesOnly = in_array('--files-only', $args, true);

if ($dbOnly && $filesOnly) {
    fwrite(STDERR, "ERROR: --db-only and --files-only cannot be combined.\n");
    exit(2);
}

try {
    $cipher = DataCipher::fromEnvironment();
    if (!$cipher->isEnabled()) {
        fwrite(STDERR, "ERROR: APP_ENCRYPTION_KEY is not set. Generate one with:\n");
        fwrite(STDERR, "  php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'\n");
        exit(2);
    }

    $rotator = new KeyRotator($cipher);
    $result = [
        'active_key_id' => $cipher->activeKeyId(),
        'dry_run' => $dryRun,
    ];

    if (!$filesOnly) {
        $pdo = MySqlConnection::open();
        $result['database'] = $rotator->rotateDatabase($pdo, $dryRun);
    }
    if (!$dbOnly) {
        $result['files'] = $rotator->rotateFiles($root, $dryRun);
    }

    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
