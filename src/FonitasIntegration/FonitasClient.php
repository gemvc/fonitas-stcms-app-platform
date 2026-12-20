<?php
declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

use Gemvc\Http\Client\HttpClient;
use Gemvc\Stcms\Core\ApiClient;

/** Explicit adapter for deployed Fonitas contracts. Never a general-purpose proxy. */
final class FonitasClient
{
    private readonly ApiClient $api;
    private const SALE_STATUSES = ['APPROVED','CONTRACTED','READY_FOR_PUBLISHING','PUBLISHED'];

    public function __construct(private readonly RemoteConfig $config, ?ApiClient $api = null)
    {
        $this->api = $api ?? new ApiClient($config->base, (new HttpClient())->setTimeouts(3, 8), 524288, 32768);
    }

    private function request(string $method, string $endpoint, #[\SensitiveParameter] ?array $body = null, #[\SensitiveParameter] ?string $token = null): array
    {
        $headers = ['Accept' => 'application/json', 'Origin' => $this->config->origin];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $response = $this->api->request($method, $endpoint, $headers, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        if (!in_array($response->statusCode, $method === 'POST' ? [200,201] : [200], true)
            || !preg_match('#^application/json(?:\s*;\s*charset=[a-zA-Z0-9_-]+)?$#iD', $response->header('Content-Type') ?? '')) {
            throw new ContractError('Central Fonitas request unavailable.');
        }
        $data = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_array($data['data'] ?? null)) {
            throw new ContractError('Invalid central response.');
        }
        return $data;
    }

    public function activate(#[\SensitiveParameter] string $key): string
    {
        if (!Identifiers::key($key)) {
            throw new ContractError('Invalid connection key.');
        }
        $token = $this->request('POST', '/developer-panels/oem/activate', ['connection_key' => $key])['data']['installation_token'] ?? null;
        if (!Identifiers::token($token)) {
            throw new ContractError('Invalid activation response.');
        }
        return $token;
    }

    public function application(#[\SensitiveParameter] string $token): BoundApplication
    {
        if (!Identifiers::token($token)) {
            throw new ContractError('Invalid installation token.');
        }
        $data = $this->request('GET', '/developer-panels/oem/application', null, $token)['data']['application'] ?? null;
        if (!is_array($data) || !Identifiers::uuid($data['public_id'] ?? null)
            || !is_string($data['name'] ?? null) || trim($data['name']) === '' || strlen($data['name']) > 1024
            || !is_string($data['status'] ?? null)) {
            throw new ContractError('Invalid application binding response.');
        }
        return new BoundApplication($data['public_id'], $data['name'], $data['status']);
    }

    private function boundApplication(Binding $binding): BoundApplication
    {
        if ($binding->base !== $this->config->base || $binding->origin !== $this->config->origin) {
            throw new ContractError('Installation configuration changed.');
        }
        $application = $this->application($binding->token);
        if ($application->id !== $binding->applicationId) {
            throw new ContractError('Application scope changed.');
        }
        return $application;
    }

    public function verify(Binding $binding): BoundApplication
    {
        $application = $this->boundApplication($binding);
        if (!in_array($application->status, self::SALE_STATUSES, true)) {
            throw new ContractError('Application not authorized for commerce.');
        }
        return $application;
    }

    /** @param list<string> $allowedApplicationIds All application UUIDs bound to this installation. */
    public function catalogue(Binding $binding, array $allowedApplicationIds = []): Catalogue
    {
        $application = $this->verify($binding);
        $allowed = $allowedApplicationIds === [] ? [$application->id] : $allowedApplicationIds;
        if (!in_array($application->id, $allowed, true)) {
            $allowed[] = $application->id;
        }
        $offers = [];
        $seen = [];
        for ($page = 1; $page <= 5; $page++) {
            $response = $this->request('GET', '/catalog/applications?page=' . $page . '&per_page=50');
            $rows = $response['data'];
            $meta = $response['meta'] ?? null;
            if (!array_is_list($rows) || count($rows) > 50 || !is_array($meta)
                || ($meta['page'] ?? null) !== $page || ($meta['per_page'] ?? null) !== 50
                || !is_int($meta['last_page'] ?? null) || $meta['last_page'] < 1 || $meta['last_page'] > 5
                || $page > $meta['last_page']) {
                throw new ContractError('Unsupported catalog pagination.');
            }
            foreach ($rows as $row) {
                // A public endpoint may fall back to a global catalogue. Never accept even one foreign listing.
                if (!is_array($row) || !in_array($row['application_id'] ?? null, $allowed, true)
                    || !Identifiers::uuid($row['id'] ?? null) || isset($seen[$row['id']])
                    || !is_array($row['offers'] ?? null) || !array_is_list($row['offers'])) {
                    throw new ContractError('Catalogue outside installation scope.');
                }
                $seen[$row['id']] = true;
                if ($row['application_id'] !== $application->id) {
                    continue;
                }
                foreach ($row['offers'] as $entry) {
                    if (!is_array($entry)) {
                        throw new ContractError('Invalid offer.');
                    }
                    $offer = Offer::parse($entry);
                    if ($offer !== null) {
                        if (isset($offers[$offer->id]) || count($offers) >= 250) {
                            throw new ContractError('Duplicate or excessive offers.');
                        }
                        $offers[$offer->id] = $offer;
                    }
                }
            }
            if ($page === $meta['last_page']) {
                return new Catalogue($application, array_values($offers));
            }
        }
        throw new ContractError('Catalogue unavailable.');
    }

    public static function validCheckoutUrl(mixed $url): bool
    {
        if (!is_string($url) || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'checkout.stripe.com' && ($parts['port'] ?? 443) === 443
            && !isset($parts['user']) && !isset($parts['pass'])
            && preg_match('#^/(?:c/)?pay/cs_[a-zA-Z0-9_]+$#D', $parts['path'] ?? '') === 1;
    }

    public function checkout(Binding $binding, Offer $offer, string $email, #[\SensitiveParameter] string $key): CheckoutReceipt
    {
        $this->verify($binding);
        if (preg_match('/^[0-9a-f]{64}$/D', $key) !== 1 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ContractError('Invalid local checkout request.');
        }
        // Guest checkout is intentionally not an installation-token-authenticated buyer operation.
        $data = $this->request('POST', '/payments/checkouts', [
            'offer_id' => $offer->id, 'buyer_email' => $email, 'currency' => 'EUR', 'idempotency_key' => $key,
        ])['data'];
        $snapshot = $data['purchase_snapshot'] ?? null;
        $pricing = is_array($snapshot) ? ($snapshot['pricing'] ?? null) : null;
        $provider = $data['provider'] ?? null;
        $status = $data['status'] ?? null;
        $url = $data['checkout_url'] ?? null;
        if (!Identifiers::uuid($data['id'] ?? null) || ($data['application_id'] ?? null) !== $binding->applicationId
            || ($data['offer_id'] ?? null) !== $offer->id || ($data['buyer_email'] ?? null) !== $email
            || ($data['currency'] ?? null) !== 'EUR' || !is_array($snapshot)
            || ($snapshot['billing_model'] ?? null) !== $offer->model || !is_array($pricing)
            || ($pricing['amount_minor'] ?? null) !== $offer->amountMinor || ($pricing['currency'] ?? null) !== 'EUR'
            || ($pricing['billing_period'] ?? null) !== $offer->period
            || !in_array($provider, ['STRIPE','FREE'], true) || !in_array($status, ['PENDING','PAID','FAILED'], true)
            || ($provider === 'FREE' && ($offer->amountMinor !== 0 || !in_array($offer->model, ['FREEMIUM','TRIAL'], true) || $url !== null))
            || ($provider === 'STRIPE' && $url !== null && !self::validCheckoutUrl($url))
            || ($provider === 'STRIPE' && $status === 'PENDING' && $url === null)) {
            throw new ContractError('Invalid central checkout response.');
        }
        return new CheckoutReceipt($data['id'], $provider, $provider === 'STRIPE' && $status === 'PENDING' ? $url : null);
    }

    /** Read previously initiated checkout state. Never calls the start or confirm API. */
    public function reconcile(Binding $binding, string $offer, string $email, #[\SensitiveParameter] string $key): ?CheckoutState
    {
        $this->boundApplication($binding);
        if (!Identifiers::uuid($offer) || preg_match('/^[0-9a-f]{64}$/D', $key) !== 1 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ContractError('Invalid local checkout journal.');
        }
        $response = $this->api->request('POST', '/developer-panels/oem/checkouts/reconcile', [
            'Origin'=>$binding->origin, 'Authorization'=>'Bearer '.$binding->token,
            'Accept'=>'application/json', 'Content-Type'=>'application/json',
        ], json_encode(['offer_id'=>$offer,'buyer_email'=>$email,'idempotency_key'=>$key], JSON_THROW_ON_ERROR));
        if ($response->statusCode === 404) {
            return null;
        }
        if ($response->statusCode !== 200 || !preg_match('#^application/json(?:\s*;\s*charset=[a-zA-Z0-9_-]+)?$#iD', $response->header('Content-Type') ?? '')) {
            throw new ContractError('Central reconciliation unavailable.');
        }
        $decoded = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        $data = $decoded['data'] ?? null;
        if (!is_array($data) || !Identifiers::uuid($data['checkout_id'] ?? null)
            || ($data['application_id'] ?? null) !== $binding->applicationId || ($data['offer_id'] ?? null) !== $offer
            || !in_array($data['status'] ?? null, ['PENDING','PAID','FAILED'], true)
            || !in_array($data['provider'] ?? null, ['STRIPE','FREE'], true)
            || !array_key_exists('paid_at', $data) || !array_key_exists('checkout_url', $data)) {
            throw new ContractError('Invalid reconciliation response.');
        }
        $paidAt = $data['paid_at'];
        $url = $data['checkout_url'];
        if (($data['status'] === 'PAID' && (!is_string($paidAt) || strlen($paidAt) > 64
                || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $paidAt) !== 1))
            || ($data['status'] !== 'PAID' && $paidAt !== null)
            || ($url !== null && ($data['provider'] !== 'STRIPE' || $data['status'] !== 'PENDING' || !self::validCheckoutUrl($url)))
            || ($data['provider'] === 'FREE' && $data['status'] !== 'PAID')) {
            throw new ContractError('Invalid reconciliation state.');
        }
        return new CheckoutState(new CheckoutReceipt($data['checkout_id'],$data['provider'],$url),$data['status'],$paidAt);
    }

    /** Phase 4B2B2: Replace an expired or pending Stripe checkout session using the original idempotency key and a fresh replacement key. */
    public function replaceCheckout(Binding $binding, string $offer, string $email, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $replacementKey): ?CheckoutReceipt
    {
        $this->boundApplication($binding);
        if (!Identifiers::uuid($offer) || preg_match('/^[0-9a-f]{64}$/D', $key) !== 1
            || preg_match('/^[0-9a-f]{64}$/D', $replacementKey) !== 1 || hash_equals($key, $replacementKey)
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ContractError('Invalid local checkout replacement request.');
        }
        $response = $this->api->request('POST', '/developer-panels/oem/checkouts/replace', [
            'Origin'=>$binding->origin, 'Authorization'=>'Bearer '.$binding->token,
            'Accept'=>'application/json', 'Content-Type'=>'application/json',
        ], json_encode([
            'offer_id'=>$offer,
            'buyer_email'=>$email,
            'idempotency_key'=>$key,
            'replacement_key'=>$replacementKey,
        ], JSON_THROW_ON_ERROR));
        if (in_array($response->statusCode, [404, 409], true)) {
            return null;
        }
        if ($response->statusCode !== 200 || !preg_match('#^application/json(?:\s*;\s*charset=[a-zA-Z0-9_-]+)?$#iD', $response->header('Content-Type') ?? '')) {
            throw new ContractError('Central checkout replacement unavailable.');
        }
        $decoded = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        $data = $decoded['data'] ?? null;
        $url = is_array($data) ? ($data['checkout_url'] ?? null) : null;
        if (!is_array($data) || !Identifiers::uuid($data['checkout_id'] ?? null)
            || !Identifiers::uuid($data['replaced_checkout_id'] ?? null)
            || ($data['application_id'] ?? null) !== $binding->applicationId || ($data['offer_id'] ?? null) !== $offer
            || ($data['status'] ?? null) !== 'PENDING' || ($data['provider'] ?? null) !== 'STRIPE'
            || !self::validCheckoutUrl($url)) {
            throw new ContractError('Invalid replacement checkout response.');
        }
        return new CheckoutReceipt($data['checkout_id'], 'STRIPE', $url);
    }
}
