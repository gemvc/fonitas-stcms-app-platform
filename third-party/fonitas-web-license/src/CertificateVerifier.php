<?php

declare(strict_types=1);

namespace Fonitas\WebLicense;

use Fonitas\WebLicense\Exception\LicenseException;

/**
 * Strict verifier for Fonitas Web License v1.0.0 certificates (RFC 9864 Ed25519).
 * Enforces exact profile isolation, zero extra claims, recursive duplicate JSON key rejection,
 * clock rollback resistance, and exact 24h offline-grace / 1h refresh window invariants.
 */
final class CertificateVerifier
{
    public const int VERSION = 1;
    public const string ALG = 'Ed25519';
    public const string TYP = 'fonitas-web-license+jwt';
    public const string BINDING = 'DOMAIN';
    public const int MAX_LIFETIME_SECONDS = 86400;
    public const int REFRESH_SECONDS = 3600;
    public const int MAX_TOKEN_BYTES = 8192;
    public const int MAX_FEATURES = 128;

    /** @var list<string> */
    private const array STATUSES = ['TRIAL', 'ACTIVE'];

    /** @var list<string> */
    private const array REQUIRED_CLAIMS = [
        'v',
        'iss',
        'aud',
        'purpose',
        'binding',
        'sub',
        'installation_id',
        'organization_id',
        'origin',
        'jti',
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

    private const string IDENT_PATTERN = '/\A[A-Za-z0-9_-]{1,64}\z/';

    /**
     * Extract `kid` from an unverified token header solely to select the pinned JWK.
     */
    public static function extractKid(#[\SensitiveParameter] string $token): ?string
    {
        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        $rawHeader = self::decodeBase64Url($parts[0]);
        if ($rawHeader === null) {
            return null;
        }
        $header = self::decodeJsonObject($rawHeader);
        if ($header === null || !self::hasExactKeys($header, ['alg', 'typ', 'kid'])) {
            return null;
        }
        if ($header['alg'] !== self::ALG || $header['typ'] !== self::TYP) {
            return null;
        }
        $kid = $header['kid'];
        return is_string($kid) && preg_match(self::IDENT_PATTERN, $kid) === 1 ? $kid : null;
    }

    /**
     * Validate a JWK against protocol v1.0.0 rules and return the raw 32-byte Ed25519 public key.
     *
     * @param array<string, mixed> $jwk
     */
    public static function validateJwk(array $jwk, string $expectedKid): string
    {
        if (array_key_exists('d', $jwk)) {
            throw new LicenseException('JWK must not contain private key material.');
        }
        if (($jwk['kty'] ?? null) !== 'OKP'
            || ($jwk['crv'] ?? null) !== self::ALG
            || ($jwk['use'] ?? null) !== 'sig'
            || ($jwk['alg'] ?? null) !== self::ALG
            || ($jwk['kid'] ?? null) !== $expectedKid
            || preg_match(self::IDENT_PATTERN, $expectedKid) !== 1
            || !is_string($jwk['x'] ?? null)) {
            throw new LicenseException('Invalid Ed25519 JWK metadata.');
        }
        $rawKey = self::decodeBase64Url($jwk['x']);
        if ($rawKey === null || strlen($rawKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new LicenseException('Invalid Ed25519 public key length.');
        }
        return $rawKey;
    }

    /**
     * Verify a compact JWS certificate against a pinned JWK, profile, scope, and clock state.
     *
     * @param array<string, mixed> $jwk
     * @param array<string, string> $expectedScope Keys: iss, origin, installation_id, plus optional sub, organization_id, application_id
     */
    public static function verify(
        #[\SensitiveParameter] string $token,
        array $jwk,
        Profile $profile,
        array $expectedScope,
        int $now,
        ?int $expectedGeneration = null,
        int $lastIat = 0,
        int $lastSeen = 0,
    ): VerificationResult {
        if (!extension_loaded('sodium')) {
            throw new LicenseException('ext-sodium is required for Ed25519 verification.');
        }
        if (strlen($token) > self::MAX_TOKEN_BYTES) {
            return new VerificationResult(Decision::Signature);
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return new VerificationResult(Decision::Signature);
        }

        $rawHeader = self::decodeBase64Url($parts[0]);
        $rawPayload = self::decodeBase64Url($parts[1]);
        $rawSig = self::decodeBase64Url($parts[2]);
        if ($rawHeader === null || $rawPayload === null || $rawSig === null
            || strlen($rawSig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return new VerificationResult(Decision::Signature);
        }

        $jwkKid = $jwk['kid'] ?? null;
        if (!is_string($jwkKid)) {
            return new VerificationResult(Decision::Header);
        }
        try {
            $publicKey = self::validateJwk($jwk, $jwkKid);
        } catch (LicenseException) {
            return new VerificationResult(Decision::Header);
        }

        if (!sodium_crypto_sign_verify_detached($rawSig, $parts[0] . '.' . $parts[1], $publicKey)) {
            return new VerificationResult(Decision::Signature);
        }

        $header = self::decodeJsonObject($rawHeader);
        if ($header === null || !self::hasExactKeys($header, ['alg', 'typ', 'kid'])
            || $header['alg'] !== self::ALG
            || $header['typ'] !== self::TYP
            || $header['kid'] !== $jwkKid
            || !is_string($header['kid'])
            || preg_match(self::IDENT_PATTERN, $header['kid']) !== 1) {
            return new VerificationResult(Decision::Header);
        }

        $payload = self::decodeJsonObject($rawPayload);
        $expectedFields = [...self::REQUIRED_CLAIMS, ...$profile->extraIds()];
        if ($payload === null
            || !self::hasExactKeys($payload, $expectedFields)
            || $payload['v'] !== self::VERSION
            || $payload['aud'] !== $profile->audience()
            || $payload['purpose'] !== $profile->value
            || $payload['binding'] !== self::BINDING) {
            return new VerificationResult(Decision::Profile);
        }

        foreach ($expectedScope as $key => $expectedValue) {
            if (($payload[$key] ?? null) !== $expectedValue) {
                return new VerificationResult(Decision::Scope);
            }
        }

        $uuidFields = ['sub', 'installation_id', 'organization_id', 'jti', ...$profile->extraIds()];
        foreach ($uuidFields as $field) {
            if (!Config::isUuid($payload[$field] ?? null)) {
                return new VerificationResult(Decision::Scope);
            }
        }
        if (!is_string($payload['iss'] ?? null) || !Config::isValidOrigin($payload['iss'])
            || !is_string($payload['origin'] ?? null) || !Config::isValidOrigin($payload['origin'])) {
            return new VerificationResult(Decision::Scope);
        }

        $generation = $payload['generation'];
        $iat = $payload['iat'];
        if (!is_int($generation) || $generation <= 0
            || ($expectedGeneration !== null && $generation !== $expectedGeneration)
            || !is_int($iat) || $iat < $lastIat
            || $now < $lastSeen) {
            return new VerificationResult(Decision::Rollback);
        }

        $status = $payload['status'];
        $tier = $payload['tier'];
        $features = $payload['features'];
        if (!is_string($status) || !in_array($status, self::STATUSES, true)
            || !is_string($tier) || preg_match(self::IDENT_PATTERN, $tier) !== 1
            || !is_array($features) || !array_is_list($features) || count($features) > self::MAX_FEATURES) {
            return new VerificationResult(Decision::Rights);
        }
        $seenFeatures = [];
        foreach ($features as $feature) {
            if (!is_string($feature) || preg_match(self::IDENT_PATTERN, $feature) !== 1 || isset($seenFeatures[$feature])) {
                return new VerificationResult(Decision::Rights);
            }
            $seenFeatures[$feature] = true;
        }

        $nbf = $payload['nbf'];
        $exp = $payload['exp'];
        $validUntil = $payload['valid_until'];
        $refreshAfter = $payload['refresh_after'];
        $offlineGraceUntil = $payload['offline_grace_until'];
        if (!is_int($iat) || $iat <= 0
            || !is_int($nbf) || $nbf <= 0
            || !is_int($exp) || $exp <= 0
            || !is_int($validUntil) || $validUntil <= 0
            || !is_int($refreshAfter) || $refreshAfter <= 0
            || !is_int($offlineGraceUntil) || $offlineGraceUntil <= 0
            || $nbf !== $iat
            || $validUntil <= $iat
            || $exp !== min($iat + self::MAX_LIFETIME_SECONDS, $validUntil)
            || $offlineGraceUntil !== $exp
            || $refreshAfter !== min($iat + self::REFRESH_SECONDS, $exp)) {
            return new VerificationResult(Decision::Window);
        }

        if ($now < $nbf || $now >= $exp) {
            return new VerificationResult(Decision::Time);
        }

        /** @var list<string> $validatedFeatures */
        $validatedFeatures = $features;
        $claims = new Claims(
            version: $payload['v'],
            issuer: $payload['iss'],
            audience: $payload['aud'],
            profile: $profile,
            binding: $payload['binding'],
            licenseId: $payload['sub'],
            installationId: $payload['installation_id'],
            organizationId: $payload['organization_id'],
            applicationId: $profile->requiresApplicationId() ? (string) $payload['application_id'] : null,
            origin: $payload['origin'],
            jti: $payload['jti'],
            generation: $generation,
            status: $status,
            iat: $iat,
            nbf: $nbf,
            exp: $exp,
            validUntil: $validUntil,
            refreshAfter: $refreshAfter,
            offlineGraceUntil: $offlineGraceUntil,
            tier: $tier,
            features: $validatedFeatures,
        );

        return new VerificationResult(
            $now >= $refreshAfter ? Decision::Refresh : Decision::Allow,
            $claims,
        );
    }

    public static function decodeBase64Url(string $part): ?string
    {
        if ($part === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $part) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($part, '-_', '+/'), true);
        if ($bytes === false || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $part) {
            return null;
        }
        return $bytes;
    }

    /** @return array<string, mixed>|null */
    private static function decodeJsonObject(string $raw): ?array
    {
        if (!self::isValidUtf8($raw) || self::hasDuplicateJsonKeys($raw)) {
            return null;
        }
        try {
            $value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($value) || array_is_list($value)) {
            return null;
        }
        return $value;
    }

    private static function isValidUtf8(string $raw): bool
    {
        return preg_match('//u', $raw) === 1;
    }

    /**
     * Reject duplicate object member names at every nesting depth (RFC 8725 / protocol v1.0.0).
     */
    public static function hasDuplicateJsonKeys(string $json): bool
    {
        $len = strlen($json);
        $i = 0;
        /** @var list<array{type: string, keys: array<string, true>, expectKey: bool}> $stack */
        $stack = [];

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
                        break;
                    }
                    $i++;
                }
                if ($i >= $len) {
                    return true;
                }
                $rawString = substr($json, $start, $i - $start + 1);
                $i++;
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['type'] === 'obj' && $stack[$top]['expectKey']) {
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
                }
                continue;
            }
            $i++;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $object
     * @param list<string> $expectedKeys
     */
    private static function hasExactKeys(array $object, array $expectedKeys): bool
    {
        if (count($object) !== count($expectedKeys)) {
            return false;
        }
        foreach ($expectedKeys as $key) {
            if (!array_key_exists($key, $object)) {
                return false;
            }
        }
        return true;
    }
}
