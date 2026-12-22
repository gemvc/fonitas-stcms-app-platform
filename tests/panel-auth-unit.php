<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Identity\{Account, Role};
use Fonitas\Platform\PanelAuth\{PanelAssertionVerifier, PanelPrincipal, PanelRole, SupportScope};

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

$b64u = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

$keypair = sodium_crypto_sign_keypair();
$pub = sodium_crypto_sign_publickey($keypair);
$sec = sodium_crypto_sign_secretkey($keypair);
$kid = 'panel-key-1';
$jwk = ['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => $kid, 'x' => $b64u($pub)];

$sign = static function (array $claims, ?array $headerOverride = null) use ($b64u, $sec, $kid): string {
    $header = $headerOverride ?? ['alg' => 'Ed25519', 'typ' => PanelAssertionVerifier::TOKEN_TYPE, 'kid' => $kid];
    $h = $b64u(json_encode($header, JSON_THROW_ON_ERROR));
    $p = $b64u(json_encode($claims, JSON_THROW_ON_ERROR));
    $sig = sodium_crypto_sign_detached($h . '.' . $p, $sec);
    return $h . '.' . $p . '.' . $b64u($sig);
};

$issuer = 'https://api.fonitas.com';
$origin = 'https://studio.example.com';
$instId = '11111111-1111-4111-8111-111111111111';
$orgId = '22222222-2222-4222-8222-222222222222';
$userId = '33333333-3333-4333-8333-333333333333';
$appA = '44444444-4444-4444-8444-444444444444';
$appB = '55555555-5555-4555-8555-555555555555';
$now = 1798000000;

$baseClaims = [
    'iss' => $issuer,
    'aud' => PanelAssertionVerifier::AUDIENCE,
    'sub' => $userId,
    'org_id' => $orgId,
    'installation_id' => $instId,
    'origin' => $origin,
    'email' => 'Admin@Example.com',
    'name' => 'Lead Admin',
    'active' => true,
    'roles' => ['PANEL_ADMIN'],
    'support_scope' => 'ALL_APPS',
    'allowed_application_ids' => [],
    'iat' => $now - 10,
    'nbf' => $now - 10,
    'recheck_after' => $now + 290,
    'exp' => $now - 10 + 86400,
];

// 1. Valid PANEL_ADMIN assertion
$admin = PanelAssertionVerifier::verify($sign($baseClaims), $jwk, $issuer, $origin, $instId, $now);
$check($admin->isAdmin(), 'PANEL_ADMIN has isAdmin()');
$check($admin->canManageContent() && $admin->canManageFinance() && $admin->canManageSystem(), 'PANEL_ADMIN has full capabilities');
$check($admin->canManageSupport($appA) && $admin->canManageSupport(null), 'PANEL_ADMIN has unrestricted support access');
$check($admin->allowedSupportApplicationIds() === null, 'PANEL_ADMIN support app filter is null (unrestricted)');
$check($admin->email === 'admin@example.com', 'email normalized lowercase');
$check(!$admin->needsOnlineRecheck($now) && $admin->needsOnlineRecheck($now + 300), 'recheck_after drives 5-minute online recheck');
$check(!$admin->isExpired($now) && $admin->isExpired($now + 86400), '24h offline grace expires cleanly');

// 2. PANEL_CONTENT role isolation
$content = PanelAssertionVerifier::verify(
    $sign(['roles' => ['PANEL_CONTENT']] + $baseClaims),
    $jwk,
    $issuer,
    $origin,
    $instId,
    $now,
);
$check(!$content->isAdmin() && $content->canManageContent(), 'PANEL_CONTENT can manage content');
$check(!$content->canManageFinance() && !$content->canManageSystem() && !$content->canManageSupport($appA), 'PANEL_CONTENT cannot access finance, system, or support');
$check($content->allowedSupportApplicationIds() === [], 'PANEL_CONTENT gets empty support app list');

// 3. PANEL_FINANCE role isolation
$finance = PanelAssertionVerifier::verify(
    $sign(['roles' => ['PANEL_FINANCE']] + $baseClaims),
    $jwk,
    $issuer,
    $origin,
    $instId,
    $now,
);
$check(!$finance->isAdmin() && $finance->canManageFinance(), 'PANEL_FINANCE can manage finance');
$check(!$finance->canManageContent() && !$finance->canManageSystem() && !$finance->canManageSupport($appA), 'PANEL_FINANCE cannot access content, system, or support');

// 4. PANEL_SUPPORT (ALL_APPS) vs PANEL_SUPPORT (SCOPED_APPS)
$supportAll = PanelAssertionVerifier::verify(
    $sign(['roles' => ['PANEL_SUPPORT'], 'support_scope' => 'ALL_APPS', 'allowed_application_ids' => []] + $baseClaims),
    $jwk,
    $issuer,
    $origin,
    $instId,
    $now,
);
$check($supportAll->canManageSupport($appA) && $supportAll->canManageSupport($appB) && $supportAll->canManageSupport(null), 'PANEL_SUPPORT ALL_APPS accesses all apps');
$check(!$supportAll->canManageFinance() && !$supportAll->canManageContent() && !$supportAll->canManageSystem(), 'PANEL_SUPPORT isolated from finance/content/system');

$supportScoped = PanelAssertionVerifier::verify(
    $sign(['roles' => ['PANEL_SUPPORT'], 'support_scope' => 'SCOPED_APPS', 'allowed_application_ids' => [$appA]] + $baseClaims),
    $jwk,
    $issuer,
    $origin,
    $instId,
    $now,
);
$check($supportScoped->canManageSupport($appA) === true, 'SCOPED_APPS support can access allowed app A');
$check($supportScoped->canManageSupport($appB) === false, 'SCOPED_APPS support denied access to app B');
$check($supportScoped->canManageSupport(null) === false, 'SCOPED_APPS support denied un-scoped tickets');
$check($supportScoped->allowedSupportApplicationIds() === [$appA], 'SCOPED_APPS returns exact allowed app UUID list');

// 5. Security failure modes (must fail closed)
$expectFail = static function (callable $fn, string $label) use ($check): void {
    $failed = false;
    try {
        $fn();
    } catch (RuntimeException) {
        $failed = true;
    }
    $check($failed, $label);
};

$expectFail(fn () => PanelAssertionVerifier::verify($sign(['active' => false] + $baseClaims), $jwk, $issuer, $origin, $instId, $now), 'inactive staff assertion rejected');
$expectFail(fn () => PanelAssertionVerifier::verify($sign(['origin' => 'https://evil.example.com'] + $baseClaims), $jwk, $issuer, $origin, $instId, $now), 'foreign origin rejected');
$expectFail(fn () => PanelAssertionVerifier::verify($sign(['installation_id' => $appB] + $baseClaims), $jwk, $issuer, $origin, $instId, $now), 'foreign installation_id rejected');
$expectFail(fn () => PanelAssertionVerifier::verify($sign(['exp' => $now + 72 * 3600] + $baseClaims), $jwk, $issuer, $origin, $instId, $now), '>24h offline grace (72h) rejected');
$expectFail(fn () => PanelAssertionVerifier::verify($sign(['exp' => $now - 1] + $baseClaims), $jwk, $issuer, $origin, $instId, $now), 'expired assertion rejected');
$expectFail(fn () => PanelAssertionVerifier::verify($sign(['roles' => ['PANEL_SUPPORT'], 'support_scope' => 'SCOPED_APPS', 'allowed_application_ids' => []] + $baseClaims), $jwk, $issuer, $origin, $instId, $now), 'SCOPED_APPS with empty allowed_application_ids rejected');
$expectFail(fn () => PanelAssertionVerifier::verify($sign($baseClaims, ['alg' => 'HS256', 'typ' => PanelAssertionVerifier::TOKEN_TYPE, 'kid' => $kid]), $jwk, $issuer, $origin, $instId, $now), 'HS256 algorithm rejected');
$tampered = $sign($baseClaims);
$parts = explode('.', $tampered);
$parts[1] = $b64u(json_encode(['email' => 'hacker@example.com'] + $baseClaims, JSON_THROW_ON_ERROR));
$expectFail(fn () => PanelAssertionVerifier::verify(implode('.', $parts), $jwk, $issuer, $origin, $instId, $now), 'tampered payload signature rejected');

// 6. Backward-compatible local account bridge
$localOwner = new Account(1, 'owner@example.com', 'hash', true, Role::Owner, 1);
$localSupport = new Account(2, 'support@example.com', 'hash', true, Role::Support, 1);
$localCustomer = new Account(3, 'cust@example.com', 'hash', true, Role::Customer, 1);
$pOwner = PanelPrincipal::fromLocalAccount($localOwner, $now);
$pSupport = PanelPrincipal::fromLocalAccount($localSupport, $now);
$check($pOwner !== null && $pOwner->isAdmin(), 'local Owner bridges to PANEL_ADMIN');
$check($pSupport !== null && !$pSupport->isAdmin() && $pSupport->canManageSupport($appA), 'local Support bridges to PANEL_SUPPORT ALL_APPS');
$check(PanelPrincipal::fromLocalAccount($localCustomer, $now) === null, 'local Customer cannot obtain PanelPrincipal');

echo "OK: panel-auth-unit ({$pass} assertions)\n";
