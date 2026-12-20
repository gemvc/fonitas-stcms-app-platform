<?php
declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

use Gemvc\Http\Client\HttpClient;
use Gemvc\Stcms\Core\ApiClient;

final class PurchaseAccessClient
{
    private readonly ApiClient $api;

    public function __construct(private readonly RemoteConfig $config)
    {
        $this->api = new ApiClient($config->base, (new HttpClient())->setTimeouts(3,8), 131072, 16384);
    }

    private function call(Binding $binding, string $license, string $action, #[\SensitiveParameter] array $body): \Gemvc\Http\Client\HttpResponse
    {
        if (!Identifiers::uuid($license) || $binding->base !== $this->config->base || $binding->origin !== $this->config->origin) {
            throw new ContractError('Invalid purchase request.');
        }
        // Confirm exact current app before each grant operation; status is not a
        // sale gate for previously issued purchases.
        $application = (new FonitasClient($this->config))->application($binding->token);
        if ($application->id !== $binding->applicationId) {
            throw new ContractError('Installation scope changed.');
        }
        return $this->api->request('POST', '/developer-panels/oem/purchases/'.$license.'/'.$action, [
            'Origin' => $binding->origin, 'Authorization' => 'Bearer '.$binding->token,
            'Accept' => 'application/json', 'Content-Type' => 'application/json',
        ], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function request(Binding $binding, string $license, string $action, #[\SensitiveParameter] array $body): ?array
    {
        $response = $this->call($binding, $license, $action, $body);
        if ($response->statusCode === 404) {
            return null;
        }
        if ($action !== 'view') {
            if ($response->statusCode !== 204 || $response->body !== '') {
                throw new ContractError('Purchase operation unavailable.');
            }
            return [];
        }
        if ($response->statusCode !== 200 || !preg_match('#^application/json(?:\s*;\s*charset=[a-zA-Z0-9_-]+)?$#iD', $response->header('Content-Type') ?? '')) {
            throw new ContractError('Purchase view unavailable.');
        }
        $decoded = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        $data = $decoded['data'] ?? null;
        $validity = is_array($data) ? ($data['validity'] ?? null) : null;
        if (!is_array($data) || ($data['id'] ?? null) !== $license || ($data['application_id'] ?? null) !== $binding->applicationId
            || !Identifiers::uuid($data['checkout_id'] ?? null) || !is_array($validity)
            || !in_array($validity['status'] ?? null, ['ACTIVE','REVOKED','EXPIRED'], true)
            || (isset($validity['application_id']) && $validity['application_id'] !== $binding->applicationId)
            || (isset($validity['support_active']) && !is_bool($validity['support_active']))) {
            throw new ContractError('Invalid central purchase view.');
        }
        foreach (['runtime_valid_until','support_valid_until','edition_id'] as $name) {
            if (isset($validity[$name]) && (!is_string($validity[$name]) || strlen($validity[$name]) > 128)) {
                throw new ContractError('Invalid purchase validity.');
            }
        }
        if (!is_string($data['issued_at'] ?? null) || strlen($data['issued_at']) > 64
            || (isset($data['billing_model']) && (!is_string($data['billing_model']) || strlen($data['billing_model']) > 64))) {
            throw new ContractError('Invalid central purchase details.');
        }
        // Explicit projection; never pass a raw central response to Twig.
        return [
            'license_id' => $license, 'checkout_id' => $data['checkout_id'], 'status' => $validity['status'],
            'issued_at' => $data['issued_at'], 'billing_model' => $data['billing_model'] ?? null,
            'edition' => $validity['edition_id'] ?? null, 'runtime_until' => $validity['runtime_valid_until'] ?? null,
            'support_until' => $validity['support_valid_until'] ?? null, 'support_active' => $validity['support_active'] ?? null,
        ];
    }

    public function attach(Binding $binding, PurchaseLink $link, string $email, #[\SensitiveParameter] string $token, bool $allowSubscriptionManagement = false): bool
    {
        $payload = ['signed_url'=>$link->url, 'buyer_email'=>$email, 'grant_token'=>$token];
        if ($allowSubscriptionManagement) {
            $payload['allow_subscription_management'] = true;
        }
        return $this->request($binding, $link->licenseId, 'attach', $payload) !== null;
    }

    public function view(Binding $binding, string $license, #[\SensitiveParameter] string $token): ?array
    {
        return $this->request($binding, $license, 'view', ['grant_token'=>$token]);
    }

    public function revoke(Binding $binding, string $license, #[\SensitiveParameter] string $token): bool
    {
        return $this->request($binding, $license, 'revoke', ['grant_token'=>$token]) !== null;
    }

    private function billingRead(Binding $binding, string $license, string $action, #[\SensitiveParameter] array $body): ?array
    {
        $response = $this->call($binding, $license, $action, $body);
        if ($response->statusCode === 404) {
            return null;
        }
        if ($response->statusCode !== 200 || !preg_match('#^application/json(?:\s*;\s*charset=[a-zA-Z0-9_-]+)?$#iD', $response->header('Content-Type') ?? '')) {
            throw new ContractError('Billing unavailable.');
        }
        $decoded = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        $data = $decoded['data'] ?? null;
        if (!is_array($data) || ($data['license_id'] ?? null) !== $license) {
            throw new ContractError('Invalid purchase billing scope.');
        }
        return $data;
    }

    private static function nullableDate(array $data, string $field): bool
    {
        return array_key_exists($field, $data) && ($data[$field] === null
            || (is_string($data[$field]) && strlen($data[$field]) <= 64
                && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $data[$field]) === 1));
    }

    public static function validInvoiceId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\Ain_[a-zA-Z0-9_]{1,250}\z/', $id) === 1;
    }

    public function billing(Binding $binding, string $license, #[\SensitiveParameter] string $token): ?array
    {
        $data = $this->billingRead($binding, $license, 'billing', ['grant_token'=>$token]);
        if ($data === null) {
            return null;
        }
        if (($data['application_id'] ?? null) !== $binding->applicationId || !Identifiers::uuid($data['checkout_id'] ?? null)
            || !in_array($data['status'] ?? null, ['PENDING','PAID','FAILED'], true)
            || !in_array($data['provider'] ?? null, ['STRIPE','FREE'], true) || ($data['currency'] ?? null) !== 'EUR'
            || !is_string($data['checkout_net_amount'] ?? null) || !preg_match('/^\d{1,24}\.\d{4}$/D', $data['checkout_net_amount'])
            || !self::nullableDate($data, 'paid_at') || !self::nullableDate($data, 'paid_period_until')
            || !is_bool($data['has_subscription'] ?? null) || !is_bool($data['invoices_truncated'] ?? null)
            || !is_array($data['invoices'] ?? null) || !array_is_list($data['invoices']) || count($data['invoices']) > 100) {
            throw new ContractError('Invalid billing summary.');
        }
        $invoices = [];
        foreach ($data['invoices'] as $row) {
            if (!is_array($row) || !self::validInvoiceId($row['id'] ?? null) || !self::nullableDate($row, 'paid_period_until') || isset($invoices[$row['id']])) {
                throw new ContractError('Invalid invoice reference.');
            }
            $invoices[$row['id']] = ['id'=>$row['id'],'paid_period_until'=>$row['paid_period_until']];
        }
        if (($data['status'] !== 'PAID' || $data['provider'] !== 'STRIPE') && ($invoices !== [] || $data['has_subscription'] || $data['invoices_truncated'])) {
            throw new ContractError('Unexpected paid billing resources.');
        }
        return [
            'license_id'=>$license, 'checkout_id'=>$data['checkout_id'], 'status'=>$data['status'],
            'provider'=>$data['provider'], 'currency'=>$data['currency'], 'checkout_net_amount'=>$data['checkout_net_amount'],
            'paid_at'=>$data['paid_at'], 'paid_period_until'=>$data['paid_period_until'],
            'has_subscription'=>$data['has_subscription'], 'invoices_truncated'=>$data['invoices_truncated'], 'invoices'=>array_values($invoices),
        ];
    }

    public function invoice(Binding $binding, string $license, string $invoice, #[\SensitiveParameter] string $token): ?array
    {
        if (!self::validInvoiceId($invoice)) {
            throw new ContractError('Invalid invoice reference.');
        }
        $data = $this->billingRead($binding, $license, 'invoice', ['grant_token'=>$token,'invoice_id'=>$invoice]);
        if ($data === null) {
            return null;
        }
        $url = $data['url'] ?? null;
        if (($data['invoice_id'] ?? null) !== $invoice || !is_string($url) || strlen($url) > 4096
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ContractError('Invalid invoice link.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? null) !== 'invoice.stripe.com'
            || ($parts['port'] ?? 443) !== 443 || isset($parts['user']) || isset($parts['pass'])
            || !str_starts_with($parts['path'] ?? '', '/i/')) {
            throw new ContractError('Invalid invoice origin.');
        }
        return ['license_id'=>$license,'invoice_id'=>$invoice,'url'=>$url];
    }

    public function subscription(Binding $binding, string $license, #[\SensitiveParameter] string $token): ?array
    {
        $data = $this->billingRead($binding, $license, 'subscription', ['grant_token'=>$token]);
        if ($data === null) {
            return null;
        }
        return $this->projectSubscription($license, $data, is_bool($data['can_manage'] ?? null) ? $data['can_manage'] : false);
    }

    public function cancelSubscription(Binding $binding, string $license, #[\SensitiveParameter] string $token): ?array
    {
        $data = $this->billingRead($binding, $license, 'subscription/cancel', ['grant_token'=>$token]);
        return $data === null ? null : $this->projectSubscription($license, $data, true);
    }

    public function resumeSubscription(Binding $binding, string $license, #[\SensitiveParameter] string $token): ?array
    {
        $data = $this->billingRead($binding, $license, 'subscription/resume', ['grant_token'=>$token]);
        return $data === null ? null : $this->projectSubscription($license, $data, true);
    }

    public function changeSubscriptionPlan(Binding $binding, string $license, string $targetOfferId, #[\SensitiveParameter] string $token): ?array
    {
        if (!Identifiers::uuid($targetOfferId)) {
            throw new ContractError('Invalid target offer.');
        }
        $data = $this->billingRead($binding, $license, 'subscription/change-plan', ['grant_token'=>$token, 'target_offer_id'=>$targetOfferId]);
        if ($data === null) {
            return null;
        }
        if (($data['target_offer_id'] ?? null) !== $targetOfferId) {
            throw new ContractError('Invalid plan change response.');
        }
        return $this->projectSubscription($license, $data, true) + ['target_offer_id'=>$targetOfferId];
    }

    private function projectSubscription(string $license, array $data, bool $canManage): array
    {
        if (!in_array($data['status'] ?? null, ['incomplete','incomplete_expired','trialing','active','past_due','canceled','unpaid','paused'], true)
            || !is_bool($data['cancel_at_period_end'] ?? null)) {
            throw new ContractError('Invalid subscription status.');
        }
        return [
            'license_id'=>$license,
            'status'=>$data['status'],
            'cancel_at_period_end'=>$data['cancel_at_period_end'],
            'can_manage'=>$canManage,
        ];
    }
}
