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

// 7. Phase 10: PanelSessionStore (encrypted), PanelAuthClient (5m recheck + 24h outage grace + 403 revoke), PanelGuard
$tmpDir = sys_get_temp_dir() . '/fonitas-panel-auth-' . bin2hex(random_bytes(4));
mkdir($tmpDir . '/var', 0700, true);
mkdir($tmpDir . '/public', 0755, true);
try {
    $cipher = \Fonitas\Platform\Security\DataCipher::fromBase64(\Fonitas\Platform\Security\DataCipher::generateKey());
    $panelStore = new \Fonitas\Platform\PanelAuth\PanelSessionStore($tmpDir, $tmpDir . '/var/panel-staff.json', $cipher);
    $slotId = str_repeat('a', 64);

    $_ENV['FONITAS_ENV'] = 'production';
    $_ENV['API_BASE_URL'] = \Fonitas\Platform\FonitasIntegration\RemoteConfig::PRODUCTION_BASE;
    $_ENV['APP_PUBLIC_URL'] = $origin;
    $remoteCfg = \Fonitas\Platform\FonitasIntegration\RemoteConfig::load();

    $httpQueue = [];
    $httpCount = 0;
    $fakeHttp = new class ($httpQueue, $httpCount) implements \Gemvc\Http\Client\HttpClientInterface {
        /** @param list<\Gemvc\Http\Client\HttpResponse> $queue */
        public function __construct(public array &$queue, public int &$count)
        {
        }

        public function send(\Gemvc\Http\Client\HttpRequest $request): \Gemvc\Http\Client\HttpResponse
        {
            $this->count++;
            $next = array_shift($this->queue);
            if (!$next instanceof \Gemvc\Http\Client\HttpResponse) {
                throw new RuntimeException('No mocked HTTP response left.');
            }
            return $next;
        }
    };

    $centralApi = new \Fonitas\Platform\DeveloperBridge\CentralApiClient(
        $remoteCfg,
        new \Gemvc\Stcms\Core\ApiClient($remoteCfg->base, $fakeHttp),
    );
    $centralSess = new \Fonitas\Platform\DeveloperBridge\CentralSession(
        1,
        $remoteCfg->base,
        'central-access-jwt',
        'central-refresh-jwt',
        $userId,
        'support@example.com',
        'Support Agent',
        $orgId,
        'Acme Org',
        '2026-12-22T00:00:00Z',
    );
    $authClient = new \Fonitas\Platform\PanelAuth\PanelAuthClient(
        $centralApi,
        $panelStore,
        $issuer,
        $origin,
        $instId,
    );

    $scopedJwt = $sign([
        'roles' => ['PANEL_SUPPORT'],
        'support_scope' => 'SCOPED_APPS',
        'allowed_application_ids' => [$appA],
    ] + $baseClaims);
    $httpQueue[] = new \Gemvc\Http\Client\HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['assertion' => $scopedJwt, 'jwk' => $jwk], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );

    $issued = $authClient->issueAndCache($slotId, $centralSess, $orgId, null, $now);
    $check($issued['principal']->canManageSupport($appA) && !$issued['principal']->canManageSupport($appB), 'issueAndCache returns verified scoped principal');
    $rawFile = (string) file_get_contents($tmpDir . '/var/panel-staff.json');
    $check(str_contains($rawFile, 'enc:v1:') && !str_contains($rawFile, $scopedJwt), 'PanelSessionStore encrypts assertion JWT on disk');

    // Fast path within 5m: 0 network calls
    $callsBefore = $httpCount;
    $fast = $authClient->resolve($slotId, $centralSess, null, $now + 60);
    $check($fast !== null && $httpCount === $callsBefore, 'resolve() uses local Ed25519 cache with 0 network calls within 5m');

    // Past 5m recheck + central 503 outage -> honors 24h offline grace
    $httpQueue[] = new \Gemvc\Http\Client\HttpResponse(503, ['content-type' => ['application/json']], '{"error":"down"}', 0.01);
    $grace = $authClient->resolve($slotId, $centralSess, null, $now + 600);
    $check($grace !== null && $grace->canManageSupport($appA), 'resolve() honors 24h offline grace during central 503 outage');

    // Past 5m recheck + central 403 (deactivated) -> immediate fail-closed revocation
    $httpQueue[] = new \Gemvc\Http\Client\HttpResponse(403, ['content-type' => ['application/json']], '{"error":"forbidden"}', 0.01);
    $revoked = $authClient->resolve($slotId, $centralSess, null, $now + 600);
    $check($revoked === null && $panelStore->load($slotId) === null, 'resolve() immediately revokes and forgets slot on central 403');

    // PanelGuard capability matrix
    $resolvedGuard = \Fonitas\Platform\PanelAuth\PanelGuard::resolve($issued['principal'], $localCustomer, $now);
    $check(\Fonitas\Platform\PanelAuth\PanelGuard::allows($resolvedGuard, 'support', $appA) === true, 'PanelGuard allows scoped support on app A');
    $check(\Fonitas\Platform\PanelAuth\PanelGuard::allows($resolvedGuard, 'support', $appB) === false, 'PanelGuard denies scoped support on app B');
    $check(\Fonitas\Platform\PanelAuth\PanelGuard::allows($resolvedGuard, 'support_queue') === true, 'PanelGuard allows scoped support to open filtered support_queue');
    $check(\Fonitas\Platform\PanelAuth\PanelGuard::allows($resolvedGuard, 'finance') === false, 'PanelGuard denies finance for support agent');
    $check(\Fonitas\Platform\PanelAuth\PanelGuard::allows(\Fonitas\Platform\PanelAuth\PanelGuard::resolve(null, $localOwner, $now), 'system') === true, 'PanelGuard falls back to local Owner');

    // View & compat Account helpers for central-only staff (no local identity_users row)
    $view = $issued['principal']->forView();
    $check($view['email'] === 'admin@example.com' && $view['role'] === 'support' && $view['roles'] === ['PANEL_SUPPORT'], 'PanelPrincipal::forView exposes template-compatible fields');
    $check($issued['principal']->homePath('en') === '/en/admin', 'Support-only staff land on the role-filtered overview');
    $check(\Fonitas\Platform\PanelAuth\PanelPrincipal::fromLocalAccount($localOwner, $now)?->homePath('de') === '/de/admin', 'Local owner lands on overview');
    $compat = $issued['principal']->toCompatAccount();
    $check($compat->id === 0 && $compat->email === 'admin@example.com' && $compat->role === Role::Support, 'PanelPrincipal::toCompatAccount builds id=0 support compat account');
    $check($compat->forView()['roles'] === ['PANEL_SUPPORT'] && $compat->forView()['support_scope'] === 'SCOPED_APPS', 'Compat Account::forView preserves central roles and support_scope');

    // Role-aware admin/_tabs.twig rendering verification
    $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(dirname(__DIR__) . '/templates'));
    $financeHtml = $twig->render('admin/_tabs.twig', [
        'lang' => 'en',
        'section' => 'finance',
        'account' => ['email' => 'fin@example.com', 'role' => 'support', 'roles' => ['PANEL_FINANCE'], 'support_scope' => 'ALL_APPS'],
    ]);
    $check(str_contains($financeHtml, '/en/admin/finance') && str_contains($financeHtml, '/en/admin/fonitas'), 'PANEL_FINANCE sees finance and workspace tabs');
    $check(!str_contains($financeHtml, '/en/admin/pages') && !str_contains($financeHtml, '/en/admin/tickets') && !str_contains($financeHtml, '/en/admin/settings'), 'PANEL_FINANCE does not see content, support, or system tabs');

    $scopedSupportHtml = $twig->render('admin/_tabs.twig', [
        'lang' => 'en',
        'section' => 'tickets',
        'account' => $compat->forView(),
    ]);
    $check(str_contains($scopedSupportHtml, '/en/admin/tickets') && str_contains($scopedSupportHtml, 'SCOPED_APPS'), 'SCOPED_APPS support sees tickets tab and scope badge');
    $check(!str_contains($scopedSupportHtml, '/en/admin/messages') && !str_contains($scopedSupportHtml, '/en/admin/finance'), 'SCOPED_APPS support does not see site-wide contact messages or finance');

    $contentHtml = $twig->render('admin/_tabs.twig', [
        'lang' => 'en',
        'section' => 'pages',
        'account' => ['email' => 'ed@example.com', 'role' => 'support', 'roles' => ['PANEL_CONTENT']],
    ]);
    $check(str_contains($contentHtml, '/en/admin/pages') && str_contains($contentHtml, '/en/admin/marketing') && !str_contains($contentHtml, '/en/admin/customers'), 'PANEL_CONTENT sees content tabs only');

    // Verify all self-hosted admin controllers enforce PanelAuthContext (no legacy owner-only checks)
    $wiredControllers = [
        'src/Administration/AdminController.php',
        'src/Apps/AppShowcaseController.php',
        'src/Cms/CmsController.php',
        'src/Contact/ContactController.php',
        'src/DeveloperBridge/CentralAppController.php',
        'src/DeveloperBridge/CentralFinanceController.php',
        'src/DeveloperBridge/CentralGrowthSupportController.php',
        'src/DeveloperBridge/DeveloperBridgeController.php',
        'src/Frontend/AppearanceController.php',
        'src/Frontend/ThemeStudioController.php',
        'src/Gallery/GalleryController.php',
        'src/Help/HelpController.php',
        'src/Identity/IdentityController.php',
        'src/Marketing/MarketingController.php',
        'src/Support/SupportController.php',
    ];
    foreach ($wiredControllers as $rel) {
        $src = (string) file_get_contents(dirname(__DIR__) . '/' . $rel);
        $check(str_contains($src, 'PanelAuthContext'), $rel . ' is wired to PanelAuthContext');
    }
} finally {
    @unlink($tmpDir . '/var/panel-staff.json');
    @unlink($tmpDir . '/var/panel-staff.json.lock');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir . '/public');
    @rmdir($tmpDir);
}

echo "OK: panel-auth-unit ({$pass} assertions)\n";
