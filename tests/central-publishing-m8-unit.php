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
$contractId = '55555555-5555-4555-8555-555555555555';
$reqId = '66666666-6666-4666-8666-666666666666';

// 1. M8 routes & POST allowlist
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/publishing/create')
        === ['en', 'publishing_create', ['app_id' => $appId]],
    'POST publishing_create route'
);
$check(
    CentralAppController::route('/de/admin/fonitas/apps/' . $appId . '/publishing/' . $reqId . '/validate')
        === ['de', 'publishing_validate', ['app_id' => $appId, 'request_id' => $reqId]],
    'POST publishing_validate route'
);
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/publishing/' . $reqId . '/submit')
        === ['en', 'publishing_submit', ['app_id' => $appId, 'request_id' => $reqId]],
    'POST publishing_submit route'
);
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/' . $appId . '/publishing/create') === true, 'publishing/create allows POST');
$check(CentralAppController::allowsPost('/de/admin/fonitas/apps/' . $appId . '/publishing/' . $reqId . '/validate') === true, 'publishing/validate allows POST');
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/' . $appId . '/publishing/' . $reqId . '/submit') === true, 'publishing/submit allows POST');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/publishing/not-a-uuid/submit') === null, 'invalid publishing request UUID rejected');

// 2. Mocked CentralAppsClient M8 tests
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

$tmpDir = sys_get_temp_dir() . '/fonitas-m8-' . bin2hex(random_bytes(4));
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

    // 2a. listContracts
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [['id' => $contractId, 'status' => 'ACTIVE', 'created_at' => '2026-12-20T00:00:00Z']], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $contracts = $client->listContracts($session, $appId, $store)['items'];
    $check(count($contracts) === 1 && $contracts[0]['id'] === $contractId, 'listContracts returns app contracts');

    // 2b. createPublishingRequest (APPLE / CUSTOMER_OWNED_ACCOUNT)
    $samplePr = [
        'id' => $reqId,
        'application_id' => $appId,
        'application_version_id' => $verId,
        'contract_id' => $contractId,
        'store' => 'APPLE',
        'publishing_model' => 'CUSTOMER_OWNED_ACCOUNT',
        'status' => 'DRAFT',
        'credential_reference' => 'vault://apple/team',
        'checklist' => [
            ['key' => 'STORE_LISTING', 'status' => 'PENDING'],
            ['key' => 'ASSETS', 'status' => 'PENDING'],
            ['key' => 'BUILD', 'status' => 'PENDING'],
            ['key' => 'QA', 'status' => 'PENDING'],
        ],
        'events' => [],
    ];
    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => $samplePr, 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $created = $client->createPublishingRequest($session, $appId, [
        'application_version_id' => $verId,
        'contract_id' => $contractId,
        'store' => 'APPLE',
        'publishing_model' => 'CUSTOMER_OWNED_ACCOUNT',
        'account_identifier' => 'TEAM12345',
        'credential_reference' => 'vault://apple/team',
        'ownership_type' => 'CUSTOMER',
    ], $store);
    $check($created['request']['id'] === $reqId && $created['request']['store'] === 'APPLE', 'createPublishingRequest returns created request');
    $cReq = end($captured);
    $cBody = json_decode((string) $cReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check($cBody['account']['account_identifier'] === 'TEAM12345', 'createPublishingRequest sends optional account payload');

    // 2c. listPublishingRequests
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [$samplePr], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $listed = $client->listPublishingRequests($session, $appId, $store)['items'];
    $check(count($listed) === 1 && count($listed[0]['checklist']) === 4, 'listPublishingRequests normalizes checklist items');

    // 2d. validatePublishingChecklist
    $validatedPr = $samplePr;
    $validatedPr['checklist'][0]['status'] = 'DONE';
    $validatedPr['checklist'][3]['status'] = 'DONE';
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => $validatedPr, 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $valRes = $client->validatePublishingChecklist($session, $reqId, ['store_listing', 'QA', 'INVALID'], $store);
    $check($valRes['request']['checklist'][0]['status'] === 'DONE', 'validatePublishingChecklist succeeds');
    $vReq = end($captured);
    $vBody = json_decode((string) $vReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check($vBody['keys'] === ['STORE_LISTING', 'QA'], 'validatePublishingChecklist filters & normalizes keys');

    // 2e. submitPublishingRequest
    $submittedPr = $validatedPr;
    $submittedPr['status'] = 'SUBMITTED';
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => $submittedPr, 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $subRes = $client->submitPublishingRequest($session, $reqId, 'apple-sub-42', $store);
    $check($subRes['request']['status'] === 'SUBMITTED', 'submitPublishingRequest returns SUBMITTED');
    $sReq = end($captured);
    $sBody = json_decode((string) $sReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check(str_ends_with($sReq->url, '/publishing-requests/' . $reqId . '/submit') && $sBody['external_submission_id'] === 'apple-sub-42', 'submitPublishingRequest sends external_submission_id');

    // 2f. Validation guards
    $badStore = false;
    try {
        $client->createPublishingRequest($session, $appId, [
            'application_version_id' => $verId,
            'contract_id' => $contractId,
            'store' => 'UNKNOWN_STORE',
        ], $store);
    } catch (CentralBridgeError $e) {
        $badStore = $e->errorCode === 'validation_failed';
    }
    $check($badStore, 'invalid store rejected before HTTP call');

    $emptyKeys = false;
    try {
        $client->validatePublishingChecklist($session, $reqId, ['INVALID'], $store);
    } catch (CentralBridgeError $e) {
        $emptyKeys = $e->errorCode === 'validation_failed';
    }
    $check($emptyKeys, 'empty checklist keys rejected before HTTP call');
} finally {
    @unlink($tmpDir . '/var/dev-session.json');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir);
}

// 3. Compile updated Twig templates
$twig = new TwigEnvironment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
foreach (['developer_bridge/admin.twig', 'developer_bridge/app_detail.twig'] as $tpl) {
    $twig->load($tpl);
    $check(true, 'Twig template compiles: ' . $tpl);
}

echo "OK: central-publishing-m8-unit ({$pass} assertions)\n";
