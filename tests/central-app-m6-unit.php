<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\DeveloperBridge\{
    CentralApiClient,
    CentralAppController,
    CentralAppsClient,
    CentralBridgeError,
    CentralSession,
    CentralSessionStore,
};
use Fonitas\Platform\FonitasIntegration\RemoteConfig;
use Gemvc\Http\Client\{HttpClientInterface, HttpRequest, HttpResponse};
use Gemvc\Stcms\Core\ApiClient;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

$orgId = '22222222-2222-4222-8222-222222222222';
$appId = '33333333-3333-4333-8333-333333333333';
$verId = '44444444-4444-4444-8444-444444444444';
$artId = '55555555-5555-4555-8555-555555555555';
$listingId = '66666666-6666-4666-8666-666666666666';
$offerId = '77777777-7777-4777-8777-777777777777';

// 1. Route matching & POST allowlist
$check(CentralAppController::route('/en/admin/fonitas/apps/new') === ['en', 'new', []], 'GET new app route');
$check(CentralAppController::route('/de/admin/fonitas/apps/create') === ['de', 'create', []], 'POST create app route');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId) === ['en', 'detail', ['app_id' => $appId]], 'GET app detail route');
$check(CentralAppController::route('/de/admin/fonitas/apps/' . $appId . '/update') === ['de', 'update', ['app_id' => $appId]], 'POST update route');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/icon') === ['en', 'icon', ['app_id' => $appId]], 'POST icon route');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/cover') === ['en', 'cover', ['app_id' => $appId]], 'POST cover route');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/submit') === ['en', 'submit', ['app_id' => $appId]], 'POST submit route');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/resubmit') === ['en', 'resubmit', ['app_id' => $appId]], 'POST resubmit route');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/archive') === ['en', 'archive', ['app_id' => $appId]], 'POST archive route');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/versions/create') === ['en', 'version_create', ['app_id' => $appId]], 'POST version_create route');
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/versions/' . $verId . '/artifacts/upload')
        === ['en', 'artifact_upload', ['app_id' => $appId, 'version_id' => $verId]],
    'POST artifact_upload route'
);
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/versions/' . $verId . '/artifacts/' . $artId . '/delete')
        === ['en', 'artifact_delete', ['app_id' => $appId, 'version_id' => $verId, 'artifact_id' => $artId]],
    'POST artifact_delete route'
);
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/gallery/opt-in') === ['en', 'gallery_opt_in', ['app_id' => $appId]], 'POST gallery_opt_in route');
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/gallery/' . $listingId . '/close')
        === ['en', 'gallery_close', ['app_id' => $appId, 'listing_id' => $listingId]],
    'POST gallery_close route'
);
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/offers/activate') === ['en', 'offer_activate', ['app_id' => $appId]], 'POST offer_activate route');
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/offers/' . $offerId . '/deactivate')
        === ['en', 'offer_deactivate', ['app_id' => $appId, 'offer_id' => $offerId]],
    'POST offer_deactivate route'
);

$check(CentralAppController::route('/en/admin/fonitas/apps/not-a-uuid') === null, 'invalid UUID rejected');
$check(CentralAppController::route('/fr/admin/fonitas/apps/new') === null, 'unsupported language rejected');
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/new') === false, 'new rejects POST');
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/' . $appId) === false, 'detail rejects POST');
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/create') === true, 'create allows POST');
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/' . $appId . '/offers/activate') === true, 'offer_activate allows POST');

// 2. Mocked CentralAppsClient tests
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

$tmpDir = sys_get_temp_dir() . '/fonitas-m6-' . bin2hex(random_bytes(4));
mkdir($tmpDir . '/var', 0700, true);

