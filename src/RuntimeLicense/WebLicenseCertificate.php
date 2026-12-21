<?php

declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

use Fonitas\WebLicense\CertificateVerifier;
use Fonitas\WebLicense\Decision;
use Fonitas\WebLicense\Exception\LicenseException;
use Fonitas\WebLicense\Profile;

/**
 * Thin platform adapter over the official `fonitas/web-license` PHP SDK
 * (`SELFHOSTED_PLATFORM` profile: alg=Ed25519, typ=fonitas-web-license+jwt,
 * aud=fonitas-web-platform, binding=DOMAIN, zero extra claims, duplicate-key rejection).
 */
final class WebLicenseCertificate
{
    public const VERSION = CertificateVerifier::VERSION;
    public const ALG = CertificateVerifier::ALG;
    public const TYP = CertificateVerifier::TYP;
    public const AUDIENCE = 'fonitas-web-platform';
    public const PURPOSE = Profile::SelfhostedPlatform->value;
    public const BINDING = CertificateVerifier::BINDING;
    public const MAX_LIFETIME_SECONDS = CertificateVerifier::MAX_LIFETIME_SECONDS;
    public const REFRESH_SECONDS = CertificateVerifier::REFRESH_SECONDS;
    public const MAX_TOKEN_BYTES = CertificateVerifier::MAX_TOKEN_BYTES;

    public static function hasDuplicateJsonKeys(string $json): bool
    {
        return CertificateVerifier::hasDuplicateJsonKeys($json);
    }

    public static function kid(#[\SensitiveParameter] string $token): string
    {
        $kid = CertificateVerifier::extractKid($token);
        if ($kid === null) {
            throw new LicenseFailure();
        }
        return $kid;
    }

    /** @param array<string, mixed> $jwk */
    public static function publicKey(array $jwk, string $kid): string
    {
        try {
            return CertificateVerifier::validateJwk($jwk, $kid);
        } catch (LicenseException) {
            throw new LicenseFailure();
        }
    }

    /**
     * Evaluate a compact JWS against the official `fonitas-web-license` v1
     * SELFHOSTED_PLATFORM conformance rules and return the exact decision string.
     *
     * @param array<string, mixed> $jwk
     * @param array<string, string> $scope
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
        $result = CertificateVerifier::verify(
            token: $token,
            jwk: $jwk,
            profile: Profile::SelfhostedPlatform,
            expectedScope: $scope,
            now: $now,
            expectedGeneration: $expectedGeneration > 0 ? $expectedGeneration : null,
            lastIat: $lastIat,
            lastSeen: $lastSeen,
        );
        return $result->decision->value;
    }

    /**
     * Verify signature, profile, scope, rights, and window invariants via `fonitas/web-license`.
     * Expired certificates remain inspectable when checking cached state,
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
        $result = CertificateVerifier::verify(
            token: $token,
            jwk: $jwk,
            profile: Profile::SelfhostedPlatform,
            expectedScope: $scope,
            now: $now,
        );
        if (!in_array($result->decision, [Decision::Allow, Decision::Refresh, Decision::Time], true)) {
            throw new LicenseFailure();
        }

        $parts = explode('.', $token);
        $rawPayload = CertificateVerifier::decodeBase64Url($parts[1]);
        if ($rawPayload === null) {
            throw new LicenseFailure();
        }
        try {
            $claims = json_decode($rawPayload, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LicenseFailure();
        }
        if (!is_array($claims) || !is_int($claims['iat'] ?? null) || $claims['iat'] > $now) {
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
