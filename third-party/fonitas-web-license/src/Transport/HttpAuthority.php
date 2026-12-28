<?php

declare(strict_types=1);

namespace Fonitas\WebLicense\Transport;

use Fonitas\WebLicense\CertificateVerifier;
use Fonitas\WebLicense\Config;
use Fonitas\WebLicense\Exception\LicenseException;
use Fonitas\WebLicense\Exception\TransportException;

/**
 * Strict HTTPS cURL client for Fonitas Web License v1.0.0.
 * Uses $config->apiBaseUrl for /license/web/* exchanges and pinned $config->issuer for /.well-known/jwks.json.
 */
final readonly class HttpAuthority implements AuthorityInterface
{
    private const int MAX_RESPONSE_BYTES = 65536;
    private const int MAX_JWKS_KEYS = 16;

    public function __construct(
        private Config $config,
        private int $connectTimeoutSeconds = 3,
        private int $timeoutSeconds = 8,
    ) {
    }

    public function activate(#[\SensitiveParameter] string $enrollmentKey, #[\SensitiveParameter] string $runtimeToken): string
    {
        $body = $this->scopeBody() + [
            'enrollment_key' => $enrollmentKey,
            'runtime_token' => $runtimeToken,
        ];
        return $this->extractToken($this->request($this->config->apiBaseUrl . '/license/web/activate', $body));
    }

    public function refresh(#[\SensitiveParameter] string $runtimeToken): string
    {
        return $this->extractToken($this->request(
            $this->config->apiBaseUrl . '/license/web/refresh',
            $this->scopeBody(),
            $runtimeToken,
        ));
    }

    public function deactivate(#[\SensitiveParameter] string $runtimeToken): void
    {
        $this->request(
            $this->config->apiBaseUrl . '/license/web/deactivate',
            $this->scopeBody(),
            $runtimeToken,
            true,
        );
    }

    public function fetchJwk(string $kid): array
    {
        $response = $this->request($this->config->issuer . '/.well-known/jwks.json');
        $keys = $response['keys'] ?? null;
        if (!is_array($keys) || !array_is_list($keys) || count($keys) > self::MAX_JWKS_KEYS) {
            throw new TransportException('Invalid JWKS response structure.');
        }

        $matched = [];
        foreach ($keys as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                $matched[] = $key;
            }
        }
        if (count($matched) !== 1) {
            throw new TransportException('Expected exactly one matching JWK for kid.');
        }

        try {
            CertificateVerifier::validateJwk($matched[0], $kid);
        } catch (LicenseException $e) {
            throw new TransportException($e->getMessage());
        }

        return $matched[0];
    }

    /** @return array<string, string> */
    private function scopeBody(): array
    {
        $body = [
            'purpose' => $this->config->profile->value,
            'installation_id' => $this->config->installationId,
            'origin' => $this->config->origin,
        ];
        if ($this->config->applicationId !== null) {
            $body['application_id'] = $this->config->applicationId;
        }
        return $body;
    }

    /** @param array<string, mixed> $response */
    private function extractToken(array $response): string
    {
        $token = $response['data']['token'] ?? null;
        if (!is_string($token) || $token === '' || strlen($token) > CertificateVerifier::MAX_TOKEN_BYTES) {
            throw new TransportException('Invalid certificate token in authority response.');
        }
        return $token;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(
        string $url,
        #[\SensitiveParameter] ?array $body = null,
        #[\SensitiveParameter] ?string $bearer = null,
        bool $expectNoContent = false,
    ): array {
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new TransportException('Unable to initialize HTTPS client.', transient: true);
        }

        $raw = '';
        $overflow = false;
        try {
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS_STR => 'HTTPS',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_PROXY => '',
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw, &$overflow): int {
                    if (strlen($raw) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        $overflow = true;
                        return 0;
                    }
                    $raw .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($body !== null) {
                curl_setopt_array($curl, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
                ]);
            }

            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $contentType = curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            $errno = curl_errno($curl);
            $expectedStatus = $expectNoContent ? 204 : 200;

            if ($overflow) {
                throw new TransportException('Authority response exceeded size limit.', transient: false, statusCode: $status);
            }
            if ($ok === false) {
                $transient = in_array($errno, [
                    CURLE_COULDNT_RESOLVE_HOST,
                    CURLE_COULDNT_CONNECT,
                    CURLE_OPERATION_TIMEDOUT,
                    CURLE_SEND_ERROR,
                    CURLE_RECV_ERROR,
                    CURLE_GOT_NOTHING,
                    CURLE_PARTIAL_FILE,
                ], true);
                throw new TransportException('Authority network error.', transient: $transient, statusCode: $status);
            }
            if ($status === 429 || ($status >= 500 && $status <= 599)) {
                throw new TransportException('Authority temporarily unavailable.', transient: true, statusCode: $status);
            }
            if ($status !== $expectedStatus) {
                throw new TransportException('Authority rejected request.', transient: false, statusCode: $status);
            }
            if ($expectNoContent) {
                return [];
            }
            if (!is_string($contentType) || preg_match('#^application/json(?:\s*;.*)?$#iD', $contentType) !== 1) {
                throw new TransportException('Unexpected authority content type.', transient: false, statusCode: $status);
            }

            $decoded = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new TransportException('Malformed JSON object from authority.', transient: false, statusCode: $status);
            }
            return $decoded;
        } catch (\JsonException) {
            throw new TransportException('Malformed JSON from authority.');
        } finally {
            curl_close($curl);
        }
    }
}
