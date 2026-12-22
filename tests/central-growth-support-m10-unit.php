<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\DeveloperBridge\{
    CentralApiClient,
    CentralBridgeError,
    CentralGrowthSupportClient,
    CentralGrowthSupportController,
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
$reqId = '44444444-4444-4444-8444-444444444444';
$campId = '55555555-5555-4555-8555-555555555555';
$wsId = '66666666-6666-4666-8666-666666666666';
$ticketId = '77777777-7777-4777-8777-777777777777';
$msgId = '88888888-8888-4888-8888-888888888888';
$attrId = '99999999-9999-4999-8999-999999999999';

// 1. M10 routes & POST allowlist
$check(CentralGrowthSupportController::route('/en/admin/fonitas/marketing') === ['en', 'marketing_dashboard', []], 'GET en marketing dashboard');
$check(CentralGrowthSupportController::route('/de/admin/fonitas/support') === ['de', 'support_dashboard', []], 'GET de support dashboard');
$check(CentralGrowthSupportController::route('/en/admin/fonitas/marketing/requests/create') === ['en', 'request_create', []], 'POST request_create');
$check(
    CentralGrowthSupportController::route('/en/admin/fonitas/marketing/requests/' . $reqId . '/submit')
        === ['en', 'request_submit', ['request_id' => $reqId]],
    'POST request_submit'
);
$check(CentralGrowthSupportController::route('/de/admin/fonitas/marketing/campaigns/create') === ['de', 'campaign_create', []], 'POST campaign_create');
$check(
    CentralGrowthSupportController::route('/en/admin/fonitas/marketing/campaigns/' . $campId . '/discount-codes')
        === ['en', 'campaign_discount_codes', ['campaign_id' => $campId]],
    'POST campaign_discount_codes'
);
$check(
    CentralGrowthSupportController::route('/en/admin/fonitas/support/workspaces/' . $wsId . '/tickets/create')
        === ['en', 'ticket_create', ['workspace_id' => $wsId]],
    'POST ticket_create'
);
$check(
    CentralGrowthSupportController::route('/de/admin/fonitas/support/tickets/' . $ticketId . '/messages')
        === ['de', 'ticket_message', ['ticket_id' => $ticketId]],
    'POST ticket_message'
);
$check(CentralGrowthSupportController::allowsPost('/en/admin/fonitas/marketing') === false, 'marketing dashboard rejects POST');
$check(CentralGrowthSupportController::allowsPost('/en/admin/fonitas/support') === false, 'support dashboard rejects POST');
$check(CentralGrowthSupportController::allowsPost('/en/admin/fonitas/support/tickets/' . $ticketId . '/messages') === true, 'ticket message allows POST');
$check(CentralGrowthSupportController::route('/en/admin/fonitas/support/tickets/bad-uuid/messages') === null, 'invalid ticket UUID rejected');

// 2. Mocked CentralGrowthSupportClient API tests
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

$tmpDir = sys_get_temp_dir() . '/fonitas-m10-' . bin2hex(random_bytes(4));
mkdir($tmpDir . '/var', 0700, true);

try {
    $store = new CentralSessionStore($tmpDir, $tmpDir . '/var/dev-session.json');
    $api = new CentralApiClient($config, new ApiClient($config->base, $fakeHttp));
    $client = new CentralGrowthSupportClient($api);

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

    // 2a. Marketing Request create & submit
    $queue[] = new HttpResponse(201, ['content-type' => ['application/json']], json_encode(['data' => ['id' => $reqId, 'status' => 'DRAFT'], 'meta' => []], JSON_THROW_ON_ERROR), 0.01);
    $createdReq = $client->createMarketingRequest($session, [
        'application_id' => $appId,
        'type' => 'CAMPAIGN',
        'budget' => '500.00',
        'currency' => 'EUR',
        'description' => 'Q1 Launch Campaign',
    ], $store);
    $check($createdReq['request_id'] === $reqId, 'createMarketingRequest succeeds');

    $queue[] = new HttpResponse(200, ['content-type' => ['application/json']], json_encode(['data' => ['id' => $reqId, 'status' => 'SUBMITTED'], 'meta' => []], JSON_THROW_ON_ERROR), 0.01);
    $client->submitMarketingRequest($session, $reqId, $store);
    $check(str_ends_with(end($captured)->url, '/marketing/requests/' . $reqId . '/submit'), 'submitMarketingRequest hits endpoint');

    // 2b. Campaign create + channel + promotion + discount code
    $queue[] = new HttpResponse(201, ['content-type' => ['application/json']], json_encode(['data' => ['id' => $campId, 'status' => 'DRAFT'], 'meta' => []], JSON_THROW_ON_ERROR), 0.01);
    $createdCamp = $client->createMarketingCampaign($session, [
        'application_id' => $appId,
        'name' => 'Winter Launch',
        'objective' => 'Grow paid users',
        'budget' => '1000.00',
        'currency' => 'EUR',
        'starts_at' => '2026-12-22',
        'ends_at' => '2027-01-31',
    ], $store);
    $check($createdCamp['campaign_id'] === $campId, 'createMarketingCampaign succeeds');

    $queue[] = new HttpResponse(201, ['content-type' => ['application/json']], '{"data":{"channel":"WEB","status":"ACTIVE"},"meta":{}}', 0.01);
    $client->addCampaignChannel($session, $campId, 'web', $store);
    $check(str_ends_with(end($captured)->url, '/marketing/campaigns/' . $campId . '/channels'), 'addCampaignChannel hits endpoint');

    $queue[] = new HttpResponse(201, ['content-type' => ['application/json']], '{"data":{"type":"PERCENT","value":"20.00"},"meta":{}}', 0.01);
    $client->addCampaignPromotion($session, $campId, ['type' => 'PERCENT', 'value' => '20.00', 'starts_at' => '2026-12-22', 'ends_at' => '2027-01-15'], $store);
    $check(str_ends_with(end($captured)->url, '/marketing/campaigns/' . $campId . '/promotions'), 'addCampaignPromotion hits endpoint');

    $queue[] = new HttpResponse(201, ['content-type' => ['application/json']], '{"data":{"code":"SAVE20"},"meta":{}}', 0.01);
    $client->addCampaignDiscountCode($session, $campId, [
        'code' => 'save20',
        'discount_type' => 'PERCENT',
        'value' => '20.00',
        'max_redemptions' => '100',
        'starts_at' => '2026-12-22',
        'ends_at' => '2027-01-15',
    ], $store);
    $codeBody = json_decode((string) end($captured)->body, true, 16, JSON_THROW_ON_ERROR);
    $check($codeBody['code'] === 'SAVE20' && $codeBody['max_redemptions'] === 100, 'addCampaignDiscountCode uppercases code');

    // 2c. Influencer Attributions
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [['id' => $attrId, 'link_id' => $reqId, 'source' => 'youtube', 'external_id' => 'ord_1', 'reported_at' => '2026-12-22T09:00:00Z']], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $attrs = $client->listInfluencerAttributions($session, $store)['items'];
    $check(count($attrs) === 1 && $attrs[0]['source'] === 'youtube', 'listInfluencerAttributions returns rows');

    // 2d. Developer -> Fonitas Support Workspaces, Tickets, Messages
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [['public_id' => $wsId, 'slug' => 'fonitas-dev', 'name' => 'Fonitas Developer Support', 'status' => 'ACTIVE', 'default_locale' => 'en']], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $workspaces = $client->listSupportWorkspaces($session, $store)['items'];
    $check(count($workspaces) === 1 && $workspaces[0]['id'] === $wsId, 'listSupportWorkspaces returns workspaces');

    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['public_id' => $ticketId, 'workspace_id' => $wsId, 'subject' => 'Payout Help', 'status' => 'OPEN'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $createdTicket = $client->createSupportTicket($session, $wsId, [
        'subject' => 'Payout Help',
        'category' => 'billing',
        'priority' => 'HIGH',
        'application_id' => $appId,
    ], $store);
    $check($createdTicket['ticket_id'] === $ticketId, 'createSupportTicket returns ticket_id');

    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['public_id' => $msgId, 'ticket_id' => $ticketId, 'message' => 'Hello Fonitas', 'message_type' => 'COMMENT'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $client->addTicketMessage($session, $ticketId, 'Hello Fonitas', $store);
    $msgBody = json_decode((string) end($captured)->body, true, 16, JSON_THROW_ON_ERROR);
    $check($msgBody['message'] === 'Hello Fonitas' && $msgBody['message_type'] === 'COMMENT', 'addTicketMessage sends COMMENT payload');

    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [['public_id' => $msgId, 'sender_id' => $orgId, 'message' => 'Hello Fonitas', 'message_type' => 'COMMENT', 'created_at' => '2026-12-22T09:05:00Z']], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $msgs = $client->listTicketMessages($session, $ticketId, $store)['items'];
    $check(count($msgs) === 1 && $msgs[0]['message'] === 'Hello Fonitas', 'listTicketMessages returns thread');

    // 2e. Validation guard on invalid discount code
    $badCode = false;
    try {
        $client->addCampaignDiscountCode($session, $campId, ['code' => '!!', 'discount_type' => 'PERCENT', 'value' => '10', 'starts_at' => '2026-12-22', 'ends_at' => '2026-12-31'], $store);
    } catch (CentralBridgeError $e) {
        $badCode = $e->errorCode === 'validation_failed';
    }
    $check($badCode, 'invalid discount code rejected before HTTP call');
} finally {
    @unlink($tmpDir . '/var/dev-session.json');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir);
}

// 3. Compile updated Twig templates
$twig = new TwigEnvironment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
foreach (['admin/_tabs.twig', 'developer_bridge/admin.twig', 'developer_bridge/central_marketing.twig', 'developer_bridge/central_support.twig'] as $tpl) {
    $twig->load($tpl);
    $check(true, 'Twig template compiles: ' . $tpl);
}

echo "OK: central-growth-support-m10-unit ({$pass} assertions)\n";
