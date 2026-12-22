<?php
declare(strict_types=1);

use Fonitas\Platform\RuntimeLicense\{Authority, Certificate, LicenseFailure, RuntimeLicense, StateStore};

// The license protocol itself needs only core PHP + sodium; test it without any network.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Fonitas\\Platform\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
const ISSUER = 'https://api.fonitas.com';
const ORIGIN = 'https://panel.example.com';
const NOW = 1800000000;
const KEY = 'fsh_e_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function ok(bool $value, string $test): void
{
    if (!$value) {
        throw new RuntimeException('Failed: ' . $test);
    }
    echo "PASS: $test\n";
}
function rejected(callable $fn, string $test): void
{
    try { $fn(); } catch (LicenseFailure) { ok(true, $test); return; }
    throw new RuntimeException('Expected rejection: ' . $test);
}
function b64(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }

final class Fixture implements Authority
{
    public int $now = NOW;
    public int $validUntil = NOW + 1000000;
    public int $generation = 1;
    public string $mode = 'online';
    public array $override = [];
    public ?string $credential = null;
    public bool $lostResponse = false;
    public int $calls = 0;
    public array $key;
    private string $secret;

    public function __construct() { $this->rotateSigningKey(); }
    public function rotateSigningKey(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $raw = sodium_crypto_sign_publickey($pair);
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->key = ['kty'=>'OKP','crv'=>'Ed25519','alg'=>'EdDSA','use'=>'sig','kid'=>substr(hash('sha256',$raw),0,16),'x'=>b64($raw)];
    }
    public function token(array $override = []): string
    {
        $exp = min($this->now + 86400, $this->validUntil);
        $c = array_replace([
            'iss'=>ISSUER,'aud'=>Certificate::AUDIENCE,'purpose'=>'SELFHOSTED_PLATFORM','origin'=>ORIGIN,
            'sub'=>'0194e8b0-0000-7000-8000-000000000001','installation_id'=>'0194e8b0-0000-7000-8000-000000000002',
            'organization_id'=>'0194e8b0-0000-7000-8000-000000000003','jti'=>'0194e8b0-0000-7000-8000-000000000004',
            'kid'=>$this->key['kid'],'status'=>'TRIAL','generation'=>$this->generation,
            'iat'=>$this->now,'nbf'=>$this->now,'valid_until'=>$this->validUntil,'exp'=>$exp,'offline_grace_until'=>$exp,
            'refresh_after'=>min($this->now+3600,$exp),
        ], $override);
        $input = b64(json_encode(['typ'=>'JWT','alg'=>'EdDSA','kid'=>$this->key['kid']], JSON_THROW_ON_ERROR)) . '.' . b64(json_encode($c, JSON_THROW_ON_ERROR));
        return $input . '.' . b64(sodium_crypto_sign_detached($input, $this->secret));
    }
    public function enroll(string $key, string $credential): string
    {
        if ($key !== KEY) { throw new LicenseFailure(); }
        $this->credential = $credential;
        if ($this->lostResponse) { throw new LicenseFailure(true); }
        return $this->token($this->override);
    }
    public function refresh(string $credential): string
    {
        ++$this->calls;
        if ($this->mode === 'offline') { throw new LicenseFailure(true); }
        if ($this->mode === 'denied' || $credential !== $this->credential) { throw new LicenseFailure(); }
        return $this->token($this->override);
    }
    public function jwk(string $kid): array
    {
        if ($kid !== $this->key['kid']) { throw new LicenseFailure(); }
        return $this->key;
    }
}

