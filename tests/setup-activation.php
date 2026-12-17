<?php
declare(strict_types=1);

use Fonitas\Installer\SetupActivation;
use Fonitas\Platform\RuntimeLicense\Authority;
use Fonitas\Platform\RuntimeLicense\LicenseFailure;
use Fonitas\Platform\RuntimeLicense\RuntimeLicense;
use Fonitas\Platform\RuntimeLicense\StateStore;

require dirname(__DIR__) . '/installer/BrowserSetup.php';
require dirname(__DIR__) . '/installer/SetupActivation.php';
$private = $argv[1];
$stage = json_decode(file_get_contents($private . '/staged.json'), true, 16, JSON_THROW_ON_ERROR);
$root = $private . '/' . $stage['root'];
require $root . '/vendor/autoload.php';

$config = ['origin' => $stage['origin'], 'release_base' => 'https://unused.example.test/releases',
    'version' => $stage['version'], 'commit' => $stage['commit'],
    'public_key' => str_repeat('0', 64), 'setup_hash' => hash('sha256', str_repeat('a', 64))];
$form = ['action' => 'activate', 'setup_token' => str_repeat('a', 64), 'enrollment_key' => 'fsh_e_' . str_repeat('b', 64),
    'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => 'fonitas', 'db_user' => 'fonitas_runtime',
    'db_password' => 'runtime$"secret', 'migration_user' => 'fonitas_migrator', 'migration_password' => 'fixture-migrator',
    'db_ssl_ca' => '', 'mail_from' => 'accounts@example.test', 'mailer_dsn' => 'smtps://account:password@example.test:465'];
$authority = new class($config['origin']) implements Authority {
    public bool $enabled = false;
    public ?string $credential = null;
    private string $pair;
    private string $public;
    private string $kid;

    public function __construct(private string $origin)
    {
        $this->pair = sodium_crypto_sign_seed_keypair(hash('sha256', 'activation CI fixture only', true));
        $this->public = sodium_crypto_sign_publickey($this->pair);
        $this->kid = substr(hash('sha256', $this->public), 0, 16);
    }

    private function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public function enroll(string $key, string $credential): string
    {
        $this->credential = $credential;
        return $this->refresh($credential);
    }

    public function refresh(string $credential): string
    {
        if (!$this->enabled || $this->credential !== $credential) {
            throw new LicenseFailure();
        }
        $now = time();
        $header = $this->encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $this->kid], JSON_THROW_ON_ERROR));
        $body = $this->encode(json_encode([
            'iss' => 'https://api.fonitas.com', 'aud' => 'fonitas-selfhosted-runtime', 'purpose' => 'SELFHOSTED_PLATFORM',
            'origin' => $this->origin, 'kid' => $this->kid, 'status' => 'TRIAL',
            'sub' => '11111111-1111-4111-8111-111111111111', 'installation_id' => '22222222-2222-4222-8222-222222222222',
            'organization_id' => '33333333-3333-4333-8333-333333333333', 'jti' => '44444444-4444-4444-8444-444444444444',
            'iat' => $now, 'nbf' => $now, 'exp' => $now + 86400, 'valid_until' => $now + 172800,
            'offline_grace_until' => $now + 86400, 'refresh_after' => $now + 3600, 'generation' => 1,
        ], JSON_THROW_ON_ERROR));
        return $header . '.' . $body . '.' . $this->encode(sodium_crypto_sign_detached(
            $header . '.' . $body, sodium_crypto_sign_secretkey($this->pair)
        ));
    }

    public function jwk(string $kid): array
    {
        return ['kty' => 'OKP', 'crv' => 'Ed25519', 'alg' => 'EdDSA', 'use' => 'sig', 'kid' => $this->kid, 'x' => $this->encode($this->public)];
    }
};
$factory = static fn (string $path, string $origin): RuntimeLicense => new RuntimeLicense(
    new StateStore($path, $path . '/var/runtime-license'), $authority, 'https://api.fonitas.com', $origin
);

$reject = static function (callable $call, string $expected): void {
    try {
        $call();
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), $expected)) {
            throw new RuntimeException('Unexpected rejection for ' . $expected, 0, $e);
        }
        echo "PASS: $expected\n";
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $expected);
};
$db = \Fonitas\Platform\Installation\MySqlConnection::openWith('localhost', '3306', 'fonitas', 'fonitas_migrator', 'fixture-migrator', '');
$db->exec('CREATE TABLE unrelated_customer_data (value VARCHAR(40))');
$db->exec("INSERT INTO unrelated_customer_data VALUES ('preserve')");
$reject(fn () => SetupActivation::activate($config, $private, $form, $factory), 'empty database');
if ($db->query('SELECT value FROM unrelated_customer_data')->fetchColumn() !== 'preserve' || file_exists($root . '/.env')) {
    throw new RuntimeException('Existing data or config changed.');
}
// Cleanup only the deliberately created disposable test table.
$db->exec('DROP TABLE unrelated_customer_data');
$bad = $form;
$bad['setup_token'] = str_repeat('c', 64);
$reject(fn () => SetupActivation::activate($config, $private, $bad, $factory), 'Invalid setup state');
$bad = $form;
$bad['mailer_dsn'] = 'smtp://insecure.example.test';
$reject(fn () => SetupActivation::activate($config, $private, $bad, $factory), 'Invalid SMTP configuration');
if (file_exists($root . '/.env')) {
    throw new RuntimeException('Invalid config persisted.');
}
$reject(fn () => SetupActivation::activate($config, $private, $form, $factory), 'Runtime license enrollment or recovery failed');
if ($db->query('SHOW FULL TABLES')->fetchAll() !== [] || !is_file($private . '/activation.json')
    || file_exists($private . '/activated.json')) {
    throw new RuntimeException('Denied license allowed migration or completion.');
}
$env = file_get_contents($root . '/.env');
if ((fileperms($root . '/.env') & 0777) !== 0600 || str_contains($env, $form['migration_password'])
    || str_contains($env, $form['enrollment_key']) || str_contains($env, $form['setup_token'])) {
    throw new RuntimeException('Setup credentials leaked to runtime configuration.');
}
$bad = $form;
$bad['db_name'] = 'other_db';
$reject(fn () => SetupActivation::activate($config, $private, $bad, $factory), 'cannot be overwritten');
$authority->enabled = true;
$form['enrollment_key'] = ''; // recover with the already persisted runtime credential; no new enrollment key.
$public = SetupActivation::activate($config, $private, $form, $factory);
if ($public !== $root . '/public' || !is_file($private . '/activated.json')
    || !(new \Fonitas\Platform\Installation\Schema($db, $root))->isReady()
    || $db->query('SELECT COUNT(*) FROM platform_setup_reservation')->fetchColumn() != 1
    || \Fonitas\Platform\Configuration\Environment::value('DB_PASSWORD') !== $form['db_password']) {
    throw new RuntimeException('Setup completion or configuration failed.');
}
$db->exec('CREATE TABLE unrelated_customer_data (value VARCHAR(40))');
$db->exec("INSERT INTO unrelated_customer_data VALUES ('preserve after completion')");
$reject(fn () => SetupActivation::activate($config, $private, $form, $factory), 'already completed');
if ($db->query('SELECT value FROM unrelated_customer_data')->fetchColumn() !== 'preserve after completion') {
    throw new RuntimeException('Replay changed stored customer data.');
}
echo "PASS: real MySQL migration with signed recovery, private runtime credentials and replay protection\n";
