<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\DeveloperBridge\{
    CentralApiClient,
    CentralBridgeError,
    CentralSession,
    CentralSessionStore,
    DeveloperBridgeController,
};
use Fonitas\Platform\FonitasIntegration\RemoteConfig;
use Gemvc\Http\Client\{HttpClientInterface, HttpRequest, HttpResponse};
use Gemvc\Stcms\Core\ApiClient;

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

// 1. Route matching & POST allowlist
$check(DeveloperBridgeController::route('/en/admin/fonitas') === ['en', 'dashboard'], 'GET en dashboard route');
$check(DeveloperBridgeController::route('/de/admin/fonitas') === ['de', 'dashboard'], 'GET de dashboard route');
$check(DeveloperBridgeController::route('/en/admin/fonitas/login') === ['en', 'login'], 'POST login route');
$check(DeveloperBridgeController::route('/de/admin/fonitas/mfa') === ['de', 'mfa'], 'POST mfa route');
$check(DeveloperBridgeController::route('/en/admin/fonitas/mfa-cancel') === ['en', 'mfa_cancel'], 'POST mfa-cancel route');
$check(DeveloperBridgeController::route('/en/admin/fonitas/organization') === ['en', 'organization'], 'POST org route');
$check(DeveloperBridgeController::route('/de/admin/fonitas/disconnect') === ['de', 'disconnect'], 'POST disconnect route');
$check(DeveloperBridgeController::route('/fr/admin/fonitas') === null, 'unsupported language rejected');
$check(DeveloperBridgeController::allowsPost('/en/admin/fonitas') === false, 'dashboard rejects POST');
$check(DeveloperBridgeController::allowsPost('/en/admin/fonitas/login') === true, 'login allows POST');
$check(DeveloperBridgeController::allowsPost('/de/admin/fonitas/disconnect') === true, 'disconnect allows POST');

// 2. CentralSession immutability & zero token leakage in forView()
$userId = '11111111-1111-4111-8111-111111111111';
$orgId = '22222222-2222-4222-8222-222222222222';
$appId = '33333333-3333-4333-8333-333333333333';

$session = new CentralSession(
    7,
    RemoteConfig::PRODUCTION_BASE,
    'secret-access-jwt',
    'secret-refresh-jwt',
    $userId,
    'dev@example.com',
    'Dev Owner',
    null,
    null,
    '2026-12-21T01:00:00Z',
);
$view = $session->forView();
$check($view['email'] === 'dev@example.com' && $view['display_name'] === 'Dev Owner', 'forView exposes safe fields');
$check(!array_key_exists('access_token', $view) && !array_key_exists('refresh_token', $view), 'forView never exposes tokens');
$check(!str_contains(json_encode($view, JSON_THROW_ON_ERROR), 'secret-access-jwt'), 'serialized view omits access token');

$withOrg = $session->withOrganization($orgId, 'Acme Studio');
$check($withOrg->organizationId === $orgId && $withOrg->organizationName === 'Acme Studio', 'withOrganization updates org');
$check($session->organizationId === null, 'original session remains immutable');

// 3. CentralSessionStore persistence, permissions, scoping & pending MFA
$tmpDir = sys_get_temp_dir() . '/fonitas-dev-bridge-' . bin2hex(random_bytes(4));
mkdir($tmpDir . '/var', 0700, true);
mkdir($tmpDir . '/public', 0755, true);

