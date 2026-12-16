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

    private function request(Binding $binding, string $license, string $action, #[\SensitiveParameter] array $body): ?array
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
        $response = $this->api->request('POST', '/developer-panels/oem/purchases/'.$license.'/'.$action, [
            'Origin' => $binding->origin, 'Authorization' => 'Bearer '.$binding->token,
            'Accept' => 'application/json', 'Content-Type' => 'application/json',
        ], json_encode($body, JSON_THROW_ON_ERROR));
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

    public function attach(Binding $binding, PurchaseLink $link, string $email, #[\SensitiveParameter] string $token): bool
    {
        return $this->request($binding, $link->licenseId, 'attach', ['signed_url'=>$link->url, 'buyer_email'=>$email, 'grant_token'=>$token]) !== null;
    }

    public function view(Binding $binding, string $license, #[\SensitiveParameter] string $token): ?array
    {
        return $this->request($binding, $license, 'view', ['grant_token'=>$token]);
    }

    public function revoke(Binding $binding, string $license, #[\SensitiveParameter] string $token): bool
    {
        return $this->request($binding, $license, 'revoke', ['grant_token'=>$token]) !== null;
    }
}
