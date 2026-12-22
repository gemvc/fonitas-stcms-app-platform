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
$testerId = '88888888-8888-4888-8888-888888888888';
$assignmentId = '99999999-9999-4999-8999-999999999999';
$auditId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

// 1. M7 route matching & POST allowlist
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/versions/' . $verId . '/submit-for-qa')
        === ['en', 'version_submit_qa', ['app_id' => $appId, 'version_id' => $verId]],
    'POST version_submit_qa route'
);
$check(
    CentralAppController::route('/de/admin/fonitas/apps/' . $appId . '/qa/tester')
        === ['de', 'qa_tester_create', ['app_id' => $appId]],
    'POST qa_tester_create route'
);
$check(
    CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/qa/assign')
        === ['en', 'qa_assign', ['app_id' => $appId]],
    'POST qa_assign route'
);
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/' . $appId . '/versions/' . $verId . '/submit-for-qa') === true, 'submit-for-qa allows POST');
$check(CentralAppController::allowsPost('/de/admin/fonitas/apps/' . $appId . '/qa/tester') === true, 'qa/tester allows POST');
$check(CentralAppController::allowsPost('/en/admin/fonitas/apps/' . $appId . '/qa/assign') === true, 'qa/assign allows POST');
$check(CentralAppController::route('/en/admin/fonitas/apps/' . $appId . '/versions/bad-uuid/submit-for-qa') === null, 'invalid version UUID rejected');

// 2. Mocked CentralAppsClient M7 API tests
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