try {
    $store = new CentralSessionStore($tmpDir, $tmpDir . '/var/dev-session.json');
    $store->save($withOrg);
    $perms = fileperms($tmpDir . '/var/dev-session.json');
    $check($perms !== false && ($perms & 0777) === 0600, 'session file saved with 0600 permissions');

    $loaded = $store->load(7, RemoteConfig::PRODUCTION_BASE);
    $check($loaded !== null && $loaded->email === 'dev@example.com' && $loaded->organizationId === $orgId, 'session reloads for matching owner & base');
    $check($store->load(8, RemoteConfig::PRODUCTION_BASE) === null, 'session rejected for different owner account');
    $check($store->load(7, 'https://other.example/api/v1') === null, 'session rejected for different api_base');

    // Pending MFA
    $challenge = str_repeat('a', 64);
    $store->savePendingMfa(7, RemoteConfig::PRODUCTION_BASE, 'dev@example.com', $challenge);
    $pending = $store->loadPendingMfa(7, RemoteConfig::PRODUCTION_BASE);
    $check($pending !== null && $pending['challenge_token'] === $challenge, 'pending MFA saved and loaded');
    $check($store->loadPendingMfa(8, RemoteConfig::PRODUCTION_BASE) === null, 'pending MFA scoped to owner');

    $store->clear();
    $check(!file_exists($tmpDir . '/var/dev-session.json'), 'clear deletes session file');

    // Reject path inside public/
    $rejectedPublic = false;
    try {
        new CentralSessionStore($tmpDir, $tmpDir . '/public/leak.json');
    } catch (CentralBridgeError) {
        $rejectedPublic = true;
    }
    $check($rejectedPublic, 'store rejects paths inside public/');

    // 4. CentralApiClient mock tests
    $_ENV['FONITAS_ENV'] = 'production';
    $_ENV['API_BASE_URL'] = RemoteConfig::PRODUCTION_BASE;
    $_ENV['APP_PUBLIC_URL'] = 'https://apps.example.com';
    $config = RemoteConfig::load();

    $queue = [];
    $captured = [];
    $fakeHttp = new class ($queue, $captured) implements HttpClientInterface {
        /** @param list<HttpResponse> $queue @param list<HttpRequest> $captured */
        public function __construct(public array &$queue, public array &$captured)
        {
        }

        public function send(HttpRequest $request): HttpResponse
        {
            $this->captured[] = $request;
            $next = array_shift($this->queue);
            if (!$next instanceof HttpResponse) {
                throw new RuntimeException('No mocked HTTP response left.');
            }
            return $next;
        }
    };

    $apiClient = new ApiClient($config->base, $fakeHttp);
    $client = new CentralApiClient($config, $apiClient);

    // 4a. Direct login (no MFA)
    $queue[] = new HttpResponse(
        200,
        [
            'content-type' => ['application/json; charset=utf-8'],
            'set-cookie' => [
                'fonitas_access_token=jwt-access-1; Path=/; HttpOnly; Secure',
                'fonitas_refresh_token=jwt-refresh-1; Path=/api/v1/auth/refresh; HttpOnly; Secure',
            ],
        ],
        json_encode([
            'data' => [
                'public_id' => $userId,
                'display_name' => 'Dev Owner',
                'primary_email' => ['email' => 'dev@example.com'],
            ],
            'meta' => [],
        ], JSON_THROW_ON_ERROR),
        0.01,
    );

    $loginRes = $client->login(7, 'dev@example.com', 'supersecret123', 'fonitas');
    $check(!$loginRes->mfaRequired && $loginRes->session !== null, 'direct login succeeds');
    $check($loginRes->session->accessToken === 'jwt-access-1', 'access cookie extracted');
    $check($loginRes->session->refreshToken === 'jwt-refresh-1', 'refresh cookie extracted');

    // 4b. MFA login + verifyMfa
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode([
            'data' => ['mfa_required' => true, 'challenge_token' => $challenge],
            'meta' => [],
        ], JSON_THROW_ON_ERROR),
        0.01,
    );
    $mfaRes = $client->login(7, 'dev@example.com', 'supersecret123');
    $check($mfaRes->mfaRequired && $mfaRes->challengeToken === $challenge, 'MFA challenge detected');

    $queue[] = new HttpResponse(
        200,
        [
            'content-type' => ['application/json'],
            'set-cookie' => [
                'fonitas_access_token=jwt-access-mfa; HttpOnly',
                'fonitas_refresh_token=jwt-refresh-mfa; HttpOnly',
            ],
        ],
        json_encode([
            'data' => [
                'public_id' => $userId,
                'display_name' => 'Dev Owner',
                'primary_email' => ['email' => 'dev@example.com'],
            ],
            'meta' => [],
        ], JSON_THROW_ON_ERROR),
        0.01,
    );
    $mfaSession = $client->verifyMfa(7, 'dev@example.com', $challenge, '654321');
    $check($mfaSession->accessToken === 'jwt-access-mfa', 'verifyMfa returns active session');

    // 4c. Auto-refresh on 401 + listOrganizations + listApplications
    $store->save($mfaSession);
    $queue[] = new HttpResponse(401, ['content-type' => ['application/json']], '{"error":"expired"}', 0.01);
    $queue[] = new HttpResponse(
        200,
        [
            'content-type' => ['application/json'],
            'set-cookie' => [
                'fonitas_access_token=jwt-access-rotated; HttpOnly',
                'fonitas_refresh_token=jwt-refresh-rotated; HttpOnly',
            ],
        ],
        '{"data":{},"meta":{}}',
        0.01,
    );
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode([
            'data' => [[
                'public_id' => $orgId,
                'display_name' => 'Acme Studio',
                'legal_name' => 'Acme GmbH',
                'type' => 'COMPANY',
                'country_code' => 'DE',
                'status' => 'ACTIVE',
            ]],
            'meta' => ['page' => 1, 'per_page' => 100, 'total' => 1, 'last_page' => 1],
        ], JSON_THROW_ON_ERROR),
        0.01,
    );

    $orgs = $client->listOrganizations($mfaSession, $store);
    $check(count($orgs['items']) === 1 && $orgs['items'][0]['id'] === $orgId, 'listOrganizations succeeds after auto-refresh');
    $check($orgs['session']->accessToken === 'jwt-access-rotated', 'session tokens rotated in memory');
    $reloaded = $store->load(7, RemoteConfig::PRODUCTION_BASE);
    $check($reloaded !== null && $reloaded->accessToken === 'jwt-access-rotated', 'rotated tokens persisted to store');

    // 4d. listApplications
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode([
            'data' => [[
                'id' => $appId,
                'organization_id' => $orgId,
                'name' => 'Fonitas Notes',
                'slug' => 'fonitas-notes',
                'status' => 'PUBLISHED',
                'risk_level' => 'LOW',
            ]],
            'meta' => ['page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
        ], JSON_THROW_ON_ERROR),
        0.01,
    );
    $apps = $client->listApplications($orgs['session'], $store);
    $check(count($apps['items']) === 1 && $apps['items'][0]['name'] === 'Fonitas Notes', 'listApplications returns central apps');

    // 4e. Logout
    $queue[] = new HttpResponse(204, [], '', 0.01);
    $client->logout($apps['session']);
    $lastReq = end($captured);
    $check($lastReq instanceof HttpRequest && str_ends_with($lastReq->url, '/auth/logout'), 'logout calls /auth/logout');
} finally {
    @unlink($tmpDir . '/var/dev-session.json');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir . '/public');
    @rmdir($tmpDir);
}

echo "OK: developer-bridge-unit ({$pass} assertions)\n";
