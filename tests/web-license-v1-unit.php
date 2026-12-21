<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\RuntimeLicense\{
    Authority,
    LicenseFailure,
    RuntimeLicense,
    StateStore,
    WebLicenseCertificate,
};

$pass = 0;
$ok = static function (bool $cond, string $label) use (&$pass): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

$vectorsDir = __DIR__ . '/fixtures/web-license';

// 1. Official fonitas-web-license v1 SELFHOSTED_PLATFORM conformance vectors
$platform = json_decode((string) file_get_contents($vectorsDir . '/platform.json'), true, 32, JSON_THROW_ON_ERROR);
$ctx = $platform['context'];
$key = $platform['key'];

foreach ($platform['cases'] as $case) {
    $actual = WebLicenseCertificate::decide(
        $case['token'],
        $key,
        $ctx['scope'],
        $ctx['generation'],
        $ctx['lastIat'],
        $ctx['lastSeen'],
        $case['now'],
    );
    $ok($actual === $case['expected'], "platform vector '{$case['name']}': expected {$case['expected']}, got {$actual}");
}

// 2. Cross-profile separation: WEB_APPLICATION allow token MUST be rejected as 'profile' under SELFHOSTED_PLATFORM
$domain = json_decode((string) file_get_contents($vectorsDir . '/domain.json'), true, 32, JSON_THROW_ON_ERROR);
$domainAllow = null;
foreach ($domain['cases'] as $case) {
    if ($case['expected'] === 'allow') {
        $domainAllow = $case;
        break;
    }
}
$ok($domainAllow !== null, 'domain.json has allow vector');
$crossScope = $domain['context']['scope'];
unset($crossScope['application_id']);
$crossDecision = WebLicenseCertificate::decide(
    $domainAllow['token'],
    $domain['key'],
    $crossScope,
    $domain['context']['generation'],
    $domain['context']['lastIat'],
    $domain['context']['lastSeen'],
    $domainAllow['now'],
);
$ok($crossDecision === 'profile', "cross-profile WEB_APPLICATION rejected as profile (got {$crossDecision})");

// 3. Duplicate JSON keys & JWK private key rejection
$ok(WebLicenseCertificate::hasDuplicateJsonKeys('{"a":1,"a":2}') === true, 'duplicate top-level JSON key rejected');
$ok(WebLicenseCertificate::hasDuplicateJsonKeys('{"a":{"b":1,"b":2}}') === true, 'duplicate nested JSON key rejected');
$ok(WebLicenseCertificate::hasDuplicateJsonKeys('{"a":"b:b","c":{"a":1}}') === false, 'unique JSON keys allowed');

$privateJwkRejected = false;
try {
    $badJwk = $key;
    $badJwk['d'] = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    WebLicenseCertificate::publicKey($badJwk, $key['kid']);
} catch (LicenseFailure) {
    $privateJwkRejected = true;
}
$ok($privateJwkRejected, 'JWK with private key material (d) rejected');

// 4. Full RuntimeLicense web_v1 lifecycle (enroll -> cached check -> refresh -> deactivate)
$tmpRoot = sys_get_temp_dir() . '/fonitas-web-v1-' . bin2hex(random_bytes(4));
mkdir($tmpRoot . '/public', 0755, true);
mkdir($tmpRoot . '/private', 0700, true);

