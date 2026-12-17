<?php
declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

use Fonitas\Platform\FonitasIntegration\RemoteConfig;

/** Fixed HTTPS endpoints only. Separate transport for strict outage vs denial classification. */
final readonly class CentralAuthority implements Authority
{
    public function __construct(private RemoteConfig $config) {}

    public function issuer(): string
    {
        return substr($this->config->base, 0, -strlen('/api/v1'));
    }

    public function enroll(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $credential): string
    {
        return $this->certificate($this->request($this->config->base . '/license/selfhosted/enroll',
            ['enrollment_key' => $key, 'origin' => $this->config->origin, 'runtime_token' => $credential]));
    }

    public function refresh(#[\SensitiveParameter] string $credential): string
    {
        return $this->certificate($this->request($this->config->base . '/license/selfhosted/refresh',
            ['origin' => $this->config->origin], $credential));
    }

    public function jwk(string $kid): array
    {
        $keys = $this->request($this->issuer() . '/.well-known/jwks.json')['keys'] ?? null;
        if (!is_array($keys) || !array_is_list($keys) || count($keys) > 16) {
            throw new LicenseFailure();
        }
        $matched = array_values(array_filter($keys, static fn ($key) => is_array($key) && ($key['kid'] ?? null) === $kid));
        if (count($matched) !== 1) {
            throw new LicenseFailure();
        }
        Certificate::publicKey($matched[0], $kid);
        return $matched[0];
    }

    private function certificate(array $response): string
    {
        $token = $response['data']['token'] ?? null;
        if (!is_string($token) || strlen($token) > 8192) {
            throw new LicenseFailure();
        }
        return $token;
    }

    private function request(string $url, #[\SensitiveParameter] ?array $body = null, #[\SensitiveParameter] ?string $credential = null): array
    {
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($credential !== null) {
            $headers[] = 'Authorization: Bearer ' . $credential;
        }
        $curl = curl_init($url);
        $raw = '';
        $overflow = false;
        try {
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS_STR => 'HTTPS', CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8, CURLOPT_PROXY => '',
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw, &$overflow): int {
                    if (strlen($raw) + strlen($chunk) > 65536) {
                        $overflow = true;
                        return 0;
                    }
                    $raw .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($body !== null) {
                curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR)]);
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $type = curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            $errno = curl_errno($curl);
            if ($overflow || ($status !== 0 && $status !== 200 && $status !== 429 && !($status >= 500 && $status <= 599))) {
                throw new LicenseFailure();
            }
            // Only ordinary transport outages and explicit retryable HTTP statuses may use a previously valid certificate.
            if ($ok === false) {
                throw new LicenseFailure(in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT,
                    CURLE_OPERATION_TIMEDOUT, CURLE_SEND_ERROR, CURLE_RECV_ERROR, CURLE_GOT_NOTHING, CURLE_PARTIAL_FILE], true));
            }
            if ($status === 429 || ($status >= 500 && $status <= 599)) {
                throw new LicenseFailure(true);
            }
            if ($status !== 200 || !is_string($type) || !preg_match('#^application/json(?:\s*;.*)?$#iD', $type)) {
                throw new LicenseFailure();
            }
            $parsed = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
            if (!is_array($parsed) || array_is_list($parsed)) {
                throw new LicenseFailure();
            }
            return $parsed;
        } catch (\JsonException) {
            throw new LicenseFailure();
        } finally {
            unset($curl);
        }
    }
}
