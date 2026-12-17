<?php
declare(strict_types=1);

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;
use Fonitas\Platform\FonitasIntegration\{Binding, BindingStore, FonitasClient, Identifiers, RemoteConfig};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
try {
    Environment::load($root);
    RuntimeGate::assertAllowed($root);
    $expected = $argv[1] ?? null;
    if ($argc !== 2 || !Identifiers::uuid($expected)) {
        throw new RuntimeException('Expected application UUID argument.');
    }
    $config = RemoteConfig::load();
    $store = new BindingStore($root);
    $previous = $store->load($config);
    if ($previous !== null && $previous->applicationId !== $expected) {
        throw new RuntimeException('Rebinding to a different application is prohibited.');
    }
    $store->assertWritable();
    $key = trim((string) fgets(STDIN, 256));
    $client = new FonitasClient($config);
    $token = $client->activate($key);
    $application = $client->application($token);
    if ($application->id !== $expected) {
        throw new RuntimeException('Unexpected application.');
    }
    $store->save(new Binding($expected, $config->origin, $config->base, $token));
    echo "Installation binding saved for " . $expected . ". Set private web-readable permissions before using commerce.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Connection failed. Check configuration, permissions, expected application and key validity. A consumed key must be reissued.\n");
    exit(1);
}