try {
    $kp = sodium_crypto_sign_keypair();
    $sk = sodium_crypto_sign_secretkey($kp);
    $pk = sodium_crypto_sign_publickey($kp);
    $b64u = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

    $kid = 'web-v1-key-01';
    $jwk = [
        'kty' => 'OKP',
        'crv' => 'Ed25519',
        'alg' => 'Ed25519',
        'use' => 'sig',
        'kid' => $kid,
        'x' => $b64u($pk),
    ];

    $issuer = 'https://api.fonitas.com';
    $origin = 'https://apps.example.org';
    $sub = '00000000-0000-4000-8000-000000000011';
    $installId = '00000000-0000-4000-8000-000000000033';
    $orgId = '00000000-0000-4000-8000-000000000044';
    $now = 1800000000;

    $sign = static function (array $claims, array $headerOverride = []) use ($b64u, $sk, $kid): string {
        $header = array_merge(['alg' => 'Ed25519', 'typ' => 'fonitas-web-license+jwt', 'kid' => $kid], $headerOverride);
        $input = $b64u(json_encode($header, JSON_THROW_ON_ERROR)) . '.' . $b64u(json_encode($claims, JSON_THROW_ON_ERROR));
        return $input . '.' . $b64u(sodium_crypto_sign_detached($input, $sk));
    };

    $makeClaims = static fn (int $iat, int $gen = 1): array => [
        'v' => 1,
        'iss' => $issuer,
        'aud' => WebLicenseCertificate::AUDIENCE,
        'purpose' => WebLicenseCertificate::PURPOSE,
        'binding' => WebLicenseCertificate::BINDING,
        'sub' => $sub,
        'installation_id' => $installId,
        'organization_id' => $orgId,
        'jti' => '00000000-0000-4000-8000-000000000055',
        'origin' => $origin,
        'generation' => $gen,
        'status' => 'ACTIVE',
        'iat' => $iat,
        'nbf' => $iat,
        'exp' => $iat + 86400,
        'valid_until' => $iat + 172800,
        'refresh_after' => $iat + 3600,
        'offline_grace_until' => $iat + 86400,
        'tier' => 'PRO',
        'features' => ['selfhosted', 'oem'],
    ];

    $fixture = new class ($jwk, $sign, $makeClaims, $now) implements Authority {
        public ?string $enrolledCred = null;
        public int $refreshCalls = 0;
        public int $deactivateCalls = 0;
        public bool $returnLegacyToken = false;

        public function __construct(
            private array $jwk,
            private \Closure $sign,
            private \Closure $makeClaims,
            public int $now,
        ) {
        }

        public function enroll(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $credential): string
        {
            if (!preg_match('/\A[A-Za-z0-9_-]{43}\z/', $credential)) {
                throw new LicenseFailure();
            }
            $this->enrolledCred = $credential;
            return ($this->sign)(($this->makeClaims)($this->now));
        }

        public function refresh(#[\SensitiveParameter] string $credential): string
        {
            $this->refreshCalls++;
            if ($credential !== $this->enrolledCred) {
                throw new LicenseFailure();
            }
            if ($this->returnLegacyToken) {
                return ($this->sign)(($this->makeClaims)($this->now), ['alg' => 'EdDSA', 'typ' => 'JWT']);
            }
            return ($this->sign)(($this->makeClaims)($this->now));
        }

        public function deactivate(#[\SensitiveParameter] string $credential): void
        {
            if ($credential !== $this->enrolledCred) {
                throw new LicenseFailure();
            }
            $this->deactivateCalls++;
        }

        public function jwk(string $kid): array
        {
            if ($kid !== $this->jwk['kid']) {
                throw new LicenseFailure();
            }
            return $this->jwk;
        }
    };

    $store = new StateStore($tmpRoot, $tmpRoot . '/private');
    $runtime = new RuntimeLicense($store, $fixture, $issuer, $origin, null, RuntimeLicense::PROTOCOL_WEB_V1, $installId);

    $ok($runtime->protocol() === RuntimeLicense::PROTOCOL_WEB_V1, 'runtime reports web_v1 protocol');
    $ok($runtime->enroll('web-enroll-key-123456', $now), 'web_v1 enroll succeeds');
    $ok($fixture->enrolledCred !== null && strlen($fixture->enrolledCred) === 43, 'web_v1 generated 43-char base64url runtime token');

    // Cached check before refresh_after makes zero network calls
    $ok($runtime->check($now + 100) && $fixture->refreshCalls === 0, 'web_v1 cached check uses zero network calls');

    // Refresh after refresh_after
    $fixture->now = $now + 3600;
    $ok($runtime->check($now + 3600) && $fixture->refreshCalls === 1, 'web_v1 refreshes at refresh_after');

    // Reject legacy EdDSA/JWT token on web_v1 runtime
    $fixture->returnLegacyToken = true;
    $fixture->now = $now + 7200;
    $ok(!$runtime->check($now + 7200), 'web_v1 rejects legacy EdDSA/JWT token');

    // Recover with valid web_v1 token
    $fixture->returnLegacyToken = false;
    $fixture->now = $now + 7300;
    $ok($runtime->check($now + 7300, true), 'web_v1 recovers with valid token');

    // Deactivate disables locally, calls authority deactivate, and erases credential
    $ok($runtime->deactivate($now + 7400) && $fixture->deactivateCalls === 1, 'web_v1 deactivate succeeds');
    $ok(!$runtime->check($now + 7401), 'deactivated web_v1 runtime denies execution');
    $finalState = $store->locked(static fn () => $store->read());
    $ok($finalState !== null && $finalState['credential'] === null && $finalState['denied'] === true, 'deactivation erases runtime credential');
} finally {
    @unlink($tmpRoot . '/private/runtime.json');
    @unlink($tmpRoot . '/private/runtime.json.lock');
    @rmdir($tmpRoot . '/private');
    @rmdir($tmpRoot . '/public');
    @rmdir($tmpRoot);
}

echo "OK: web-license-v1-unit ({$pass} assertions)\n";
