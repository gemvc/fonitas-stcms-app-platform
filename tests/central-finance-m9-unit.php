<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\DeveloperBridge\{
    CentralApiClient,
    CentralBridgeError,
    CentralFinanceClient,
    CentralFinanceController,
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
$contractId = '44444444-4444-4444-8444-444444444444';
$revId = '55555555-5555-4555-8555-555555555555';
$refundId = '66666666-6666-4666-8666-666666666666';
$calcId = '77777777-7777-4777-8777-777777777777';
$settlementId = '88888888-8888-4888-8888-888888888888';

// 1. M9 Finance routes & POST allowlist
$check(CentralFinanceController::route('/en/admin/finance') === ['en', 'dashboard', []], 'GET en finance dashboard');
$check(CentralFinanceController::route('/de/admin/finance') === ['de', 'dashboard', []], 'GET de finance dashboard');
$check(CentralFinanceController::route('/en/admin/finance/calculations/create') === ['en', 'calculation_create', []], 'POST calculation_create');
$check(CentralFinanceController::route('/en/admin/finance/refunds/create') === ['en', 'refund_create', []], 'POST refund_create');
$check(CentralFinanceController::route('/en/admin/finance/settlements/calculate') === ['en', 'settlement_calculate', []], 'POST settlement_calculate');
$check(
    CentralFinanceController::route('/de/admin/finance/settlements/' . $settlementId . '/generate-statement')
        === ['de', 'statement_generate', ['settlement_id' => $settlementId]],
    'POST statement_generate'
);
$check(
    CentralFinanceController::route('/en/admin/finance/settlements/' . $settlementId . '/request-payment')
        === ['en', 'payment_request', ['settlement_id' => $settlementId]],
    'POST payment_request'
);
$check(
    CentralFinanceController::route('/en/admin/finance/settlements/' . $settlementId . '/retry-payment')
        === ['en', 'payment_retry', ['settlement_id' => $settlementId]],
    'POST payment_retry'
);
$check(CentralFinanceController::allowsPost('/en/admin/finance') === false, 'dashboard rejects POST');
$check(CentralFinanceController::allowsPost('/en/admin/finance/settlements/' . $settlementId . '/request-payment') === true, 'request-payment allows POST');
$check(CentralFinanceController::route('/en/admin/finance/settlements/bad-uuid/request-payment') === null, 'invalid settlement UUID rejected');

// 2. Exact minor-unit balance summary calculation (no float drift)
$summary = CentralFinanceClient::summarizeSettlements([
    ['currency' => 'EUR', 'gross_revenue' => '100.10', 'owner_share' => '70.07', 'status' => 'PAID'],
    ['currency' => 'EUR', 'gross_revenue' => '50.20', 'owner_share' => '35.14', 'status' => 'APPROVED'],
    ['currency' => 'USD', 'gross_revenue' => '25.00', 'owner_share' => '17.50', 'status' => 'PAYMENT_PENDING'],
]);
$check(count($summary) === 2, 'summary groups by currency');
$check(
    $summary[0]['currency'] === 'EUR'
        && $summary[0]['gross_total'] === '150.30'
        && $summary[0]['owner_share_total'] === '105.21'
        && $summary[0]['paid_total'] === '70.07'
        && $summary[0]['pending_payout_total'] === '35.14',
    'EUR minor-unit totals exact'
);
$check($summary[1]['currency'] === 'USD' && $summary[1]['pending_payout_total'] === '17.50', 'USD pending balance exact');

// 3. Mocked CentralFinanceClient API tests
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

$tmpDir = sys_get_temp_dir() . '/fonitas-m9-' . bin2hex(random_bytes(4));
mkdir($tmpDir . '/var', 0700, true);

try {
    $store = new CentralSessionStore($tmpDir, $tmpDir . '/var/dev-session.json');
    $api = new CentralApiClient($config, new ApiClient($config->base, $fakeHttp));
    $finance = new CentralFinanceClient($api);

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

    // 3a. listRevenue with application filter
    $queue[] = new HttpResponse(
        200,
        ['content-type' => ['application/json']],
        json_encode(['data' => [[
            'id' => $revId,
            'application_id' => $appId,
            'store' => 'STRIPE',
            'external_transaction_id' => 'ch_123',
            'transaction_type' => 'SALE',
            'gross_amount' => '19.90',
            'currency' => 'EUR',
            'transaction_at' => '2026-12-20T10:00:00Z',
        ]], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $revs = $finance->listRevenue($session, $appId, $store)['items'];
    $check(count($revs) === 1 && $revs[0]['gross_amount'] === '19.90', 'listRevenue returns transactions');
    $rReq = end($captured);
    $check(str_contains($rReq->url, '/finance/revenue?application_id=' . $appId), 'listRevenue appends application_id query');

    // 3b. calculateRevenue & recordRefund
    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $calcId, 'application_id' => $appId, 'gross_revenue' => '19.90', 'distributable_revenue' => '15.00', 'currency' => 'EUR'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $calc = $finance->calculateRevenue($session, [
        'application_id' => $appId,
        'contract_id' => $contractId,
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-31',
        'currency' => 'EUR',
    ], $store);
    $check($calc['calculation']['id'] === $calcId, 'calculateRevenue returns calculation id');

    $queue[] = new HttpResponse(
        201,
        ['content-type' => ['application/json']],
        json_encode(['data' => ['id' => $refundId, 'revenue_id' => $revId, 'amount' => '5.00', 'currency' => 'EUR'], 'meta' => []], JSON_THROW_ON_ERROR),
        0.01,
    );
    $refund = $finance->recordRefund($session, [
        'revenue_id' => $revId,
        'external_refund_id' => 're_001',
        'amount' => '5.00',
        'currency' => 'EUR',
        'reason' => 'Partial refund',
    ], $store);
    $check($refund['refund']['id'] === $refundId, 'recordRefund returns refund id');

    // 3c. calculateSettlement, listSettlements, generateStatement, requestPayment, retryPayment
    $sampleSettlement = [
        'id' => $settlementId,
        'application_id' => $appId,
        'organization_id' => $orgId,
        'calculation_id' => $calcId,
        'contract_id' => $contractId,
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-31',
        'currency' => 'EUR',
        'gross_revenue' => '19.90',
        'deductions' => '4.90',
        'distributable_revenue' => '15.00',
        'owner_percentage' => '70',
        'owner_share' => '10.50',
        'fonitas_percentage' => '30',
        'fonitas_share' => '4.50',
        'status' => 'APPROVED',
        'statement' => null,
        'payments' => [],
    ];
    $queue[] = new HttpResponse(201, ['content-type' => ['application/json']], json_encode(['data' => $sampleSettlement, 'meta' => []], JSON_THROW_ON_ERROR), 0.01);
    $stCalc = $finance->calculateSettlement($session, $calcId, $store);
    $check($stCalc['settlement']['id'] === $settlementId, 'calculateSettlement succeeds');

    $withStmt = $sampleSettlement;
    $withStmt['statement'] = ['id' => '99999999-9999-4999-8999-999999999999', 'statement_number' => 'ST-2026-001', 'sha256' => str_repeat('a', 64)];
    $queue[] = new HttpResponse(201, ['content-type' => ['application/json']], json_encode(['data' => $withStmt, 'meta' => []], JSON_THROW_ON_ERROR), 0.01);
    $stStmt = $finance->generateStatement($session, $settlementId, $store);
    $check($stStmt['settlement']['statement']['statement_number'] === 'ST-2026-001', 'generateStatement returns statement number');

    $withPay = $withStmt;
    $withPay['status'] = 'PAYMENT_PENDING';
    $queue[] = new HttpResponse(200, ['content-type' => ['application/json']], json_encode(['data' => $withPay, 'meta' => []], JSON_THROW_ON_ERROR), 0.01);
    $stPay = $finance->requestPayment($session, $settlementId, 'BANK_TRANSFER', $store);
    $check($stPay['settlement']['status'] === 'PAYMENT_PENDING', 'requestPayment returns PAYMENT_PENDING');

    $queue[] = new HttpResponse(200, ['content-type' => ['application/json']], json_encode(['data' => $withPay, 'meta' => []], JSON_THROW_ON_ERROR), 0.01);
    $stRetry = $finance->retryPayment($session, $settlementId, $store);
    $check($stRetry['settlement']['id'] === $settlementId, 'retryPayment succeeds');

    // 3d. Validation guard on unsupported payment method
    $badMethod = false;
    try {
        $finance->requestPayment($session, $settlementId, 'CRYPTO', $store);
    } catch (CentralBridgeError $e) {
        $badMethod = $e->errorCode === 'validation_failed';
    }
    $check($badMethod, 'unsupported payment method rejected before HTTP call');
} finally {
    @unlink($tmpDir . '/var/dev-session.json');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir);
}

// 4. Compile updated Twig templates
$twig = new TwigEnvironment(new FilesystemLoader(dirname(__DIR__) . '/templates'));
foreach (['admin/_tabs.twig', 'developer_bridge/admin.twig', 'developer_bridge/finance.twig'] as $tpl) {
    $twig->load($tpl);
    $check(true, 'Twig template compiles: ' . $tpl);
}

echo "OK: central-finance-m9-unit ({$pass} assertions)\n";
