<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\FonitasIntegration\Identifiers;
use Fonitas\Platform\FonitasIntegration\RemoteConfig;
use Gemvc\Http\Client\HttpClient;
use Gemvc\Http\Client\HttpResponse;
use Gemvc\Stcms\Core\ApiClient;
use Gemvc\Stcms\Core\ApiException;

/**
 * Reusable typed client for the central Fonitas Developer API (/api/v1/*).
 * Authenticates via /auth/login (+ optional /auth/mfa/verify), sends
 * Authorization: Bearer <jwt> on API calls, and rotates tokens transparently
 * via POST /auth/refresh when an access JWT expires.
 */
final class CentralApiClient
{
    public const ACCESS_COOKIE = 'fonitas_access_token';
    public const REFRESH_COOKIE = 'fonitas_refresh_token';
    private const MAX_RESPONSE_BYTES = 2097152;
    private const MAX_HEADER_BYTES = 65536;
    private const STREAM_CONNECT_TIMEOUT = 10;
    private const STREAM_TOTAL_TIMEOUT = 300;

    private readonly ApiClient $api;
    private readonly ?\Closure $streamSender;

    /**
     * @param (callable(string, array<string, string>, array<string, string>, array<string, array{path: string, filename: string, content_type: string}>): HttpResponse)|null $streamSender
     */
    public function __construct(
        private readonly RemoteConfig $config,
        ?ApiClient $api = null,
        ?callable $streamSender = null,
    ) {
        $this->api = $api ?? new ApiClient($config->base, (new HttpClient())->setTimeouts(5, 15), self::MAX_RESPONSE_BYTES, self::MAX_HEADER_BYTES);
        $this->streamSender = $streamSender !== null ? $streamSender(...) : null;
    }

    public function login(
        int $ownerAccountId,
        string $email,
        #[\SensitiveParameter] string $password,
        string $tenantSlug = 'fonitas',
    ): CentralLoginResult {
        $email = trim($email);
        $tenantSlug = strtolower(trim($tenantSlug));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || strlen($password) < 8 || strlen($password) > 128
            || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/D', $tenantSlug)) {
            throw new CentralBridgeError('validation_failed', 'Please enter a valid Fonitas email and password.', 422);
        }

        $response = $this->send('POST', '/auth/login', [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Origin' => $this->config->origin,
        ], [
            'tenant_slug' => $tenantSlug,
            'email' => $email,
            'password' => $password,
        ]);

        if ($response->statusCode !== 200) {
            throw $this->mapError($response->statusCode, 'login');
        }

        $payload = $this->decodeJson($response);
        $data = $payload['data'] ?? null;
        if (!is_array($data)) {
            throw new CentralBridgeError('invalid_response', 'Invalid central login response.', 502);
        }

        if (($data['mfa_required'] ?? false) === true) {
            $challenge = $data['challenge_token'] ?? null;
            if (!is_string($challenge) || strlen($challenge) !== 64) {
                throw new CentralBridgeError('invalid_response', 'Invalid central MFA challenge.', 502);
            }
            return CentralLoginResult::mfaChallenge($email, $challenge);
        }

