<?php
declare(strict_types=1);
// Synthetic central contract fixture. Never use as a production service.
const APP = '11111111-1111-4111-8111-111111111111';
const OTHER = '22222222-2222-4222-8222-222222222222';
const PAID = '33333333-3333-4333-8333-333333333333';
const FREE = '44444444-4444-4444-8444-444444444444';
const TRIAL = '55555555-5555-4555-8555-555555555555';
const ORDER = '66666666-6666-4666-8666-666666666666';
const FREE_ORDER = '77777777-7777-4777-8777-777777777777';
const URL = 'https://checkout.stripe.com/c/pay/cs_test_fixture#fixture';

function send(int $status, array $data = [], array $meta = []): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['data' => $data, 'meta' => $meta], JSON_THROW_ON_ERROR);
    exit;
}
function offer(string $id, string $title, int $minor, string $model): array
{
    return [
        'id' => $id, 'title' => $title, 'discount_percent' => 0, 'checkout_ready' => true,
        'license_definition' => [
            'revision' => 1,
            'license_terms' => [
                'edition_id' => 'standard', 'license_type' => 'DEVICE', 'covered_platforms' => ['WINDOWS','MACOS'],
                'seats' => 1, 'devices_per_seat' => 2,
            ] + ($model === 'TRIAL' ? ['trial_days' => 14] : []),
            'pricing' => ['amount_minor' => $minor, 'currency' => 'EUR', 'billing_period' => $model === 'YEARLY' ? 'YEARLY' : 'ONE_TIME'],
            'billing_model' => $model, 'support_pricing' => null,
        ],
    ];
}
$mode = is_file('/tmp/fonitas-fixture-mode') ? trim((string) file_get_contents('/tmp/fonitas-fixture-mode')) : '';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$runtimeRequest = $path === '/.well-known/jwks.json' || (is_string($path) && str_starts_with($path, '/api/v1/license/selfhosted/'));
if (($_SERVER['HTTPS'] ?? '') !== 'on'
    || (!$runtimeRequest && ($_SERVER['HTTP_ORIGIN'] ?? '') !== getenv('FIXTURE_ORIGIN'))
    || ($runtimeRequest && (isset($_SERVER['HTTP_ORIGIN']) || isset($_SERVER['HTTP_COOKIE'])))) {
    send(403);
}
$method = $_SERVER['REQUEST_METHOD'];
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
$body = $method === 'POST' ? json_decode((string) file_get_contents('php://input'), true) : null;
// Synthetic Ed25519 key belongs to this isolated CI fixture only.
if ($path === '/.well-known/jwks.json' || str_starts_with($path, '/api/v1/license/selfhosted/')) {
    $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $pair = sodium_crypto_sign_seed_keypair(hash('sha256', 'isolated runtime fixture key', true));
    $public = sodium_crypto_sign_publickey($pair);
    $kid = substr(hash('sha256', $public), 0, 16);
    if ($path === '/.well-known/jwks.json' && $method === 'GET') {
        header('Content-Type: application/json');
        echo json_encode(['keys'=>[['kty'=>'OKP','crv'=>'Ed25519','use'=>'sig','alg'=>'EdDSA','kid'=>$kid,'x'=>$encode($public)]]], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($mode === 'runtime_offline') { send(503); }
    if ($mode === 'runtime_suspended') { send(403); }
    if ($method !== 'POST' || !is_array($body) || ($body['origin'] ?? null) !== getenv('FIXTURE_ORIGIN')) { send(400); }
    $credentialFile = '/tmp/fonitas-runtime-fixture';
    if ($path === '/api/v1/license/selfhosted/enroll') {
        if ($auth !== null || ($body['enrollment_key'] ?? null) !== 'fsh_e_'.str_repeat('a',64)
            || !is_string($body['runtime_token'] ?? null) || !preg_match('/^fsh_r_[0-9a-f]{64}$/D',$body['runtime_token'])) { send(401); }
        file_put_contents($credentialFile, hash('sha256',$body['runtime_token']), LOCK_EX);
    } elseif ($path === '/api/v1/license/selfhosted/refresh') {
        if (!is_string($auth) || !preg_match('/^Bearer (fsh_r_[0-9a-f]{64})$/D',$auth,$match)
            || !is_file($credentialFile) || file_get_contents($credentialFile) !== hash('sha256',$match[1])) { send(401); }
    } else { send(404); }
    $now = time();
    $claims = ['iss'=>(getenv('FIXTURE_ISSUER') ?: 'https://fonitas-fixture'),'sub'=>APP,'aud'=>'fonitas-selfhosted-runtime','purpose'=>'SELFHOSTED_PLATFORM',
        'jti'=>ORDER,'kid'=>$kid,'installation_id'=>OTHER,'organization_id'=>PAID,'origin'=>getenv('FIXTURE_ORIGIN'),'generation'=>1,
        'status'=>'TRIAL','iat'=>$now,'nbf'=>$now,'exp'=>$now+86400,'valid_until'=>$now+1209600,
        'offline_grace_until'=>$now+86400,'refresh_after'=>$now+3600];
    $input = $encode(json_encode(['typ'=>'JWT','alg'=>'EdDSA','kid'=>$kid],JSON_THROW_ON_ERROR)) . '.' . $encode(json_encode($claims,JSON_THROW_ON_ERROR));
    send(200, ['token'=>$input . '.' . $encode(sodium_crypto_sign_detached($input,sodium_crypto_sign_secretkey($pair))), 'claims'=>$claims]);
}
if ($path === '/api/v1/developer-panels/oem/activate' && $method === 'POST') {
    if ($auth !== null || !is_array($body)) { send(400); }
    if ($body === ['connection_key' => 'fpk_' . str_repeat('a',64)]) {
        send(200, ['installation_token' => 'fpi_' . str_repeat('b', 64)]);
    }
    if ($body === ['connection_key' => 'fpk_' . str_repeat('c',64)]) {
        send(200, ['installation_token' => 'fpi_' . str_repeat('d', 64)]);
    }
    send(400);
}
if ($path === '/api/v1/developer-panels/oem/application' && $method === 'GET') {
    if ($mode === 'revoked') { send(401); }
    if ($auth === 'Bearer fpi_' . str_repeat('b',64)) {
        send(200, ['application' => ['public_id' => $mode === 'wrong_binding' ? OTHER : APP, 'name' => 'Fixture application', 'slug' => 'fixture', 'status' => 'PUBLISHED']]);
    }
    if ($auth === 'Bearer fpi_' . str_repeat('d',64)) {
        send(200, ['application' => ['public_id' => OTHER, 'name' => 'Second studio app', 'slug' => 'second-app', 'status' => 'PUBLISHED']]);
    }
    send(401);
}
$paid = offer(PAID,'Professional yearly',5500,'YEARLY');
$free = offer(FREE,'Free edition',0,'FREEMIUM');
$trial = offer(TRIAL,'Trial edition',0,'TRIAL');
$paid2Id = '33333333-3333-4333-8333-333333333334';
$order2Id = '66666666-6666-4666-8666-666666666667';
$paid2 = offer($paid2Id,'Second app yearly',2900,'YEARLY');
if ($path === '/api/v1/catalog/applications' && $method === 'GET') {
    if ($auth !== null || $_GET !== ['page'=>'1','per_page'=>'50']) { send(400); }
    $listings = [[
        'id' => '88888888-8888-4888-8888-888888888888', 'application_id' => $mode === 'foreign_catalogue' ? OTHER : APP,
        'name' => 'Fixture app', 'offers' => [$paid, $free, $trial, ['id' => '99999999-9999-4999-8999-999999999999', 'title' => 'Unsupported legacy', 'checkout_ready' => true]],
    ]];
    if ($mode === 'multi_app') {
        $listings[] = [
            'id' => '88888888-8888-4888-8888-888888888889', 'application_id' => OTHER,
            'name' => 'Second studio app', 'offers' => [$paid2],
        ];
    }
    send(200, $listings, ['page'=>1,'per_page'=>50,'total'=>count($listings),'last_page'=>1]);
}
if (preg_match('#^/api/v1/developer-panels/oem/purchases/([0-9a-f-]{36})/(attach|view|revoke|billing|invoice|subscription|subscription/cancel|subscription/resume|subscription/change-plan)$#D', $path, $match) && $method === 'POST') {
    $licenseId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $licenseId2 = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    if ($mode === 'revoked') { send(401); }
    $isSecond = $match[1] === $licenseId2;
    $expectedAuth = $isSecond ? 'Bearer fpi_'.str_repeat('d',64) : 'Bearer fpi_'.str_repeat('b',64);
    $expectedApp = $isSecond ? OTHER : APP;
    $expectedLicense = $isSecond ? $licenseId2 : $licenseId;
    $signed = 'https://fonitas-fixture/api/v1/license/purchases/'.$expectedLicense.'?delivery=fixture&_expiration=9999999999&_hash=synthetic';
    if ($auth !== $expectedAuth) { send(401); }
    if ($match[1] !== $expectedLicense || !is_array($body) || !is_string($body['grant_token'] ?? null) || !preg_match('/^fpg_[0-9a-f]{64}$/D', $body['grant_token'])) { send(404); }
    $grantFile = $isSecond ? '/tmp/fonitas-grant-fixture-2' : '/tmp/fonitas-grant-fixture';
    $manageFile = $grantFile.'-manage';
    $stored = is_file($grantFile) ? file_get_contents($grantFile) : null;
    $hash = hash('sha256',$body['grant_token']);
    if ($match[2] === 'attach') {
        $keys = array_keys($body);
        $validKeys = $keys === ['signed_url','buyer_email','grant_token'] || $keys === ['signed_url','buyer_email','grant_token','allow_subscription_management'];
        if (!$validKeys || $body['signed_url'] !== $signed || $body['buyer_email'] !== 'customer@example.test' || ($stored !== null && $stored !== $hash)) { send(404); }
        file_put_contents($grantFile,$hash,LOCK_EX);
        if (($body['allow_subscription_management'] ?? false) === true) {
            file_put_contents($manageFile, '1', LOCK_EX);
        }
        if ($mode === 'grant_lost_response') { send(503); }
        http_response_code(204); exit;
    }
    $expectedKeys = match ($match[2]) {
        'invoice' => ['grant_token','invoice_id'],
        'subscription/change-plan' => ['grant_token','target_offer_id'],
        default => ['grant_token'],
    };
    if (array_keys($body) !== $expectedKeys) { send(400); }
    if ($match[2] === 'revoke') {
        if ($stored === $hash) { file_put_contents($grantFile,'revoked',LOCK_EX); @unlink($manageFile); }
        http_response_code(204); exit;
    }
    if ($stored !== $hash) { send(404); }
    if ($match[2] === 'billing') {
        send(200, [
            'license_id'=>$expectedLicense, 'checkout_id'=>$isSecond ? $order2Id : ORDER, 'application_id'=>$mode === 'foreign_billing' ? OTHER : $expectedApp,
            'status'=>'PAID', 'provider'=>'STRIPE', 'currency'=>'EUR', 'checkout_net_amount'=>'10.0000',
            'paid_at'=>'2026-12-01T00:00:00+00:00', 'paid_period_until'=>'2027-01-01T00:00:00+00:00',
            'has_subscription'=>true, 'invoices'=>[['id'=>'in_fixture_1','paid_period_until'=>'2027-01-01T00:00:00+00:00']],
            'invoices_truncated'=>false, 'customer_id'=>'cus_private_fixture',
        ]);
    }
    if ($match[2] === 'invoice') {
        if ($body['invoice_id'] !== 'in_fixture_1') { send(404); }
        send(200, ['license_id'=>$expectedLicense,'invoice_id'=>'in_fixture_1','url'=>$mode === 'invalid_invoice_url' ? 'https://invoice.stripe.com.evil.example/i/fixture' : 'https://invoice.stripe.com/i/fixture']);
    }
    if ($match[2] === 'subscription') {
        send(200, ['license_id'=>$expectedLicense,'status'=>'active','cancel_at_period_end'=>true,'can_manage'=>is_file($manageFile),'subscription_id'=>'sub_private_fixture']);
    }
    if (in_array($match[2], ['subscription/cancel','subscription/resume','subscription/change-plan'], true)) {
        if (!is_file($manageFile)) { send(404); }
        if ($match[2] === 'subscription/cancel') {
            send(200, ['license_id'=>$expectedLicense,'status'=>'active','cancel_at_period_end'=>true]);
        }
        if ($match[2] === 'subscription/resume') {
            send(200, ['license_id'=>$expectedLicense,'status'=>'active','cancel_at_period_end'=>false]);
        }
        send(200, ['license_id'=>$expectedLicense,'status'=>'active','cancel_at_period_end'=>false,'target_offer_id'=>$body['target_offer_id']]);
    }
    send(200, [
        'id' => $expectedLicense, 'application_id' => $mode === 'foreign_grant' ? OTHER : $expectedApp,
        'checkout_id' => $isSecond ? $order2Id : ORDER, 'validity' => ['status' => $mode === 'expired_grant_license' ? 'EXPIRED' : 'ACTIVE', 'application_id' => $expectedApp, 'edition_id' => 'standard', 'runtime_valid_until' => '2027-01-01T00:00:00+00:00'],
        'billing_model'=>'YEARLY','issued_at'=>'2026-12-01T00:00:00+00:00',
    ]);
}
if ($path === '/api/v1/developer-panels/oem/checkouts/reconcile' && $method === 'POST') {
    if ($mode === 'revoked') { send(401); }
    $isSecond = $auth === 'Bearer fpi_'.str_repeat('d',64);
    if (!$isSecond && $auth !== 'Bearer fpi_'.str_repeat('b',64)) { send(401); }
    $allowedOffers = $isSecond ? [$paid2Id] : [PAID,FREE,TRIAL];
    if (!is_array($body) || array_keys($body) !== ['offer_id','buyer_email','idempotency_key']
        || $body['buyer_email'] !== 'customer@example.test' || !in_array($body['offer_id'], $allowedOffers, true)
        || !is_string($body['idempotency_key']) || !preg_match('/^[0-9a-f]{64}$/D', $body['idempotency_key'])) { send(404); }
    $keyFile = '/tmp/fonitas-key-'.$body['offer_id'];
    if ($mode === 'reconcile_unknown' || !is_file($keyFile) || file_get_contents($keyFile) !== $body['idempotency_key']) { send(404); }
    $stripe = $body['offer_id'] === PAID || $body['offer_id'] === $paid2Id;
    $status = !$stripe || $mode === 'reconcile_paid' ? 'PAID' : ($mode === 'reconcile_failed' ? 'FAILED' : 'PENDING');
    $url = $stripe && $status === 'PENDING' && $mode !== 'reconcile_no_link' ? URL : null;
    send(200, [
        'checkout_id'=>$mode === 'reconcile_wrong_ref' ? OTHER : ($isSecond ? $order2Id : ($stripe ? ORDER : FREE_ORDER)),
        'application_id'=>$mode === 'reconcile_foreign' ? OTHER : ($isSecond ? OTHER : APP),
        'offer_id'=>$body['offer_id'], 'status'=>$status, 'provider'=>$stripe ? 'STRIPE' : 'FREE',
        'paid_at'=>$status === 'PAID' ? '2026-12-01T00:00:00+00:00' : null,
        'checkout_url'=>$mode === 'reconcile_evil' ? 'https://checkout.stripe.com.evil.example/c/pay/cs_test_bad' : $url,
        'private_key'=>$body['idempotency_key'],
    ]);
}
if ($path === '/api/v1/developer-panels/oem/checkouts/replace' && $method === 'POST') {
    if ($mode === 'revoked') { send(401); }
    $isSecond = $auth === 'Bearer fpi_'.str_repeat('d',64);
    if (!$isSecond && $auth !== 'Bearer fpi_'.str_repeat('b',64)) { send(401); }
    $allowedOffers = $isSecond ? [$paid2Id] : [PAID];
    if (!is_array($body) || array_keys($body) !== ['offer_id','buyer_email','idempotency_key','replacement_key']
        || $body['buyer_email'] !== 'customer@example.test' || !in_array($body['offer_id'], $allowedOffers, true)
        || !is_string($body['idempotency_key']) || !preg_match('/^[0-9a-f]{64}$/D', $body['idempotency_key'])
        || !is_string($body['replacement_key']) || !preg_match('/^[0-9a-f]{64}$/D', $body['replacement_key'])
        || $body['idempotency_key'] === $body['replacement_key']) { send(404); }
    $keyFile = '/tmp/fonitas-key-'.$body['offer_id'];
    if ($mode === 'replace_paid') { send(409); }
    if (!is_file($keyFile) || file_get_contents($keyFile) !== $body['idempotency_key']) { send(404); }
    file_put_contents($keyFile, $body['replacement_key'], LOCK_EX);
    send(200, [
        'checkout_id'=>'99999999-9999-4999-8999-999999999999',
        'replaced_checkout_id'=>$isSecond ? $order2Id : ORDER,
        'application_id'=>$isSecond ? OTHER : APP,
        'offer_id'=>$body['offer_id'],
        'status'=>'PENDING',
        'provider'=>'STRIPE',
        'checkout_url'=>'https://checkout.stripe.com/c/pay/cs_test_replaced',
    ]);
}
if ($path === '/api/v1/payments/checkouts' && $method === 'POST') {
    if ($auth !== null || !is_array($body) || array_keys($body) !== ['offer_id','buyer_email','currency','idempotency_key']
        || $body['buyer_email'] !== 'customer@example.test' || $body['currency'] !== 'EUR'
        || !is_string($body['idempotency_key']) || !preg_match('/^[0-9a-f]{64}$/D', $body['idempotency_key'])) {
        send(400);
    }
    $selected = match ($body['offer_id']) { PAID => $paid, FREE => $free, TRIAL => $trial, $paid2Id => $paid2, default => null };
    if ($selected === null) { send(400); }
    $isSecond = $body['offer_id'] === $paid2Id;
    $paidOffer = $body['offer_id'] === PAID || $isSecond;
    $keyFile = '/tmp/fonitas-key-' . $body['offer_id'];
    $first = !is_file($keyFile);
    if ($first) {
        file_put_contents($keyFile, $body['idempotency_key'], LOCK_EX);
    } elseif (file_get_contents($keyFile) !== $body['idempotency_key']) {
        send(409);
    }
    if ($mode === 'fail_once' && $first) { send(503); }
    $definition = $selected['license_definition'];
    send(201, [
        'id' => $isSecond ? $order2Id : ($paidOffer ? ORDER : FREE_ORDER), 'application_id' => $isSecond ? OTHER : APP, 'offer_id' => $selected['id'],
        'buyer_email' => $body['buyer_email'], 'currency' => 'EUR',
        'purchase_snapshot' => $definition['license_terms'] + ['revision'=>1,'pricing'=>$definition['pricing'],'billing_model'=>$definition['billing_model'],'support_pricing'=>null],
        'provider' => $paidOffer ? 'STRIPE' : 'FREE', 'status' => $paidOffer ? 'PENDING' : 'PAID',
        'checkout_url' => $paidOffer ? ($mode === 'evil_url' ? 'https://checkout.stripe.com.evil.example/c/pay/cs_test_bad' : URL) : null,
    ]);
}
send(404);
