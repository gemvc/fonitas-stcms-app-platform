<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/**
 * Immutable server-side developer session connecting this Owner installation
 * to the central Fonitas API. Tokens are never exposed to browser templates or logs.
 */
final readonly class CentralSession
{
    public function __construct(
        public int $ownerAccountId,
        public string $apiBase,
        #[\SensitiveParameter] public string $accessToken,
        #[\SensitiveParameter] public string $refreshToken,
        public string $userId,
        public string $email,
        public string $displayName,
        public ?string $organizationId,
        public ?string $organizationName,
        public string $connectedAt,
    ) {
        if ($ownerAccountId <= 0 || trim($apiBase) === '' || trim($accessToken) === ''
            || trim($refreshToken) === '' || !Identifiers::uuid($userId)
            || trim($email) === '' || trim($displayName) === '') {
            throw new CentralBridgeError('invalid_session', 'Invalid central developer session.');
        }
        if ($organizationId !== null && !Identifiers::uuid($organizationId)) {
            throw new CentralBridgeError('invalid_session', 'Invalid organization identifier.');
        }
    }

    public function withTokens(#[\SensitiveParameter] string $accessToken, #[\SensitiveParameter] string $refreshToken): self
    {
        return new self(
            $this->ownerAccountId,
            $this->apiBase,
            $accessToken,
            $refreshToken,
            $this->userId,
            $this->email,
            $this->displayName,
            $this->organizationId,
            $this->organizationName,
            $this->connectedAt,
        );
    }

    public function withOrganization(?string $organizationId, ?string $organizationName): self
    {
        return new self(
            $this->ownerAccountId,
            $this->apiBase,
            $this->accessToken,
            $this->refreshToken,
            $this->userId,
            $this->email,
            $this->displayName,
            $organizationId,
            $organizationName,
            $this->connectedAt,
        );
    }

    /** @return array<string, mixed> Safe metadata for Twig templates (no tokens). */
    public function forView(): array
    {
        return [
            'user_id' => $this->userId,
            'email' => $this->email,
            'display_name' => $this->displayName,
            'organization_id' => $this->organizationId,
            'organization_name' => $this->organizationName,
            'connected_at' => $this->connectedAt,
            'api_base' => $this->apiBase,
        ];
    }
}
