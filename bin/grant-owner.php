<?php

declare(strict_types=1);

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;
use Fonitas\Platform\Identity\AccountRepository;
use Fonitas\Platform\Identity\Credentials;
use Fonitas\Platform\Installation\MySqlConnection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$email = Credentials::email($argv[1] ?? null);
if ($argc !== 2 || $email === null) {
    fwrite(STDERR, "Usage: php bin/grant-owner.php verified-email@example.com\n");
    exit(1);
}
try {
    Environment::load($root);
    RuntimeGate::assertAllowed($root);
    $repo = new AccountRepository(MySqlConnection::open());
    if (!$repo->promoteVerified($email)) {
        fwrite(STDERR, "No verified customer was promoted.\n");
        exit(1);
    }
    fwrite(STDOUT, "Verified account granted local owner role. Previous sessions invalidated.\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'Owner grant failed (' . get_class($e) . ").\n");
    exit(1);
}
