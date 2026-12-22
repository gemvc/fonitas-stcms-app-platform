<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

use Fonitas\Platform\FonitasIntegration\Identifiers;
use RuntimeException;

/**
 * Verifies Ed25519-signed central Fonitas Panel Staff Assertions
 * (`typ: fonitas-panel-auth+jwt`, `alg: Ed25519`, `aud: fonitas-panel-auth`).
 *
 * Security invariants:
 * - Asymmetric Ed25519 verification only (never shared symmetric HS256 keys).
 * - Bound to exact issuer, canonical installation origin, and installation UUID.
 * - Offline grace capped at MAX_OFFLINE_GRACE_SECONDS (24 hours), aligned with
 *   RuntimeLicense, while `recheck_after` (5 minutes) drives online revocation
 *   checks whenever central Fonitas is reachable.
 * - Fails closed on `active !== true`, invalid roles, or missing scoped app IDs.
 */
final class PanelAssertionVerifier
{
    public const TOKEN_TYPE = 'fonitas-panel-auth+jwt';
    public const AUDIENCE = 'fonitas-panel-auth';
    public const MAX_OFFLINE_GRACE_SECONDS = 86400; // 24 hours
    public const DEFAULT_RECHECK_SECONDS = 300;     // 5 minutes
    private const MAX_CLOCK_SKEW_SECONDS = 60;

    /**
     * Verify a compact Ed25519 JWS against the central public JWK and bind it
     * to this installation's canonical issuer, origin, and installation ID.
     *
     * @param array<string, mixed> $jwk OKP/Ed25519 public JWK (`kty`, `crv`, `kid`, `x`)
     */
    public static function verify(
        string $jwt,
        array $jwk,
        string $expectedIssuer,
        string $expectedOrigin,
        string $expectedInstallationId,
        ?int $now = null,
    ): PanelPrincipal {
        $ts = $now ?? time();
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed panel assertion.');
        }

        $header = self::decodeJsonSegment($parts[0]);
        $claims = self::decodeJsonSegment($parts[1]);
        $signature = self::base64UrlDecode($parts[2]);

        if (($header['alg'] ?? null) !== 'Ed25519'
            || ($header['typ'] ?? null) !== self::TOKEN_TYPE
            || !is_string($header['kid'] ?? null) || $header['kid'] === '') {
            throw new RuntimeException('Unsupported panel assertion header.');
        }

        if (($jwk['kty'] ?? null) !== 'OKP'
            || ($jwk['crv'] ?? null) !== 'Ed25519'
            || ($jwk['kid'] ?? null) !== $header['kid']
            || !is_string($jwk['x'] ?? null)) {
            throw new RuntimeException('Signing key mismatch.');
        }

        $publicKey = self::base64UrlDecode($jwk['x']);
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Invalid Ed25519 key or signature length.');
        }

        $signingInput = $parts[0] . '.' . $parts[1];
        if (!sodium_crypto_sign_verify_detached($signature, $signingInput, $publicKey)) {
            throw new RuntimeException('Invalid panel assertion signature.');
        }

        // Validate binding & temporal claims.
        if (($claims['iss'] ?? null) !== $expectedIssuer
            || ($claims['aud'] ?? null) !== self::AUDIENCE
            || ($claims['origin'] ?? null) !== $expectedOrigin
            || ($claims['installation_id'] ?? null) !== $expectedInstallationId
            || !Identifiers::uuid($claims['sub'] ?? null)
            || !Identifiers::uuid($claims['org_id'] ?? null)
            || ($claims['active'] ?? null) !== true) {
            throw new RuntimeException('Panel assertion binding or active status rejected.');
        }

        $email = $claims['email'] ?? null;
        $displayName = $claims['name'] ?? null;
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !is_string($displayName) || trim($displayName) === '' || strlen($displayName) > 160) {
            throw new RuntimeException('Invalid panel assertion identity claims.');
        }

        $iat = $claims['iat'] ?? null;
        $nbf = $claims['nbf'] ?? $iat;
        $exp = $claims['exp'] ?? null;
        $recheck = $claims['recheck_after'] ?? null;
        if (!is_int($iat) || !is_int($nbf) || !is_int($exp) || !is_int($recheck)
            || $iat > $ts + self::MAX_CLOCK_SKEW_SECONDS
            || $nbf > $ts + self::MAX_CLOCK_SKEW_SECONDS
            || $exp <= $iat
            || ($exp - $iat) > self::MAX_OFFLINE_GRACE_SECONDS
            || $ts >= $exp
            || $recheck < $iat || $recheck > $exp) {
            throw new RuntimeException('Panel assertion expired or exceeds 24h offline grace.');
        }

        // Validate roles & support application scope.
        $rawRoles = $claims['roles'] ?? null;
        if (!is_array($rawRoles) || !array_is_list($rawRoles) || $rawRoles === []) {
            throw new RuntimeException('Panel assertion must contain at least one valid role.');
        }
        $roles = [];
        foreach ($rawRoles as $rawRole) {
            if (!is_string($rawRole)) {
                throw new RuntimeException('Invalid panel role claim.');
            }
            $role = PanelRole::tryFrom($rawRole);
            if ($role === null) {
                throw new RuntimeException('Unknown panel role claim.');
            }
            if (!in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }

        $scopeRaw = $claims['support_scope'] ?? SupportScope::ScopedApps->value;
        $scope = is_string($scopeRaw) ? SupportScope::tryFrom($scopeRaw) : null;
        if ($scope === null) {
            throw new RuntimeException('Invalid support_scope claim.');
        }

        $rawApps = $claims['allowed_application_ids'] ?? [];
        if (!is_array($rawApps) || !array_is_list($rawApps)) {
            throw new RuntimeException('Invalid allowed_application_ids claim.');
        }
        $allowedApps = [];
        foreach ($rawApps as $appId) {
            if (!Identifiers::uuid($appId)) {
                throw new RuntimeException('Invalid application UUID in allowed_application_ids.');
            }
            if (!in_array($appId, $allowedApps, true)) {
                $allowedApps[] = $appId;
            }
        }

        // A SCOPED_APPS support-only agent with zero allowed apps has no valid scope.
        if (in_array(PanelRole::Support, $roles, true)
            && !in_array(PanelRole::Admin, $roles, true)
            && $scope === SupportScope::ScopedApps
            && $allowedApps === []) {
            throw new RuntimeException('SCOPED_APPS support role requires at least one allowed application.');
        }

        return new PanelPrincipal(
            $claims['sub'],
            strtolower($email),
            trim($displayName),
            $claims['org_id'],
            $expectedInstallationId,
            $roles,
            $scope,
            $allowedApps,
            $iat,
            $recheck,
            $exp,
            'central_ed25519',
        );
    }

    /** @return array<string, mixed> */
    private static function decodeJsonSegment(string $segment): array
    {
        $raw = self::base64UrlDecode($segment);
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Malformed panel assertion JSON.');
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Malformed panel assertion object.');
        }
        return $decoded;
    }

    private static function base64UrlDecode(string $encoded): string
    {
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            throw new RuntimeException('Invalid base64url segment.');
        }
        $pad = strlen($encoded) % 4;
        if ($pad === 1) {
            throw new RuntimeException('Invalid base64url length.');
        }
        if ($pad > 0) {
            $encoded .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if (!is_string($decoded)) {
            throw new RuntimeException('Invalid base64url encoding.');
        }
        return $decoded;
    }
}
