<?php

declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

/**
 * Strict verifier for the official `fonitas-web-license` v1 protocol
 * (SELFHOSTED_PLATFORM profile: alg=Ed25519, typ=fonitas-web-license+jwt,
 * aud=fonitas-web-platform, binding=DOMAIN, zero extra claims, duplicate-key rejection).
 */
final class WebLicenseCertificate
{
    public const VERSION = 1;
    public const ALG = 'Ed25519';
    public const TYP = 'fonitas-web-license+jwt';
    public const AUDIENCE = 'fonitas-web-platform';
    public const PURPOSE = 'SELFHOSTED_PLATFORM';
    public const BINDING = 'DOMAIN';
    public const MAX_LIFETIME_SECONDS = 86400;
    public const REFRESH_SECONDS = 3600;
    public const MAX_TOKEN_BYTES = 8192;

    /** @var list<string> */
    private const REQUIRED_CLAIMS = [
        'v',
        'iss',
        'aud',
        'purpose',
        'binding',
        'sub',
        'installation_id',
        'organization_id',
        'jti',
        'origin',
        'generation',
        'status',
        'iat',
        'nbf',
        'exp',
        'valid_until',
        'refresh_after',
        'offline_grace_until',
        'tier',
        'features',
    ];

    private const UUID_PATTERN = '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/';
    private const IDENT_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';

    public static function decodeBase64Url(string $part): string
    {
        if ($part === '' || !preg_match('/\A[A-Za-z0-9_-]+\z/', $part)) {
            throw new LicenseFailure();
        }
        $bytes = base64_decode(strtr($part, '-_', '+/'), true);
        if ($bytes === false || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $part) {
            throw new LicenseFailure();
        }
        return $bytes;
    }

    /** @return array<string, mixed> */
    private static function decodeJsonObject(string $raw): array
    {
        if (!mb_check_encoding($raw, 'UTF-8') || self::hasDuplicateJsonKeys($raw)) {
            throw new LicenseFailure();
        }
        try {
            $value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LicenseFailure();
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new LicenseFailure();
        }
        return $value;
    }