$root = sys_get_temp_dir() . '/fonitas-runtime-test-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root . '/public', 0700);
mkdir($root . '/private', 0700);
file_put_contents($root . '/customers-preserved', 'data');
$store = new StateStore($root, $root . '/private');
$fixture = new Fixture();
$runtime = new RuntimeLicense($store, $fixture, ISSUER, ORIGIN);
try {
    ok(!$runtime->check(NOW), 'missing license disables runtime');
    ok($runtime->enroll(KEY, NOW), 'enroll generates durable runtime credential');
    $state = $store->locked(fn () => $store->read());
    ok($state['credential'] === $fixture->credential && !str_contains(json_encode($state), KEY), 'runtime credential persisted; enrollment secret not retained');
    ok((fileperms($root . '/private/runtime.json') & 0077) === 0, 'state file is private');
    $token = $state['certificate'];
    $jwk = $state['jwk'];
    ok(Certificate::verify($token, $jwk, ISSUER, ORIGIN, NOW)['exp'] === NOW + 86400, 'signed 24-hour absolute cutoff');
    foreach (['aud'=>'buyer','purpose'=>'SALE','iss'=>'https://wrong.test','origin'=>'https://other.example.com','status'=>'EXPIRED','exp'=>NOW+86401,'offline_grace_until'=>NOW+86401,'refresh_after'=>NOW+3601,'nbf'=>NOW+1,'generation'=>0] as $name=>$value) {
        rejected(fn () => Certificate::verify($fixture->token([$name=>$value]), $jwk, ISSUER, ORIGIN, NOW), "invalid $name rejected");
    }
    $parts = explode('.', $token);
    $parts[2] = ($parts[2][0] === 'A' ? 'B' : 'A') . substr($parts[2], 1);
    rejected(fn () => Certificate::verify(implode('.', $parts), $jwk, ISSUER, ORIGIN, NOW), 'tampered signature rejected');
    $badKey = $jwk; $badKey['x'] = b64(random_bytes(32));
    rejected(fn () => Certificate::verify($token, $badKey, ISSUER, ORIGIN, NOW), 'key ID mismatch rejected');
    ok($runtime->check(NOW+1) && $fixture->calls === 0, 'cached valid certificate no network before refresh time');
    $fixture->mode = 'offline';
    ok($runtime->check(NOW+3600), 'temporary outage inside grace allowed');
    ok($runtime->check(NOW+3601) && $fixture->calls === 1, 'retry throttled without extending grace');
    ok((new RuntimeLicense($store,$fixture,ISSUER,ORIGIN))->check(NOW+86399), 'offline validity survives restart');
    ok(!$runtime->check(NOW+86400), 'exact 24-hour cutoff disables');
    ok(!$runtime->check(NOW+86399), 'clock rollback cannot restore access');
    $fixture->mode = 'online'; $fixture->now = NOW+86460;
    ok($runtime->check($fixture->now, true), 'verified renewal recovers without reinstall');
    $fixture->mode = 'denied'; $fixture->now++;
    ok(!$runtime->check($fixture->now, true), 'definitive denial immediately disables');
    $fixture->mode = 'offline'; $fixture->now++;
    ok(!$runtime->check($fixture->now, true), 'outage after denial never re-enables old certificate');
    $fixture->mode = 'online'; $fixture->now++;
    $fixture->rotateSigningKey();
    ok($runtime->check($fixture->now, true), 'new signing key from authority and valid renewal recover');
    ok(!(new RuntimeLicense($store,$fixture,ISSUER,'https://foreign.example.com'))->check($fixture->now), 'foreign origin denied');
    $fixture->override = ['installation_id'=>'0194e8b0-0000-7000-8000-000000000005']; $fixture->now++;
    ok(!$runtime->check($fixture->now, true), 'foreign installation subject denied');
    $fixture->override = []; $fixture->now++;
    $fixture->validUntil = $fixture->now+50;
    ok($runtime->check($fixture->now, true), 'short remaining paid/trial period accepted');
    $fixture->mode = 'offline';
    ok($runtime->check($fixture->validUntil-1), 'grace capped at entitlement');
    ok(!$runtime->check($fixture->validUntil), 'no additional grace past subscription');
    $fixture->now = $fixture->validUntil+1; $fixture->validUntil = $fixture->now+100000; $fixture->mode='online';
    $fixture->generation=2; $fixture->lostResponse=true;
    ok($runtime->enroll(KEY, $fixture->now, true), 'rotation after lost enrollment response recovers with saved credential');
    $state = $store->locked(fn () => $store->read());
    ok($state['generation'] === 2 && $state['credential'] === $fixture->credential, 'generation and new credential stored');
    $fixture->now++;
    $fixture->override=['generation'=>1];
    ok(!$runtime->check($fixture->now,true), 'prior credential generation cannot re-enable');
    $fixture->override=[];
    ok(file_get_contents($root . '/customers-preserved') === 'data', 'no customer data deleted');
    // Simulate a network request crossing the exact cutoff while waiting for the authority.
    mkdir($root . '/clock-test', 0700);
    $clockStore = new StateStore($root, $root . '/clock-test');
    $clockFixture = new Fixture();
    $clockFixture->validUntil = NOW + 5;
    $observed = NOW; $observations = [];
    $clockRuntime = new RuntimeLicense($clockStore, $clockFixture, ISSUER, ORIGIN,
        static function () use (&$observed, &$observations): int { return $observations === [] ? $observed : array_shift($observations); });
    ok($clockRuntime->enroll(KEY, NOW), 'clock-injected enrollment');
    $clockFixture->mode = 'offline';
    $observations = [NOW+4, NOW+5]; $observed = NOW+5;
    ok(!$clockRuntime->check(NOW + 4, true), 'wall-clock cutoff during request cannot be bypassed');
    foreach (glob($root . '/clock-test/*') ?: [] as $file) { unlink($file); }
    rmdir($root . '/clock-test');

    // PERF-02: lock-free fast path, 300s throttled heartbeat, and non-blocking contention.
    mkdir($root . '/perf-test', 0700);
    $perfStore = new StateStore($root, $root . '/perf-test');
    $perfFixture = new Fixture();
    $perfRuntime = new RuntimeLicense($perfStore, $perfFixture, ISSUER, ORIGIN);
    ok($perfRuntime->enroll(KEY, NOW), 'perf-test enrollment');
    // Hold an exclusive lock in a separate file descriptor to simulate another concurrent worker.
    $externalLock = fopen($root . '/perf-test/runtime.json.lock', 'c+b');
    ok(is_resource($externalLock) && flock($externalLock, LOCK_EX | LOCK_NB), 'external exclusive lock acquired');
    try {
        // Fast path must succeed lock-free even while LOCK_EX is held by another worker, with 0 disk writes inside 300s.
        ok($perfRuntime->check(NOW + 10) === true, 'lock-free fast path succeeds under concurrent LOCK_EX');
        ok($perfStore->read()['last_seen'] === NOW, 'no disk write inside HEARTBEAT_INTERVAL_SECONDS');
        // Heartbeat due (>= 300s) must skip non-blocking write cleanly without hanging when lock is busy.
        ok($perfRuntime->check(NOW + RuntimeLicense::HEARTBEAT_INTERVAL_SECONDS) === true, 'heartbeat skips non-blocking write when lock is busy');
        ok($perfStore->read()['last_seen'] === NOW, 'busy lock prevented heartbeat write without blocking request');
    } finally {
        flock($externalLock, LOCK_UN);
        fclose($externalLock);
    }
    // Once lock is free, heartbeat persists last_seen cleanly.
    ok($perfRuntime->check(NOW + RuntimeLicense::HEARTBEAT_INTERVAL_SECONDS) === true, 'heartbeat persists when lock is free');
    ok($perfStore->read()['last_seen'] === NOW + RuntimeLicense::HEARTBEAT_INTERVAL_SECONDS, 'last_seen updated after heartbeat interval');
    // Clock rollback below persisted heartbeat immediately fails closed.
    ok($perfRuntime->check(NOW + RuntimeLicense::HEARTBEAT_INTERVAL_SECONDS - 1) === false, 'clock rollback below persisted heartbeat fails closed');
    foreach (glob($root . '/perf-test/*') ?: [] as $file) { unlink($file); }
    rmdir($root . '/perf-test');

    rejected(fn () => new StateStore($root,$root.'/public'), 'public state directory rejected');
    chmod($root . '/private/runtime.json', 0644);
    rejected(fn () => $store->locked(fn () => $store->read()), 'world-readable state rejected');
    chmod($root . '/private/runtime.json', 0600);
    file_put_contents($root.'/private/runtime.json','{corrupt');
    rejected(fn () => $runtime->check($fixture->now), 'corrupt state fails closed');
} finally {
    foreach (glob($root . '/private/*') ?: [] as $file) { unlink($file); }
    unlink($root . '/customers-preserved');
    rmdir($root . '/private'); rmdir($root . '/public'); rmdir($root);
}
