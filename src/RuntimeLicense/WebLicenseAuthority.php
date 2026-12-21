<?php

declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

use Fonitas\Platform\FonitasIntegration\RemoteConfig;
use Fonitas\WebLicense\Config;
use Fonitas\WebLicense\Exception\LicenseException;
use Fonitas\WebLicense\Exception\TransportException;
use Fonitas\WebLicense\Profile;
use Fonitas\WebLicense\Transport\HttpAuthority;

/**
 * Platform HTTPS authority adapter backed by the official `fonitas/web-license` PHP SDK.
 */
final readonly class WebLicenseAuthority implements Authority
{
    private Config $sdkConfig;
    private HttpAuthority $http;

    public function __construct(
        RemoteConfig $config,
        string $installationId,
        ?string $issuer = null,
    ) {
        $resolvedIssuer = $issuer !== null && trim($issuer) !== ''
            ? rtrim(trim($issuer), '/')
            : substr($config->base, 0, -strlen('/api/v1'));
        try {
            $this->sdkConfig = new Config(
                profile: Profile::SelfhostedPlatform,
                origin: $config->origin,
                installationId: $installationId,
                applicationId: null,
                issuer: $resolvedIssuer,
                apiBaseUrl: $config->base,
            );
        } catch (LicenseException) {
            throw new LicenseFailure();
        }
        $this->http = new HttpAuthority($this->sdkConfig);
    }

    public function issuer(): string
    {
        return $this->sdkConfig->issuer;
    }

    public function enroll(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $credential): string
    {
        try {
            return $this->http->activate($key, $credential);
        } catch (TransportException $e) {
            throw new LicenseFailure($e->transient);
        }
    }

    public function refresh(#[\SensitiveParameter] string $credential): string
    {
        try {
            return $this->http->refresh($credential);
        } catch (TransportException $e) {
            throw new LicenseFailure($e->transient);
        }
    }

    public function deactivate(#[\SensitiveParameter] string $credential): void
    {
        try {
            $this->http->deactivate($credential);
        } catch (TransportException $e) {
            throw new LicenseFailure($e->transient);
        }
    }

    public function jwk(string $kid): array
    {
        try {
            return $this->http->fetchJwk($kid);
        } catch (TransportException $e) {
            throw new LicenseFailure($e->transient);
        }
    }
}
