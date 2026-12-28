<?php

declare(strict_types=1);

namespace Fonitas\WebLicense\Transport;

use Fonitas\WebLicense\Exception\TransportException;

/**
 * Transport contract for Fonitas Web License v1 HTTPS exchanges.
 */
interface AuthorityInterface
{
    /**
     * POST /api/v1/license/web/activate
     *
     * @throws TransportException
     */
    public function activate(#[\SensitiveParameter] string $enrollmentKey, #[\SensitiveParameter] string $runtimeToken): string;

    /**
     * POST /api/v1/license/web/refresh
     *
     * @throws TransportException
     */
    public function refresh(#[\SensitiveParameter] string $runtimeToken): string;

    /**
     * POST /api/v1/license/web/deactivate
     *
     * @throws TransportException
     */
    public function deactivate(#[\SensitiveParameter] string $runtimeToken): void;

    /**
     * GET {issuer}/.well-known/jwks.json
     *
     * @return array<string, mixed> Validated Ed25519 JWK matching $kid
     * @throws TransportException
     */
    public function fetchJwk(string $kid): array;
}
