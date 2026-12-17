<?php
declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/** Strict Ed25519 JWT verification. Do not trust the unsigned companion claims. */
final class Certificate
{
    public const GRACE = 86400;
    public const AUDIENCE = 'fonitas-selfhosted-runtime';

    private static function decode(string $part): string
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

    private static function json(string $part): array
    {
        try {
            $value = json_decode(self::decode($part), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LicenseFailure();
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new LicenseFailure();
        }
        return $value;
    }

    private static function parts(#[\SensitiveParameter] string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || strlen($token) > 8192) {
            throw new LicenseFailure();
        }
        return $parts;
    }

    public static function kid(#[\SensitiveParameter] string $token): string
    {
        $header = self::json(self::parts($token)[0]);
        if (($header['alg'] ?? null) !== 'EdDSA' || ($header['typ'] ?? null) !== 'JWT'
            || array_diff(array_keys($header), ['alg', 'typ', 'kid']) !== []
            || !is_string($header['kid'] ?? null) || !preg_match('/\A[0-9a-f]{16}\z/', $header['kid'])) {
            throw new LicenseFailure();
        }
        return $header['kid'];
    }

    /** The key ID is derived by the central signer from the raw Ed25519 key. */
    public static function publicKey(array $jwk, string $kid): string
    {
        if (($jwk['kid'] ?? null) !== $kid || ($jwk['kty'] ?? null) !== 'OKP'
            || ($jwk['crv'] ?? null) !== 'Ed25519' || ($jwk['alg'] ?? null) !== 'EdDSA'
            || ($jwk['use'] ?? null) !== 'sig' || !is_string($jwk['x'] ?? null)) {
            throw new LicenseFailure();
        }
        $key = self::decode($jwk['x']);
        if (strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || substr(hash('sha256', $key), 0, 16) !== $kid) {
            throw new LicenseFailure();
        }
        return $key;
    }

    /** Verify signature, subject, exact origin, and absolute validity. Expired certificates can be inspected but never enable runtime. */
    public static function verify(#[\SensitiveParameter] string $token, array $jwk, string $issuer, string $origin, int $now, ?array $subject = null): array
    {
        [$h, $p, $s] = self::parts($token);
        $kid = self::kid($token);
        $sig = self::decode($s);
        if (strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($sig, $h . '.' . $p, self::publicKey($jwk, $kid))) {
            throw new LicenseFailure();
        }
        $c = self::json($p);
        foreach (['sub', 'installation_id', 'organization_id', 'jti'] as $name) {
            if (!Identifiers::uuid($c[$name] ?? null)) {
                throw new LicenseFailure();
            }
        }
        foreach (['iat', 'nbf', 'exp', 'valid_until', 'offline_grace_until', 'refresh_after', 'generation'] as $name) {
            if (!is_int($c[$name] ?? null) || $c[$name] <= 0) {
                throw new LicenseFailure();
            }
        }
        if (($c['iss'] ?? null) !== $issuer || ($c['aud'] ?? null) !== self::AUDIENCE
            || ($c['purpose'] ?? null) !== 'SELFHOSTED_PLATFORM' || ($c['origin'] ?? null) !== $origin
            || ($c['kid'] ?? null) !== $kid || !in_array($c['status'] ?? null, ['TRIAL', 'ACTIVE'], true)
            || $c['nbf'] !== $c['iat'] || $c['iat'] > $now
            || $c['valid_until'] <= $c['iat']
            || $c['exp'] !== min($c['iat'] + self::GRACE, $c['valid_until'])
            || $c['offline_grace_until'] !== $c['exp']
            || $c['refresh_after'] !== min($c['iat'] + 3600, $c['exp'])) {
            throw new LicenseFailure();
        }
        $actual = self::subject($c);
        if ($subject !== null && $subject !== $actual) {
            throw new LicenseFailure();
        }
        return $c;
    }

    public static function subject(array $claims): array
    {
        return ['sub' => $claims['sub'], 'installation_id' => $claims['installation_id'], 'organization_id' => $claims['organization_id']];
    }

    public static function valid(array $claims, int $now): bool
    {
        return $now >= $claims['nbf'] && $now < $claims['exp'] && $now < $claims['valid_until'];
    }
}
