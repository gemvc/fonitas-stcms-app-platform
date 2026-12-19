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
    $config = RemoteConfig::load();
    $store = new BindingStore($root);
    $arg1 = $argv[1] ?? null;

    if ($argc === 2 && $arg1 === '--list') {
        $bindings = $store->loadAll($config);
        if ($bindings === []) {
            echo "No applications bound.\n";
        } else {
            foreach ($bindings as $binding) {
                echo $binding->applicationId . "\n";
            }
        }
        exit(0);
    }

    if ($argc === 3 && $arg1 === '--remove') {
        $target = $argv[2] ?? null;
        if (!Identifiers::uuid($target)) {
            throw new RuntimeException('Expected application UUID argument.');
        }
        $store->assertWritable();
        if (!$store->remove($config, $target)) {
            throw new RuntimeException('Application is not currently bound.');
        }
        echo "Application binding removed for " . $target . ". Local database records were preserved.\n";
        exit(0);
    }

    if ($argc !== 2 || !Identifiers::uuid($arg1)) {
        fwrite(STDERR, "Usage: php bin/fonitas-connect.php APPLICATION_UUID (key via stdin) | --list | --remove APPLICATION_UUID\n");
        exit(1);
    }
    $expected = $arg1;
    $existing = $store->load($config, $expected);
    $store->assertWritable();
    $key = trim((string) fgets(STDIN, 256));
    $client = new FonitasClient($config);
    $token = $client->activate($key);
    $application = $client->application($token);
    if ($application->id !== $expected) {
        throw new RuntimeException('Unexpected application.');
    }
    $store->upsert($config, new Binding($expected, $config->origin, $config->base, $token));
    $action = $existing !== null ? 'rotated' : 'saved';
    echo "Installation binding {$action} for " . $expected . ". Set private web-readable permissions before using commerce.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Connection failed. Check configuration, permissions, expected application and key validity. A consumed key must be reissued.\n");
    exit(1);
}
