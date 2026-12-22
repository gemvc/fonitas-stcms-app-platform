<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

use Fonitas\Platform\DeveloperBridge\{CentralApiClient, CentralBridgeError, CentralSession, CentralSessionStore};
use Fonitas\Platform\FonitasIntegration\Identifiers;
use RuntimeException;

/**
 * Coordinates central Ed25519 Panel Staff Assertion issuance and 5-minute
 * online active/revocation rechecks with automatic 24-hour offline outage grace.
 */
final class PanelAuthClient
{
    public function __construct(
        private readonly CentralApiClient $api,
        private readonly PanelSessionStore $panelStore,
        private readonly string $expectedIssuer,
        private readonly string $expectedOrigin,
        private readonly string $expectedInstallationId,
    ) {
    }

    /**
     * Request a fresh Ed25519 panel staff assertion from central Fonitas, verify
     * its signature and claims locally, and persist it encrypted in PanelSessionStore.
     *
     * @return array{principal: PanelPrincipal, session: CentralSession}
     */
    public function issueAndCache(
        string $slotId,
        CentralSession $session,
        string $organizationId,
        ?CentralSessionStore $centralStore = null,
        ?int $now = null,
    ): array {
        if (!Identifiers::uuid($organizationId)) {
            throw new CentralBridgeError('validation_failed', 'Invalid organization ID.', 422);
        }
        $res = $this->api->authenticatedRequest(
            $session,
            'POST',
            '/organizations/' . $organizationId . '/panel-staff/assertion',
            [
                'origin' => $this->expectedOrigin,
                'installation_id' => $this->expectedInstallationId,
            ],
            $centralStore,
        );
        $data = is_array($res['data']) ? $res['data'] : [];
        $jwt = $data['assertion'] ?? null;
        $jwk = $data['jwk'] ?? null;
        if (!is_string($jwt) || !is_array($jwk)) {
            throw new CentralBridgeError('invalid_response', 'Invalid panel assertion payload from central Fonitas.', 502);
        }

        $principal = PanelAssertionVerifier::verify(
            $jwt,
            $jwk,
            $this->expectedIssuer,
            $this->expectedOrigin,
            $this->expectedInstallationId,
            $now,
        );
        $this->panelStore->save($slotId, $jwt, $jwk, $principal->expiresAt);

        return ['principal' => $principal, 'session' => $res['session']];
    }

    /**
     * Resolve the active PanelPrincipal for $slotId:
     * - Verifies the cached Ed25519 assertion locally (fast path: 0 network calls within 5m).
     * - If `needsOnlineRecheck($now)` is true and a central session is available:
     *   - Attempts to refresh from central Fonitas.
     *   - On 401/403 (revoked/deactivated in Fonitas): immediately clears cached slot & returns null.
     *   - On 5xx / network outage: falls back to the verified Ed25519 assertion until `exp` (max 24h).
     */
    public function resolve(
        string $slotId,
        ?CentralSession $centralSession = null,
        ?CentralSessionStore $centralStore = null,
        ?int $now = null,
    ): ?PanelPrincipal {
        $ts = $now ?? time();
        $cached = $this->panelStore->load($slotId);
        if ($cached === null) {
            return null;
        }
        try {
            $principal = PanelAssertionVerifier::verify(
                $cached['assertion'],
                $cached['jwk'],
                $this->expectedIssuer,
                $this->expectedOrigin,
                $this->expectedInstallationId,
                $ts,
            );
        } catch (RuntimeException) {
            $this->panelStore->forget($slotId);
            return null;
        }

        if (!$principal->needsOnlineRecheck($ts) || $centralSession === null || $principal->organizationId === null) {
            return $principal;
        }

        try {
            $refreshed = $this->issueAndCache($slotId, $centralSession, $principal->organizationId, $centralStore, $ts);
            return $refreshed['principal'];
        } catch (CentralBridgeError $e) {
            // Definitive denial / deactivation / revocation in Fonitas -> immediate fail-closed logout.
            if (in_array($e->statusCode, [401, 403, 404], true) || in_array($e->errorCode, ['session_expired', 'forbidden', 'unauthorized'], true)) {
                $this->panelStore->forget($slotId);
                return null;
            }
            // Transient central outage (5xx / unreachable) -> honor verified Ed25519 assertion up to 24h exp.
            return $principal->isExpired($ts) ? null : $principal;
        } catch (RuntimeException) {
            $this->panelStore->forget($slotId);
            return null;
        }
    }
}
