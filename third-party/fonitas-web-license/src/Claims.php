<?php

declare(strict_types=1);

namespace Fonitas\WebLicense;

/**
 * Immutable verified claims of a Fonitas Web License v1 certificate.
 */
final readonly class Claims
{
    /**
     * @param list<string> $features
     */
    public function __construct(
        public int $version,
        public string $issuer,
        public string $audience,
        public Profile $profile,
        public string $binding,
        public string $licenseId,
        public string $installationId,
        public string $organizationId,
        public ?string $applicationId,
        public string $origin,
        public string $jti,
        public int $generation,
        public string $status,
        public int $iat,
        public int $nbf,
        public int $exp,
        public int $validUntil,
        public int $refreshAfter,
        public int $offlineGraceUntil,
        public string $tier,
        public array $features,
    ) {
    }

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    public function isTrial(): bool
    {
        return $this->status === 'TRIAL';
    }

    public function isDueForRefresh(int $now): bool
    {
        return $now >= $this->refreshAfter;
    }

    /**
     * Subject scope identifiers persisted after activation to pin future verifications.
     *
     * @return array<string, string>
     */
    public function subjectScope(): array
    {
        $scope = [
            'sub' => $this->licenseId,
            'installation_id' => $this->installationId,
            'organization_id' => $this->organizationId,
        ];
        if ($this->applicationId !== null) {
            $scope['application_id'] = $this->applicationId;
        }
        return $scope;
    }
}