$tmpDir = sys_get_temp_dir() . '/fonitas-m7-' . bin2hex(random_bytes(4));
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

    // 2a. submitVersionForQa
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [
            'id' => $verId,
            'application_id' => $appId,
            'version_number' => '1.0.0',
            'changelog' => 'Initial release',
            'status' => 'SUBMITTED_FOR_QA',
        ], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $submitted = $client->submitVersionForQa($session, $verId, $store);
    $check($submitted['version']['status'] === 'SUBMITTED_FOR_QA', 'submitVersionForQa returns SUBMITTED_FOR_QA');
    $req = end($captured);
    $check($req->method === 'POST' && str_ends_with($req->url, '/application-versions/' . $verId . '/submit-for-qa'), 'submitVersionForQa hits exact endpoint');

    // 2b. listApplicationHistory
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [[
            'id' => $auditId,
            'action' => 'VERSION_SUBMITTED_FOR_QA',
            'actor_user_id' => '11111111-1111-4111-8111-111111111111',
            'created_at' => '2026-12-22T08:15:00Z',
            'metadata' => [
                'from_status' => 'DRAFT',
                'to_status' => 'SUBMITTED_FOR_QA',
                'reason' => 'Ready for QA pass',
            ],
        ]], 'meta' => ['page' => 1, 'per_page' => 50, 'total' => 1, 'last_page' => 1]], JSON_THROW_ON_ERROR),
        0.01,
    );
    $history = $client->listApplicationHistory($session, $appId, $store);
    $check(count($history['items']) === 1, 'listApplicationHistory returns entries');
    $check($history['items'][0]['action'] === 'VERSION_SUBMITTED_FOR_QA', 'history action normalized');
    $check($history['items'][0]['from_status'] === 'DRAFT' && $history['items'][0]['to_status'] === 'SUBMITTED_FOR_QA', 'history transitions normalized');
    $check($history['items'][0]['reason'] === 'Ready for QA pass', 'history reason normalized');

    // 2c. createQaTesterProfile
    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $testerId, 'organization_id' => $orgId, 'status' => 'ACTIVE'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $tester = $client->createQaTesterProfile($session, $orgId, $store);
    $check($tester['tester']['id'] === $testerId && $tester['tester']['status'] === 'ACTIVE', 'createQaTesterProfile returns tester profile');
    $tReq = end($captured);
    $tBody = json_decode((string) $tReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check(str_ends_with($tReq->url, '/qa/testers') && $tBody['organization_id'] === $orgId, 'createQaTesterProfile sends organization_id');

    // 2d. assignQaTester
    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => [
            'id' => $assignmentId,
            'application_id' => $appId,
            'application_version_id' => $verId,
            'tester_profile_id' => $testerId,
            'status' => 'ASSIGNED',
        ], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $assigned = $client->assignQaTester($session, $testerId, $appId, $verId, $store);
    $check($assigned['assignment']['id'] === $assignmentId && $assigned['assignment']['status'] === 'ASSIGNED', 'assignQaTester returns assignment');
    $aReq = end($captured);
    $aBody = json_decode((string) $aReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check(
        str_ends_with($aReq->url, '/qa/assignments')
            && $aBody['tester_profile_id'] === $testerId
            && $aBody['application_id'] === $appId
            && $aBody['application_version_id'] === $verId,
        'assignQaTester sends exact payload'
    );

    // 2e. Validation guard on invalid tester UUID
    $badUuidCaught = false;
    try {
        $client->assignQaTester($session, 'not-a-uuid', $appId, $verId, $store);
    } catch (CentralBridgeError $e) {
        $badUuidCaught = $e->errorCode === 'validation_failed';
    }
    $check($badUuidCaught, 'assignQaTester rejects invalid tester_profile_id before HTTP call');

    // 2f. Web Application (WEB_APPLICATION) offer activation & gallery listing normalization
    $offerId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    $listingId = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $offerId, 'listing_id' => $listingId, 'status' => 'OPEN'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $webActivated = $client->activateSalesOffer($session, $appId, [
        'sku_id' => 'MONTHLY_PREMIUM',
        'rebate_percent' => '0',
        'web_app_mode' => '1',
        'web_domain_limit' => '5',
    ], $store);
    $check($webActivated['offer_id'] === $offerId, 'Web Application offer activated');
    $wReq = end($captured);
    $wBody = json_decode((string) $wReq->body, true, 16, JSON_THROW_ON_ERROR);
    $check($wBody['covered_platforms'] === ['WEB'] && $wBody['web_domain_limit'] === 5, 'web_app_mode enforces WEB-only covered_platforms and web_domain_limit');

    $badWebOfferCaught = false;
    try {
        $client->activateSalesOffer($session, $appId, [
            'sku_id' => 'MONTHLY_PREMIUM',
            'rebate_percent' => '0',
            'covered_platforms' => ['WEB', 'MACOS'],
            'web_domain_limit' => '3',
        ], $store);
    } catch (CentralBridgeError $e) {
        $badWebOfferCaught = $e->errorCode === 'web_offer_invalid';
    }
    $check($badWebOfferCaught, 'web_domain_limit with non-WEB platform rejected before HTTP call');

    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [[
            'id' => $listingId,
            'application_id' => $appId,
            'organization_id' => $orgId,
            'status' => 'OPEN',
            'offers' => [[
                'id' => $offerId,
                'title' => 'Web SaaS Plan',
                'status' => 'OPEN',
                'discount_percent' => 0,
                'sku_id' => 'MONTHLY_PREMIUM',
                'license_definition' => [
                    'pricing' => ['amount_minor' => 1990, 'currency' => 'EUR', 'billing_period' => 'MONTHLY'],
                    'license_terms' => [
                        'license_type' => 'INDIVIDUAL',
                        'runtime_term' => 'SUBSCRIPTION',
                        'covered_platforms' => ['WEB'],
                        'web_domain_limit' => 5,
                    ],
                ],
                'checkout_ready' => true,
            ]],
        ]], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $listings = $client->listGalleryListings($session, $store)['items'];
    $check(
        $listings[0]['offers'][0]['covered_platforms'] === ['WEB']
            && $listings[0]['offers'][0]['web_domain_limit'] === 5
            && $listings[0]['offers'][0]['runtime_term'] === 'SUBSCRIPTION',
        'listGalleryListings exposes covered_platforms, web_domain_limit, and runtime_term'
    );
} finally {
    @unlink($tmpDir . '/var/dev-session.json');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir);
}

// 3. Compile updated Twig templates
$twig = new TwigEnvironment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
foreach (['developer_bridge/admin.twig', 'developer_bridge/app_new.twig', 'developer_bridge/app_detail.twig'] as $tpl) {
    $twig->load($tpl);
    $check(true, 'Twig template compiles: ' . $tpl);
}

echo "OK: central-qa-m7-unit ({$pass} assertions)\n";