        $tokens = $this->extractAuthCookies($response);
        $session = $this->buildSessionFromUser($ownerAccountId, $data, $tokens['access'], $tokens['refresh'], $email);
        return CentralLoginResult::authenticated($session);
    }

    public function verifyMfa(
        int $ownerAccountId,
        string $email,
        #[\SensitiveParameter] string $challengeToken,
        string $code,
    ): CentralSession {
        $code = trim($code);
        if (strlen($challengeToken) !== 64 || !preg_match('/^[0-9]{6}$/D', $code)) {
            throw new CentralBridgeError('validation_failed', 'Please enter a valid 6-digit authenticator code.', 422);
        }

        $response = $this->send('POST', '/auth/mfa/verify', [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Origin' => $this->config->origin,
        ], [
            'token' => $challengeToken,
            'code' => $code,
        ]);

        if ($response->statusCode !== 200) {
            if ($response->statusCode === 401) {
                $errBody = json_decode($response->body, true);
                $centralCode = is_array($errBody) && is_array($errBody['error'] ?? null)
                    ? (string) ($errBody['error']['code'] ?? '')
                    : '';
                if ($centralCode === 'INVALID_MFA_TOKEN') {
                    throw new CentralBridgeError('mfa_expired', 'MFA challenge expired. Please sign in again.', 401);
                }
            }
            throw $this->mapError($response->statusCode, 'mfa');
        }

        $payload = $this->decodeJson($response);
        $data = $payload['data'] ?? null;
        if (!is_array($data)) {
            throw new CentralBridgeError('invalid_response', 'Invalid central MFA verification response.', 502);
        }

        $tokens = $this->extractAuthCookies($response);
        return $this->buildSessionFromUser($ownerAccountId, $data, $tokens['access'], $tokens['refresh'], $email);
    }

    public function refresh(CentralSession $session): CentralSession
    {
        $response = $this->send('POST', '/auth/refresh', [
            'Accept' => 'application/json',
            'Origin' => $this->config->origin,
            'Cookie' => self::REFRESH_COOKIE . '=' . $session->refreshToken,
        ]);

        if ($response->statusCode !== 200) {
            throw new CentralBridgeError('session_expired', 'Central Fonitas session expired. Please sign in again.', $response->statusCode);
        }

        $tokens = $this->extractAuthCookies($response);
        return $session->withTokens($tokens['access'], $tokens['refresh']);
    }

    public function logout(CentralSession $session): void
    {
        try {
            $this->send('POST', '/auth/logout', [
                'Accept' => 'application/json',
                'Origin' => $this->config->origin,
                'Authorization' => 'Bearer ' . $session->accessToken,
                'Cookie' => self::REFRESH_COOKIE . '=' . $session->refreshToken,
            ]);
        } catch (CentralBridgeError) {
            // Best-effort upstream revocation; local session is always cleared.
        }
    }

    /**
     * Execute an authenticated JSON request against the central Fonitas API.
     * Automatically refreshes the access token once on HTTP 401.
     *
     * @param array<string, mixed>|null $body
     * @return array{data: mixed, meta: array<string, mixed>, session: CentralSession, status: int}
     */
    public function authenticatedRequest(
        CentralSession $session,
        string $method,
        string $endpoint,
        ?array $body = null,
        ?CentralSessionStore $store = null,
    ): array {
        $active = $session;
        $response = $this->sendAuthenticated($active, $method, $endpoint, $body);

        if ($response->statusCode === 401) {
            $active = $this->refreshSession($active, $store);
            $response = $this->sendAuthenticated($active, $method, $endpoint, $body);
        }

        if ($response->statusCode === 204) {
            return ['data' => null, 'meta' => [], 'session' => $active, 'status' => 204];
        }
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw $this->mapError($response->statusCode, 'api');
        }

        $payload = $this->decodeJson($response);
        return [
            'data' => $payload['data'] ?? null,
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
            'session' => $active,
            'status' => $response->statusCode,
        ];
    }

    /**
     * Execute an authenticated multipart/form-data POST request against the central Fonitas API.
     * Automatically refreshes the access token once on HTTP 401.
     *
     * @param array<string, string> $fields
     * @param array<string, array{filename: string, content_type: string, bytes: string}> $files
     * @return array{data: mixed, meta: array<string, mixed>, session: CentralSession, status: int}
     */
    public function authenticatedMultipart(
        CentralSession $session,
        string $endpoint,
        array $fields,
        array $files,
        ?CentralSessionStore $store = null,
    ): array {
        $boundary = '----FonitasBoundary' . bin2hex(random_bytes(12));
        $rawBody = $this->buildMultipartBody($boundary, $fields, $files);
        $active = $session;
        $response = $this->sendAuthenticatedMultipart($active, $endpoint, $boundary, $rawBody);

        if ($response->statusCode === 401) {
            $active = $this->refreshSession($active, $store);
            $response = $this->sendAuthenticatedMultipart($active, $endpoint, $boundary, $rawBody);
        }

        if ($response->statusCode === 204) {
            return ['data' => null, 'meta' => [], 'session' => $active, 'status' => 204];
        }
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw $this->mapError($response->statusCode, 'api');
        }

        $payload = $this->decodeJson($response);
        return [
            'data' => $payload['data'] ?? null,
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
            'session' => $active,
            'status' => $response->statusCode,
        ];
    }

    /**
     * Execute an authenticated multipart/form-data POST request by streaming
     * files directly from disk via cURL CURLFile (O(1) PHP RAM regardless of
     * file size). Automatically refreshes the access token once on HTTP 401.
     *
     * @param array<string, string> $fields
     * @param array<string, array{path: string, filename: string, content_type: string}> $files
     * @return array{data: mixed, meta: array<string, mixed>, session: CentralSession, status: int}
     */
    public function authenticatedMultipartFiles(
        CentralSession $session,
        string $endpoint,
        array $fields,
        array $files,
        ?CentralSessionStore $store = null,
    ): array {
        $validatedFiles = [];
        foreach ($files as $fieldName => $file) {
            $path = $file['path'];
            if ($path === '' || is_link($path) || !is_file($path) || !is_readable($path)) {
                throw new CentralBridgeError('upload_invalid', 'Uploaded file is not readable.', 422);
            }
            $safeFilename = str_replace(['"', "\r", "\n", '\\', '/'], '_', basename($file['filename']));
            if ($safeFilename === '' || $safeFilename === '.' || $safeFilename === '..') {
                $safeFilename = 'upload.bin';
            }
            $contentType = preg_match('#^[a-zA-Z0-9.+-]+/[a-zA-Z0-9.+_-]+$#D', $file['content_type']) === 1
                ? $file['content_type']
                : 'application/octet-stream';
            $validatedFiles[(string) $fieldName] = [
                'path' => $path,
                'filename' => $safeFilename,
                'content_type' => $contentType,
            ];
        }

        $active = $session;
        $response = $this->sendAuthenticatedMultipartFiles($active, $endpoint, $fields, $validatedFiles);

        if ($response->statusCode === 401) {
            $active = $this->refreshSession($active, $store);
            $response = $this->sendAuthenticatedMultipartFiles($active, $endpoint, $fields, $validatedFiles);
        }

        if ($response->statusCode === 204) {
            return ['data' => null, 'meta' => [], 'session' => $active, 'status' => 204];
        }
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw $this->mapError($response->statusCode, 'api');
        }

        $payload = $this->decodeJson($response);
        return [
            'data' => $payload['data'] ?? null,
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
            'session' => $active,
            'status' => $response->statusCode,
        ];
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, array{path: string, filename: string, content_type: string}> $files
     */
    private function sendAuthenticatedMultipartFiles(
        CentralSession $session,
        string $endpoint,
        array $fields,
        array $files,
    ): HttpResponse {
        $headers = [
            'Accept' => 'application/json',
            'Origin' => $this->config->origin,
            'Authorization' => 'Bearer ' . $session->accessToken,
        ];
        if ($this->streamSender !== null) {
            try {
                return ($this->streamSender)($endpoint, $headers, $fields, $files);
            } catch (ApiException) {
                throw new CentralBridgeError('unavailable', 'Central Fonitas API is currently unreachable.', 503);
            }
        }
        return $this->streamMultipartCurl($endpoint, $headers, $fields, $files);
    }

    /**
     * Stream multipart fields and files from disk via libcurl without buffering
     * file contents in PHP memory. Enforces strict TLS, no redirects, and
     * bounded response headers/body.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $fields
     * @param array<string, array{path: string, filename: string, content_type: string}> $files
     */
    private function streamMultipartCurl(string $endpoint, array $headers, array $fields, array $files): HttpResponse
    {
        if (!str_starts_with($endpoint, '/') || str_starts_with($endpoint, '//')) {
            throw new CentralBridgeError('validation_failed', 'Invalid central API endpoint.', 422);
        }
        $url = rtrim($this->config->base, '/') . $endpoint;
        $postFields = [];
        foreach ($fields as $name => $value) {
            $postFields[(string) $name] = $value;
        }
        foreach ($files as $fieldName => $file) {
            $postFields[(string) $fieldName] = new \CURLFile($file['path'], $file['content_type'], $file['filename']);
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        // Avoid unnecessary 1s Expect: 100-continue stalls on proxies that do not respond to it.
        $headerLines[] = 'Expect:';

        $curl = curl_init($url);
        if ($curl === false) {
            throw new CentralBridgeError('unavailable', 'Unable to initialize upload transport.', 503);
        }

        $responseBody = '';
        $responseHeaders = [];
        $headerBytes = 0;
        $overflow = false;
        $started = microtime(true);

        $protocols = str_starts_with($url, 'http://')
            ? (CURLPROTO_HTTP | CURLPROTO_HTTPS)
            : CURLPROTO_HTTPS;

        try {
            $ok = curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $postFields,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => $protocols,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => self::STREAM_CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT => self::STREAM_TOTAL_TIMEOUT,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders, &$headerBytes, &$overflow): int {
                    $len = strlen($line);
                    $headerBytes += $len;
                    if ($headerBytes > self::MAX_HEADER_BYTES) {
                        $overflow = true;
                        return 0;
                    }
                    $colon = strpos($line, ':');
                    if ($colon !== false) {
                        $hName = strtolower(trim(substr($line, 0, $colon)));
                        $hVal = trim(substr($line, $colon + 1));
                        if ($hName !== '') {
                            $responseHeaders[$hName][] = $hVal;
                        }
                    }
                    return $len;
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$responseBody, &$overflow): int {
                    $len = strlen($chunk);
                    if (strlen($responseBody) + $len > self::MAX_RESPONSE_BYTES) {
                        $overflow = true;
                        return 0;
                    }
                    $responseBody .= $chunk;
                    return $len;
                },
            ]);

            if (!$ok || curl_exec($curl) === false || $overflow) {
                throw new CentralBridgeError('unavailable', 'Central Fonitas API upload failed.', 503);
            }

            $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            return new HttpResponse($statusCode, $responseHeaders, $responseBody, max(0.0, microtime(true) - $started));
        } finally {
            curl_close($curl);
        }
    }

    /**
     * Coordinate 401 token rotation across concurrent requests via the session
     * store lock: if another worker already rotated the access token while we
     * waited for the lock, reuse it instead of double-consuming the refresh token.
     */
    private function refreshSession(CentralSession $stale, ?CentralSessionStore $store): CentralSession
    {
        if ($store === null) {
            return $this->refresh($stale);
        }

        return $store->locked(function () use ($stale, $store): CentralSession {
            $latest = $store->load($stale->ownerAccountId, $stale->apiBase);
            if ($latest !== null && !hash_equals($stale->accessToken, $latest->accessToken)) {
                return $latest;
            }
            $refreshed = $this->refresh($latest ?? $stale);
            $store->save($refreshed);
            return $refreshed;
        });
    }

    /**
     * @return array{items: list<array{id: string, display_name: string, legal_name: string, type: string, country_code: string, status: string}>, session: CentralSession}
     */
    public function listOrganizations(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->authenticatedRequest($session, 'GET', '/organizations?page=1&per_page=100', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !Identifiers::uuid($row['public_id'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['public_id'],
                'display_name' => is_string($row['display_name'] ?? null) && $row['display_name'] !== ''
                    ? $row['display_name']
                    : (is_string($row['legal_name'] ?? null) ? $row['legal_name'] : 'Organization'),
                'legal_name' => is_string($row['legal_name'] ?? null) ? $row['legal_name'] : '',
                'type' => is_string($row['type'] ?? null) ? $row['type'] : '',
                'country_code' => is_string($row['country_code'] ?? null) ? $row['country_code'] : '',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'ACTIVE',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /**
     * @return array{items: list<array{id: string, organization_id: string, name: string, slug: string, status: string, risk_level: string}>, session: CentralSession}
     */
    public function listApplications(CentralSession $session, ?CentralSessionStore $store = null): array
    {
        $res = $this->authenticatedRequest($session, 'GET', '/applications?page=1&per_page=100', null, $store);
        $rows = is_array($res['data']) ? $res['data'] : [];
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? $row['public_id'] ?? null;
            if (!Identifiers::uuid($id)) {
                continue;
            }
            $items[] = [
                'id' => (string) $id,
                'organization_id' => is_string($row['organization_id'] ?? null) ? $row['organization_id'] : '',
                'name' => is_string($row['name'] ?? null) ? $row['name'] : 'Untitled',
                'slug' => is_string($row['slug'] ?? null) ? $row['slug'] : '',
                'status' => is_string($row['status'] ?? null) ? $row['status'] : 'DRAFT',
                'risk_level' => is_string($row['risk_level'] ?? null) ? $row['risk_level'] : '',
            ];
        }
        return ['items' => $items, 'session' => $res['session']];
    }

    /** @param array<string, mixed>|null $body */
    private function sendAuthenticated(CentralSession $session, string $method, string $endpoint, ?array $body): HttpResponse
    {
        $headers = [
            'Accept' => 'application/json',
            'Origin' => $this->config->origin,
            'Authorization' => 'Bearer ' . $session->accessToken,
        ];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        return $this->send($method, $endpoint, $headers, $body);
    }

    private function sendAuthenticatedMultipart(CentralSession $session, string $endpoint, string $boundary, string $rawBody): HttpResponse
    {
        $headers = [
            'Accept' => 'application/json',
            'Origin' => $this->config->origin,
            'Authorization' => 'Bearer ' . $session->accessToken,
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
        ];
        try {
            return $this->api->request('POST', $endpoint, $headers, $rawBody);
        } catch (ApiException) {
            throw new CentralBridgeError('unavailable', 'Central Fonitas API is currently unreachable.', 503);
        }
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, array{filename: string, content_type: string, bytes: string}> $files
     */
    private function buildMultipartBody(string $boundary, array $fields, array $files): string
    {
        $eol = "\r\n";
        $body = '';
        foreach ($fields as $name => $value) {
            $safeName = str_replace(['"', "\r", "\n"], '', (string) $name);
            $body .= '--' . $boundary . $eol;
            $body .= 'Content-Disposition: form-data; name="' . $safeName . '"' . $eol . $eol;
            $body .= $value . $eol;
        }
        foreach ($files as $fieldName => $file) {
            $safeField = str_replace(['"', "\r", "\n"], '', (string) $fieldName);
            $safeFilename = str_replace(['"', "\r", "\n", '\\', '/'], '_', basename($file['filename']));
            if ($safeFilename === '' || $safeFilename === '.' || $safeFilename === '..') {
                $safeFilename = 'upload.bin';
            }
            $contentType = preg_match('#^[a-zA-Z0-9.+-]+/[a-zA-Z0-9.+_-]+$#D', $file['content_type']) === 1
                ? $file['content_type']
                : 'application/octet-stream';
            $body .= '--' . $boundary . $eol;
            $body .= 'Content-Disposition: form-data; name="' . $safeField . '"; filename="' . $safeFilename . '"' . $eol;
            $body .= 'Content-Type: ' . $contentType . $eol . $eol;
            $body .= $file['bytes'] . $eol;
        }
        return $body . '--' . $boundary . '--' . $eol;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, string $endpoint, array $headers, ?array $body = null): HttpResponse
    {
        try {
            $encoded = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR);
            return $this->api->request($method, $endpoint, $headers, $encoded);
        } catch (ApiException|\JsonException) {
            throw new CentralBridgeError('unavailable', 'Central Fonitas API is currently unreachable.', 503);
        }
    }

    /** @return array<string, mixed> */
    private function decodeJson(HttpResponse $response): array
    {
        if (!preg_match('#^application/json(?:\s*;\s*charset=[a-zA-Z0-9_-]+)?$#iD', $response->header('Content-Type') ?? '')) {
            throw new CentralBridgeError('invalid_response', 'Unexpected central API response format.', 502);
        }
        try {
            $decoded = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new CentralBridgeError('invalid_response', 'Malformed JSON from central API.', 502);
        }
        if (!is_array($decoded)) {
            throw new CentralBridgeError('invalid_response', 'Unexpected central API payload.', 502);
        }
        return $decoded;
    }

    /** @return array{access: string, refresh: string} */
    private function extractAuthCookies(HttpResponse $response): array
    {
        $access = null;
        $refresh = null;
        foreach ($response->headerValues('set-cookie') as $cookieHeader) {
            $firstSegment = trim(explode(';', $cookieHeader, 2)[0]);
            $eq = strpos($firstSegment, '=');
            if ($eq === false) {
                continue;
            }
            $name = trim(substr($firstSegment, 0, $eq));
            $value = trim(substr($firstSegment, $eq + 1));
            if ($name === self::ACCESS_COOKIE && $value !== '') {
                $access = $value;
            } elseif ($name === self::REFRESH_COOKIE && $value !== '') {
                $refresh = $value;
            }
        }
        if ($access === null || $refresh === null) {
            throw new CentralBridgeError('invalid_response', 'Central authentication did not return session tokens.', 502);
        }
        return ['access' => $access, 'refresh' => $refresh];
    }

    /** @param array<string, mixed> $user */
    private function buildSessionFromUser(
        int $ownerAccountId,
        array $user,
        #[\SensitiveParameter] string $accessToken,
        #[\SensitiveParameter] string $refreshToken,
        string $fallbackEmail,
    ): CentralSession {
        $userId = is_string($user['public_id'] ?? null) ? $user['public_id'] : '';
        $displayName = is_string($user['display_name'] ?? null) && trim($user['display_name']) !== ''
            ? trim($user['display_name'])
            : $fallbackEmail;
        $primaryEmail = is_array($user['primary_email'] ?? null) && is_string($user['primary_email']['email'] ?? null)
            ? $user['primary_email']['email']
            : $fallbackEmail;

        return new CentralSession(
            $ownerAccountId,
            $this->config->base,
            $accessToken,
            $refreshToken,
            $userId,
            $primaryEmail,
            $displayName,
            null,
            null,
            gmdate('Y-m-d\TH:i:s\Z'),
        );
    }

    private function mapError(int $status, string $context): CentralBridgeError
    {
        return match ($status) {
            401 => new CentralBridgeError(
                $context === 'login' ? 'invalid_credentials' : ($context === 'mfa' ? 'invalid_mfa' : 'session_expired'),
                $context === 'login'
                    ? 'Invalid Fonitas email or password.'
                    : ($context === 'mfa' ? 'Invalid or expired authenticator code.' : 'Central Fonitas session expired. Please sign in again.'),
                401
            ),
            403 => new CentralBridgeError('forbidden', 'Your Fonitas account does not have permission for this action.', 403),
            404 => new CentralBridgeError('not_found', 'Requested central resource was not found.', 404),
            409 => new CentralBridgeError('conflict', 'A conflicting central resource already exists.', 409),
            422 => new CentralBridgeError('validation_failed', 'Central API rejected the submitted values.', 422),
            429 => new CentralBridgeError('rate_limited', 'Too many requests to Fonitas. Please wait a moment and try again.', 429),
            default => new CentralBridgeError('unavailable', 'Central Fonitas API returned an unexpected error.', $status),
        };
    }
}
