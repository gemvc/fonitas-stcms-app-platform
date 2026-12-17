<?php

declare(strict_types=1);

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

try {
    Environment::load($root);
    RuntimeGate::assertAllowed($root);
    $schema = new Schema(MySqlConnection::open(), $root);
    $schema->install();
    if (!$schema->isReady()) {
        throw new RuntimeException('Installation verification failed.');
    }
    fwrite(STDOUT, "Local schema ready.\n");
} catch (Throwable $error) {
    // Do not print connection strings, credentials or arbitrary exception messages.
    fwrite(STDERR, 'Installation failed (' . get_class($error) . "). Check configuration and migration state.\n");
    exit(1);
}
