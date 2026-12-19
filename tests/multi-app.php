<?php

declare(strict_types=1);

use Fonitas\Platform\CustomerDashboard\CommerceController;
use Fonitas\Platform\FonitasIntegration\{Binding, BindingStore, ContractError, RemoteConfig};

// Standalone unit test (no Composer network required).
spl_autoload_register(static function (string $class): void {
    $prefix = 'Fonitas\\Platform\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

function assertTrue(bool $cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException('Multi-app assertion failed: ' . $label);
    }
    echo "PASS: {$label}\n";
}

function assertThrows(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (ContractError) {
        echo "PASS: {$label}\n";
        return;
    }
    throw new RuntimeException('Expected ContractError: ' . $label);
}

$root = sys_get_temp_dir() . '/fonitas-multiapp-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true);
mkdir($root . '/var', 0700, true);

try {
    putenv('FONITAS_ENV=production');
    putenv('API_BASE_URL=https://api.fonitas.com/api/v1');
    putenv('APP_PUBLIC_URL=https://studio.example.com');
    putenv('FONITAS_BINDING_FILE=' . $root . '/var/fonitas-binding.json');

    $config = RemoteConfig::load();
    $store = new BindingStore($root);

    $app1 = '11111111-1111-4111-8111-111111111111';
    $app2 = '22222222-2222-4222-8222-222222222222';
    $app3 = '33333333-3333-4333-8333-333333333333';
    $tok1 = 'fpi_' . str_repeat('a', 64);
    $tok1Rotated = 'fpi_' . str_repeat('b', 64);
    $tok2 = 'fpi_' . str_repeat('c', 64);

    // 1. Empty store returns [] / null.
    assertTrue($store->loadAll($config) === [], 'empty store returns []');
    assertTrue($store->load($config) === null, 'empty store load() returns null');

    // 2. Backward compatibility with v1 single-app binding file.
    $v1 = json_encode([
        'application_id' => $app1,
        'origin' => $config->origin,
        'api_base' => $config->base,
        'token' => $tok1,
    ], JSON_THROW_ON_ERROR);
    file_put_contents($root . '/var/fonitas-binding.json', $v1);
    chmod($root . '/var/fonitas-binding.json', 0600);
    $loadedV1 = $store->loadAll($config);
    assertTrue(count($loadedV1) === 1 && $loadedV1[0]->applicationId === $app1 && $loadedV1[0]->token === $tok1, 'v1 single-app file loads cleanly');
    assertTrue($store->load($config)?->applicationId === $app1, 'v1 load() returns sole binding');

    // 3. Upsert a second app upgrades cleanly to v2 without losing app1.
    $store->upsert($config, new Binding($app2, $config->origin, $config->base, $tok2));
    $all = $store->loadAll($config);
    assertTrue(count($all) === 2, 'upsert adds second app');
    assertTrue($store->load($config, $app1)?->token === $tok1, 'app1 token preserved after adding app2');
    assertTrue($store->load($config, $app2)?->token === $tok2, 'app2 token loaded by UUID');
    assertTrue($store->load($config) === null, 'load() without UUID returns null when multiple apps bound');
    assertTrue($store->load($config, $app3) === null, 'unbound app returns null');

    // 4. Rotate app1 token via upsert without touching app2.
    $store->upsert($config, new Binding($app1, $config->origin, $config->base, $tok1Rotated));
    assertTrue(count($store->loadAll($config)) === 2, 'rotation keeps 2 apps');
    assertTrue($store->load($config, $app1)?->token === $tok1Rotated, 'app1 token rotated');
    assertTrue($store->load($config, $app2)?->token === $tok2, 'app2 token untouched during app1 rotation');

    // 5. Remove app1 leaves app2 as sole app.
    assertTrue($store->remove($config, $app1) === true, 'remove app1 succeeds');
    assertTrue($store->remove($config, $app1) === false, 'removing absent app returns false');
    assertTrue(count($store->loadAll($config)) === 1, '1 app remains after removal');
    assertTrue($store->load($config)?->applicationId === $app2, 'load() returns remaining sole app');

    // 6. Reject duplicate application_id in v2 file.
    $dup = json_encode([
        'version' => 2,
        'origin' => $config->origin,
        'api_base' => $config->base,
        'applications' => [
            ['application_id' => $app1, 'token' => $tok1],
            ['application_id' => $app1, 'token' => $tok2],
        ],
    ], JSON_THROW_ON_ERROR);
    file_put_contents($root . '/var/fonitas-binding.json', $dup);
    chmod($root . '/var/fonitas-binding.json', 0600);
    assertThrows(static fn () => $store->loadAll($config), 'duplicate application_id rejected');

    // 7. Reject wrong origin in v2 file.
    $wrongOrigin = json_encode([
        'version' => 2,
        'origin' => 'https://other.example.com',
        'api_base' => $config->base,
        'applications' => [['application_id' => $app1, 'token' => $tok1]],
    ], JSON_THROW_ON_ERROR);
    file_put_contents($root . '/var/fonitas-binding.json', $wrongOrigin);
    chmod($root . '/var/fonitas-binding.json', 0600);
    assertThrows(static fn () => $store->loadAll($config), 'mismatched origin rejected');

    // 8. CommerceController routing for single-app and app-scoped routes.
    assertTrue(CommerceController::route('/en/shop') === ['en', 'shop', null], 'route /en/shop');
    assertTrue(CommerceController::route('/de/shop/' . $app2) === ['de', 'shop', $app2], 'route /de/shop/{uuid}');
    assertTrue(CommerceController::route('/en/shop/' . $app2 . '/checkout') === ['en', 'shop/checkout', $app2], 'route /en/shop/{uuid}/checkout');
    assertTrue(CommerceController::allowsPost('/en/shop/' . $app2 . '/checkout') === true, 'allowsPost app-scoped checkout');
    assertTrue(CommerceController::allowsPost('/en/shop/' . $app2) === false, 'disallows POST on app-scoped shop GET');
    assertTrue(CommerceController::route('/en/shop/not-a-uuid') === null, 'rejects invalid app UUID route');
} finally {
    foreach ([$root . '/var/fonitas-binding.json', $root . '/var', $root . '/public', $root] as $p) {
        if (is_file($p) || is_link($p)) {
            @unlink($p);
        } elseif (is_dir($p)) {
            @rmdir($p);
        }
    }
}
echo "All multi-app unit tests passed.\n";