try {
    $store = new CentralSessionStore($tmpDir, $tmpDir . '/var/dev-session.json');
    $api = new CentralApiClient($config, new ApiClient($config->base, $fakeHttp));
    $client = new CentralAppsClient($api);

    $session = new CentralSession(
        7,
        RemoteConfig::PRODUCTION_BASE,
        'jwt-access-1',
        'jwt-refresh-1',
        '11111111-1111-4111-8111-111111111111',
        'dev@example.com',
        'Dev Owner',
        $orgId,
        'Acme Studio',
        '2026-12-22T08:00:00Z',
    );
    $store->save($session);

    $sampleApp = [
        'id' => $appId,
        'organization_id' => $orgId,
        'name' => 'Fonitas Notes',
        'slug' => 'fonitas-notes',
        'description' => 'Fast notes app',
        'platform_summary' => 'Desktop & Web',
        'technology' => 'PHP 8.4',
        'revenue_model' => 'Subscription',
        'icon_url' => null,
        'cover_url' => null,
        'status' => 'DRAFT',
        'risk_level' => 'LOW',
        'ip_ownership_status' => 'DECLARED',
        'privacy_status' => 'DECLARED',
        'platforms' => ['WEB', 'MACOS'],
        'markets' => ['DE', 'US'],
        'data_practices' => ['collects_personal_data' => true, 'targets_children' => false, 'medical' => false, 'financial' => false],
        'risk' => ['level' => 'LOW', 'summary' => 'Minimal risk'],
    ];

    // 2a. createApplication
    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => $sampleApp, 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $created = $client->createApplication($session, $orgId, [
        'name' => 'Fonitas Notes',
        'slug' => 'fonitas-notes',
        'description' => 'Fast notes app',
        'platform_summary' => 'Desktop & Web',
        'technology' => 'PHP 8.4',
        'revenue_model' => 'Subscription',
        'risk_level' => 'LOW',
        'ip_ownership_status' => 'DECLARED',
        'privacy_status' => 'DECLARED',
        'risk_summary' => 'Minimal risk',
        'platforms' => ['web', 'MACOS', 'INVALID'],
        'markets' => 'de, us, invalid',
        'collects_personal_data' => '1',
    ], $store);
    $check($created['application']['id'] === $appId, 'createApplication returns normalized app');
    $check($created['application']['platforms'] === ['WEB', 'MACOS'], 'platforms normalized');
    $lastReq = end($captured);
    $sentBody = json_decode((string) $lastReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check($sentBody['organization_id'] === $orgId && $sentBody['markets'] === ['DE', 'US'], 'createApplication sends org & ISO-2 markets');

    // 2b. uploadIcon with 401 auto-refresh & multipart boundary
    $queue[] = new HttpResponse(401, ['content-type' => ['application/json']], '{"error":"expired"}', 0.01);
    $queue[] = new HttpResponse(
        200,
        [
            'content-type' => ['application/json'],
            'set-cookie' => [
                'fonitas_access_token=jwt-access-2; HttpOnly',
                'fonitas_refresh_token=jwt-refresh-2; HttpOnly',
            ],
        ],
        '{"data":{},"meta":{}}',
        0.01,
    );
    $withIcon = $sampleApp;
    $withIcon['icon_url'] = 'https://cdn.example/icon.png';
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => $withIcon, 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $iconRes = $client->uploadIcon($session, $appId, "\x89PNG\r\n\x1a\nDATA", 'app-icon.png', 'image/png', $store);
    $session = $iconRes['session'];
    $check($session->accessToken === 'jwt-access-2', 'multipart upload auto-refreshes token on 401');
    $check($iconRes['application']['icon_url'] === 'https://cdn.example/icon.png', 'uploadIcon updates icon_url');
    $iconReq = end($captured);
    $check(str_contains((string) $iconReq->body, 'filename="app-icon.png"'), 'multipart body contains filename');
    $check(str_contains((string) $iconReq->body, 'Content-Type: image/png'), 'multipart body contains content type');

    // 2c. createVersion & uploadArtifact & deleteArtifact
    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $verId, 'application_id' => $appId, 'version_number' => '1.0.0', 'changelog' => 'Initial', 'status' => 'DRAFT'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $verRes = $client->createVersion($session, $appId, '1.0.0', 'Initial', $store);
    $check($verRes['version']['id'] === $verId, 'createVersion succeeds');

    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => [
            'id' => $artId,
            'version_id' => $verId,
            'file_name' => 'notes-1.0.0.dmg',
            'content_type' => 'application/octet-stream',
            'size_bytes' => 2097152,
            'sha256' => str_repeat('a', 64),
            'kind' => 'BINARY',
        ], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $artRes = $client->uploadArtifact($session, $verId, 'BINARY', 'BINBYTES', 'notes-1.0.0.dmg', 'application/octet-stream', $store);
    $check($artRes['artifact']['id'] === $artId && $artRes['artifact']['size_formatted'] === '2.00 MB', 'uploadArtifact succeeds');
    $artReq = end($captured);
    $check(str_contains((string) $artReq->body, 'name="kind"') && str_contains((string) $artReq->body, 'BINARY'), 'uploadArtifact sends kind field');

    $queue[] = new HttpResponse(204, [], '', 0.01);
    $client->deleteArtifact($session, $verId, $artId, $store);
    $delReq = end($captured);
    $check($delReq->method === 'DELETE' && str_ends_with($delReq->url, '/application-versions/' . $verId . '/artifacts/' . $artId), 'deleteArtifact calls DELETE');

    // 2d. getSalesMatrix, optInGallery, listGalleryListings, activateSalesOffer, deactivateSalesOffer
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [
            'version' => '2026-01',
            'currency' => 'EUR',
            'rebate_presets_percent' => [0, 10, 25, 50],
            'skus' => [[
                'id' => 'MONTHLY_PREMIUM',
                'cadence' => 'MONTHLY',
                'tier' => 'PREMIUM',
                'price_amount_minor' => 1990,
                'currency' => 'EUR',
                'edition_id' => 'premium',
                'stripe' => ['interval' => 'month', 'interval_count' => 1],
            ]],
        ], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $matrix = $client->getSalesMatrix($session, $store)['matrix'];
    $check($matrix['version'] === '2026-01' && $matrix['skus'][0]['price_formatted'] === '19.90 EUR', 'getSalesMatrix formats EUR price');

    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $listingId, 'application_id' => $appId, 'organization_id' => $orgId, 'status' => 'OPEN', 'offers' => []], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $optIn = $client->optInGallery($session, $appId, $store);
    $check($optIn['listing_id'] === $listingId, 'optInGallery returns listing_id');

    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $offerId, 'listing_id' => $listingId, 'status' => 'OPEN'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $activated = $client->activateSalesOffer($session, $appId, [
        'sku_id' => 'MONTHLY_PREMIUM',
        'rebate_percent' => '25',
        'title' => 'Winter Sale',
        'license_type' => 'TEAM',
        'seats' => '5',
        'valid_from' => '2026-12-22T00:00:00Z',
    ], $store);
    $check($activated['offer_id'] === $offerId, 'activateSalesOffer returns offer_id');
    $offerReq = end($captured);
    $offerBody = json_decode((string) $offerReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check($offerBody['sku_id'] === 'MONTHLY_PREMIUM' && $offerBody['rebate_percent'] === 25 && $offerBody['seats'] === 5, 'activateSalesOffer payload valid');

    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $offerId, 'status' => 'CLOSED'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $client->deactivateSalesOffer($session, $offerId, $store);
    $deactReq = end($captured);
    $check(str_ends_with($deactReq->url, '/commercial/sales-offers/' . $offerId . '/deactivate'), 'deactivateSalesOffer calls deactivate endpoint');

    // 2e. Validation & 409 Conflict mapping
    $badSlugCaught = false;
    try {
        $client->createApplication($session, $orgId, ['slug' => 'INVALID SLUG!']);
    } catch (CentralBridgeError $e) {
        $badSlugCaught = $e->errorCode === 'validation_failed';
    }
    $check($badSlugCaught, 'invalid slug rejected before HTTP call');

    $queue[] = new HttpResponse(409, ['content-type' => ['application/json']], '{"error":"conflict"}', 0.01);
    $conflictCaught = false;
    try {
        $client->submitApplication($session, $appId, $store);
    } catch (CentralBridgeError $e) {
        $conflictCaught = $e->errorCode === 'conflict' && $e->statusCode === 409;
    }
    $check($conflictCaught, 'HTTP 409 mapped to conflict error code');

    // 2f. Phase 07 (PERF-05 & REL-03): Zero-RAM disk-to-socket streaming uploads
    $streamCaptured = [];
    $streamQueue = [];
    $streamApi = new CentralApiClient(
        $config,
        new ApiClient($config->base, $fakeHttp),
        static function (string $endpoint, array $headers, array $fields, array $files) use (&$streamCaptured, &$streamQueue): HttpResponse {
            $streamCaptured[] = ['endpoint' => $endpoint, 'headers' => $headers, 'fields' => $fields, 'files' => $files];
            $next = array_shift($streamQueue);
            if (!$next instanceof HttpResponse) {
                throw new RuntimeException('No mocked stream response left.');
            }
            return $next;
        },
    );
    $streamAppsClient = new CentralAppsClient($streamApi);

    // Create a 4 MiB sparse-like temporary file on disk to prove PHP RAM does not buffer it
    $bigFile = $tmpDir . '/var/release-4mb.dmg';
    $fh = fopen($bigFile, 'wb');
    $chunk = str_repeat('F', 65536);
    for ($i = 0; $i < 64; $i++) {
        fwrite($fh, $chunk);
    }
    fclose($fh);

    // 401 auto-refresh + retry on streamed artifact upload
    $store->save($session);
    $streamQueue[] = new HttpResponse(401, ['content-type' => ['application/json']], '{"error":"expired"}', 0.01);
    $queue[] = new HttpResponse(
        200,
        [
            'content-type' => ['application/json'],
            'set-cookie' => [
                'fonitas_access_token=jwt-stream-rotated; HttpOnly',
                'fonitas_refresh_token=jwt-stream-refresh; HttpOnly',
            ],
        ],
        '{"data":{},"meta":{}}',
        0.01,
    );
    $streamQueue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode([
            'data' => [
                'id' => $artId,
                'kind' => 'BINARY',
                'file_name' => 'release-4mb.dmg',
                'mime_type' => 'application/octet-stream',
                'size_bytes' => 4194304,
            ],
            'meta' => [],
        ], JSON_THROW_ON_ERROR),
        0.01,
    );

    $memBefore = memory_get_usage();
    $streamRes = $streamAppsClient->uploadArtifactFile($session, $verId, 'BINARY', $bigFile, '../release-4mb.dmg', 'application/octet-stream', $store);
    $memDelta = memory_get_usage() - $memBefore;

    $check($streamRes['artifact']['id'] === $artId, 'uploadArtifactFile succeeds via disk streaming');
    $check($streamRes['session']->accessToken === 'jwt-stream-rotated', 'uploadArtifactFile rotates token on 401');
    $check(count($streamCaptured) === 2, 'streamed upload retried once after 401 refresh');
    $check(($streamCaptured[1]['headers']['Authorization'] ?? '') === 'Bearer jwt-stream-rotated', 'streamed retry sends refreshed Bearer token');
    $check($streamCaptured[1]['fields']['kind'] === 'BINARY', 'streamed upload sends kind field');
    $check($streamCaptured[1]['files']['file']['path'] === $bigFile, 'streamed upload passes disk path instead of byte buffer');
    $check($streamCaptured[1]['files']['file']['filename'] === 'release-4mb.dmg', 'streamed upload sanitizes traversal filename');
    $check($memDelta < 524288, 'streamed 4 MiB upload uses < 512 KiB PHP RAM (no in-RAM buffering)');

    // Reject symlinked upload path
    $symFile = $tmpDir . '/var/sym-upload.bin';
    symlink($bigFile, $symFile);
    $symRejected = false;
    try {
        $streamAppsClient->uploadIconFile($streamRes['session'], $appId, $symFile, 'icon.png', 'image/png', $store);
    } catch (CentralBridgeError $e) {
        $symRejected = $e->errorCode === 'upload_invalid';
    }
    $check($symRejected, 'uploadIconFile rejects symlink file path');

    // Reject empty file
    $emptyFile = $tmpDir . '/var/empty.bin';
    file_put_contents($emptyFile, '');
    $emptyRejected = false;
    try {
        $streamAppsClient->uploadCoverFile($streamRes['session'], $appId, $emptyFile, 'cover.png', 'image/png', $store);
    } catch (CentralBridgeError $e) {
        $emptyRejected = $e->errorCode === 'validation_failed';
    }
    $check($emptyRejected, 'uploadCoverFile rejects empty 0-byte file');

    @unlink($symFile);
    @unlink($emptyFile);
    @unlink($bigFile);
} finally {
    @unlink($tmpDir . '/var/dev-session.json');
    @unlink($tmpDir . '/var/dev-session.json.lock');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir);
}

// 3. Compile M6 Twig templates to catch any syntax errors
$twig = new TwigEnvironment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
foreach (['developer_bridge/admin.twig', 'developer_bridge/app_new.twig', 'developer_bridge/app_detail.twig'] as $tpl) {
    $twig->load($tpl);
    $check(true, 'Twig template compiles: ' . $tpl);
}

echo "OK: central-app-m6-unit ({$pass} assertions)\n";
