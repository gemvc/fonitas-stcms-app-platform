<?php

declare(strict_types=1);

namespace Fonitas\WebLicense;

use Fonitas\WebLicense\Exception\LicenseException;

/**
 * Immutable deployment configuration for Fonitas Web License v1.
 * Pins origin, issuer (JWKS + iss), API base URL, profile, and scope IDs independently.
 */
final readonly class Config
{
    public const string DEFAULT_API_BASE_URL = 'https://api.fonitas.com/api/v1';
    public const string DEFAULT_ISSUER = 'https://web-license.fonitas.com';

    private const string UUID_PATTERN = '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/';

    public string $origin;
    public string $issuer;
    public string $apiBaseUrl;
    public string $installationId;
    public ?string $applicationId;

    public function __construct(
        public Profile $profile,
        string $origin,
        string $installationId,
        ?string $applicationId = null,
        string $issuer = self::DEFAULT_ISSUER,
        string $apiBaseUrl = self::DEFAULT_API_BASE_URL,
    ) {
        if (!self::isValidOrigin($origin)) {
            throw new LicenseException('Origin must be a canonical HTTPS origin (e.g. https://app.example.com) with no port, path, query, or fragment.');
        }
        if (!self::isValidOrigin($issuer)) {
            throw new LicenseException('Issuer must be a canonical HTTPS origin (e.g. https://web-license.fonitas.com).');
        }
        $normalizedApi = rtrim($apiBaseUrl, '/');
        if (!self::isValidApiBaseUrl($normalizedApi)) {
            throw new LicenseException('API base URL must be a canonical HTTPS URL ending with /api/v1.');
        }
        if (!self::isUuid($installationId)) {
            throw new LicenseException('installation_id must be a lowercase hyphenated UUID.');
        }

        if ($profile->requiresApplicationId()) {
            if ($applicationId === null || !self::isUuid($applicationId)) {
                throw new LicenseException('WEB_APPLICATION profile requires a lowercase hyphenated application_id UUID.');
            }
        } elseif ($applicationId !== null) {
            throw new LicenseException('SELFHOSTED_PLATFORM profile forbids application_id.');
        }

        $this->origin = $origin;
        $this->issuer = $issuer;
        $this->apiBaseUrl = $normalizedApi;
        $this->installationId = $installationId;
        $this->applicationId = $applicationId;
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }

    /**
     * Protocol v1.0.0 canonical origin validation:
     * lowercase ASCII DNS name, >= 2 labels, each 1-63 [a-z0-9-] with no leading/trailing hyphen,
     * total <= 253, final label starts with [a-z], https:// on implicit port 443 only.
     */
    public static function isValidOrigin(string $origin): bool
    {
        if (!str_starts_with($origin, 'https://') || strlen($origin) > 261) {
            return false;
        }
        $host = substr($origin, strlen('https://'));
        if ($host === '' || strlen($host) > 253 || preg_match('/[^a-z0-9.-]/', $host) === 1) {
            return false;
        }
        $labels = explode('.', $host);
        if (count($labels) < 2) {
            return false;
        }
        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63 || preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label) !== 1) {
                return false;
            }
        }
        $tld = $labels[count($labels) - 1];
        return preg_match('/\A[a-z]/', $tld) === 1;
    }

    public static function isValidApiBaseUrl(string $url): bool
    {
        if (!str_ends_with($url, '/api/v1')) {
            return false;
        }
        $origin = substr($url, 0, -strlen('/api/v1'));
        return self::isValidOrigin($origin);
    }

    public function expectedHost(): string
    {
        return substr($this->origin, strlen('https://'));
    }
}