    /**
     * Reject duplicate object member names at every depth (RFC 8725 / fonitas-web-license v1).
     */
    public static function hasDuplicateJsonKeys(string $json): bool
    {
        $len = strlen($json);
        $i = 0;
        $stack = []; // each entry: ['type' => 'obj'|'arr', 'keys' => array<string, true>, 'expectKey' => bool]

        while ($i < $len) {
            $ch = $json[$i];
            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                $i++;
                continue;
            }
            if ($ch === '{') {
                $stack[] = ['type' => 'obj', 'keys' => [], 'expectKey' => true];
                $i++;
                continue;
            }
            if ($ch === '[') {
                $stack[] = ['type' => 'arr', 'keys' => [], 'expectKey' => false];
                $i++;
                continue;
            }
            if ($ch === '}' || $ch === ']') {
                array_pop($stack);
                $i++;
                continue;
            }
            if ($ch === ',') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['type'] === 'obj') {
                    $stack[$top]['expectKey'] = true;
                }
                $i++;
                continue;
            }
            if ($ch === ':') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['type'] === 'obj') {
                    $stack[$top]['expectKey'] = false;
                }
                $i++;
                continue;
            }
            if ($ch === '"') {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($json[$i] === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($json[$i] === '"') {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['type'] === 'obj' && $stack[$top]['expectKey']) {
                    $rawString = substr($json, $start, $i - $start);
                    try {
                        $decodedKey = json_decode($rawString, true, 2, JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        return true;
                    }
                    if (!is_string($decodedKey)) {
                        return true;
                    }
                    if (isset($stack[$top]['keys'][$decodedKey])) {
                        return true;
                    }
                    $stack[$top]['keys'][$decodedKey] = true;
                    $stack[$top]['expectKey'] = false;
                }
                continue;
            }
            $i++;
        }
        return false;
    }

    /** @return array{0: string, 1: string, 2: string} */
    private static function parts(#[\SensitiveParameter] string $token): array
    {
        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            throw new LicenseFailure();
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new LicenseFailure();
        }
        return [$parts[0], $parts[1], $parts[2]];
    }

    public static function kid(#[\SensitiveParameter] string $token): string
    {
        [$h] = self::parts($token);
        $header = self::decodeJsonObject(self::decodeBase64Url($h));
        if (count($header) !== 3
            || ($header['alg'] ?? null) !== self::ALG
            || ($header['typ'] ?? null) !== self::TYP
            || !is_string($header['kid'] ?? null)
            || !preg_match(self::IDENT_PATTERN, $header['kid'])) {
            throw new LicenseFailure();
        }
        return $header['kid'];
    }

    /**
     * Validate a trusted Ed25519 public JWK for `fonitas-web-license` v1.
     * Rejects private key material (`d`) and mismatched metadata.
     *
     * @param array<string, mixed> $jwk
     */
    public static function publicKey(array $jwk, string $kid): string
    {
        if (array_key_exists('d', $jwk)
            || ($jwk['kid'] ?? null) !== $kid
            || !preg_match(self::IDENT_PATTERN, $kid)
            || ($jwk['kty'] ?? null) !== 'OKP'
            || ($jwk['crv'] ?? null) !== 'Ed25519'
            || ($jwk['alg'] ?? null) !== self::ALG
            || ($jwk['use'] ?? null) !== 'sig'
            || !is_string($jwk['x'] ?? null)) {
            throw new LicenseFailure();
        }
        $key = self::decodeBase64Url($jwk['x']);
        if (strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new LicenseFailure();
        }
        return $key;
    }

    /**
     * Evaluate the exact `fonitas-web-license` v1 decision taxonomy for SELFHOSTED_PLATFORM.
     * Returns one of: allow, refresh, signature, header, profile, scope, rollback, rights, window, time.
     *
     * @param array<string, mixed> $jwk
     * @param array{iss: string, origin: string, sub?: string, installation_id?: string, organization_id?: string} $scope
     */
    public static function decide(
        #[\SensitiveParameter] string $token,
        array $jwk,
        array $scope,
        int $expectedGeneration,
        int $lastIat,
        int $lastSeen,
        int $now,
    ): string {
        try {
            [$h, $p, $s] = self::parts($token);
            $hBytes = self::decodeBase64Url($h);
            $pBytes = self::decodeBase64Url($p);
            $sig = self::decodeBase64Url($s);
        } catch (LicenseFailure) {
            return 'signature';
        }

        $jwkKid = is_string($jwk['kid'] ?? null) ? $jwk['kid'] : '';
        try {
            $pubKey = self::publicKey($jwk, $jwkKid);
        } catch (LicenseFailure) {
            return 'signature';
        }

        if (strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($sig, $h . '.' . $p, $pubKey)) {
            return 'signature';
        }

        try {
            $header = self::decodeJsonObject($hBytes);
        } catch (LicenseFailure) {
            return 'header';
        }
        if (count($header) !== 3
            || ($header['alg'] ?? null) !== self::ALG
            || ($header['typ'] ?? null) !== self::TYP
            || ($header['kid'] ?? null) !== $jwkKid
            || !is_string($header['kid'] ?? null)
            || !preg_match(self::IDENT_PATTERN, $header['kid'])) {
            return 'header';
        }

        try {
            $c = self::decodeJsonObject($pBytes);
        } catch (LicenseFailure) {
            return 'profile';
        }

        if (count($c) !== count(self::REQUIRED_CLAIMS)) {
            return 'profile';
        }
        foreach (self::REQUIRED_CLAIMS as $field) {
            if (!array_key_exists($field, $c)) {
                return 'profile';
            }
        }
        if ($c['v'] !== self::VERSION
            || $c['aud'] !== self::AUDIENCE
            || $c['purpose'] !== self::PURPOSE
            || $c['binding'] !== self::BINDING) {
            return 'profile';
        }

        foreach (['sub', 'installation_id', 'organization_id', 'jti'] as $uuidField) {
            if (!is_string($c[$uuidField]) || !preg_match(self::UUID_PATTERN, $c[$uuidField])) {
                return 'scope';
            }
        }
        foreach ($scope as $key => $expectedValue) {
            if (($c[$key] ?? null) !== $expectedValue) {
                return 'scope';
            }
        }

        if (!is_int($c['generation']) || $c['generation'] <= 0
            || !is_int($c['iat']) || $c['iat'] <= 0
            || ($expectedGeneration > 0 && $c['generation'] !== $expectedGeneration)
            || $c['iat'] < $lastIat
            || $now < $lastSeen) {
            return 'rollback';
        }

        if (!in_array($c['status'], ['TRIAL', 'ACTIVE'], true)
            || !is_string($c['tier']) || !preg_match(self::IDENT_PATTERN, $c['tier'])
            || !is_array($c['features']) || !array_is_list($c['features'])
            || count($c['features']) > 128) {
            return 'rights';
        }
        $seenFeatures = [];
        foreach ($c['features'] as $feature) {
            if (!is_string($feature) || !preg_match(self::IDENT_PATTERN, $feature) || isset($seenFeatures[$feature])) {
                return 'rights';
            }
            $seenFeatures[$feature] = true;
        }

        foreach (['iat', 'nbf', 'exp', 'refresh_after', 'valid_until', 'offline_grace_until'] as $timeField) {
            if (!is_int($c[$timeField]) || $c[$timeField] <= 0) {
                return 'window';
            }
        }
        if ($c['nbf'] !== $c['iat']
            || $c['valid_until'] <= $c['iat']
            || $c['exp'] !== min($c['iat'] + self::MAX_LIFETIME_SECONDS, $c['valid_until'])
            || $c['offline_grace_until'] !== $c['exp']
            || $c['refresh_after'] !== min($c['iat'] + self::REFRESH_SECONDS, $c['exp'])) {
            return 'window';
        }

        if ($now < $c['nbf'] || $now >= $c['exp']) {
            return 'time';
        }

        return $now >= $c['refresh_after'] ? 'refresh' : 'allow';
    }

    /**
     * Verify signature, profile, scope, rights, and window invariants.
     * Expired certificates are still inspectable when checking cached state,
     * while `valid($claims, $now)` enforces `nbf <= now < exp`.
     *
     * @param array<string, mixed> $jwk
     * @param array{sub?: string, installation_id?: string, organization_id?: string}|null $subject
     * @return array<string, mixed>
     */
    public static function verify(
        #[\SensitiveParameter] string $token,
        array $jwk,
        string $issuer,
        string $origin,
        int $now,
        ?array $subject = null,
    ): array {
        $scope = ['iss' => $issuer, 'origin' => $origin];
        if ($subject !== null) {
            foreach (['sub', 'installation_id', 'organization_id'] as $k) {
                if (isset($subject[$k]) && is_string($subject[$k])) {
                    $scope[$k] = $subject[$k];
                }
            }
        }
        $decision = self::decide($token, $jwk, $scope, 0, 0, 0, $now);
        if (!in_array($decision, ['allow', 'refresh', 'time'], true)) {
            throw new LicenseFailure();
        }
        [, $p] = self::parts($token);
        $claims = self::decodeJsonObject(self::decodeBase64Url($p));
        if ($claims['iat'] > $now) {
            throw new LicenseFailure();
        }
        return $claims;
    }

    /** @param array<string, mixed> $claims */
    public static function subject(array $claims): array
    {
        return [
            'sub' => $claims['sub'],
            'installation_id' => $claims['installation_id'],
            'organization_id' => $claims['organization_id'],
        ];
    }

    /** @param array<string, mixed> $claims */
    public static function valid(array $claims, int $now): bool
    {
        return $now >= $claims['nbf'] && $now < $claims['exp'] && $now < $claims['valid_until'];
    }
}
