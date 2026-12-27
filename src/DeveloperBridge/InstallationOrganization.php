<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\FonitasIntegration\Identifiers;
use Fonitas\Platform\PanelAuth\PanelPrincipal;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;

/**
 * Pins a Business Portal session to the organization that owns this installation.
 * License claims win, then the staff assertion, then a still-valid session org.
 * The first listed membership is never used when several organizations remain possible.
 */
final class InstallationOrganization
{
    /**
     * @param list<array{id: string, display_name?: string}> $organizations
     * @return array{id: string, display_name: string}|null
     */
    public static function resolve(
        ?string $licensedOrgId,
        ?string $assertionOrgId,
        array $organizations,
        ?string $sessionOrgId = null,
    ): ?array {
        foreach ([$licensedOrgId, $assertionOrgId] as $candidate) {
            $matched = self::match($candidate, $organizations);
            if ($matched !== null) {
                return $matched;
            }
            if (Identifiers::uuid($candidate)) {
                return ['id' => $candidate, 'display_name' => ''];
            }
        }

        $sessionMatch = self::match($sessionOrgId, $organizations);
        if ($sessionMatch !== null) {
            return $sessionMatch;
        }
        if ($organizations === [] && Identifiers::uuid($sessionOrgId)) {
            return ['id' => $sessionOrgId, 'display_name' => ''];
        }

        if (count($organizations) === 1 && Identifiers::uuid($organizations[0]['id'] ?? null)) {
            return [
                'id' => $organizations[0]['id'],
                'display_name' => (string) ($organizations[0]['display_name'] ?? ''),
            ];
        }

        return null;
    }

    /**
     * @param list<array{id: string, display_name?: string}> $organizations
     */
    public static function pinSession(
        string $root,
        CentralSession $session,
        CentralSessionStore $store,
        ?PanelPrincipal $principal,
        array $organizations = [],
    ): CentralSession {
        $pinned = self::resolve(
            RuntimeGate::installationOrganizationId($root),
            $principal?->organizationId,
            $organizations,
            $session->organizationId,
        );
        if ($pinned === null) {
            return $session;
        }
        $name = $pinned['display_name'] !== '' ? $pinned['display_name'] : $session->organizationName;
        if ($session->organizationId === $pinned['id'] && $session->organizationName === $name) {
            return $session;
        }
        $updated = $session->withOrganization($pinned['id'], $name);
        $store->save($updated);
        return $updated;
    }

    /**
     * @param list<array{id: string, display_name?: string}> $organizations
     * @return array{id: string, display_name: string}|null
     */
    private static function match(?string $organizationId, array $organizations): ?array
    {
        if (!Identifiers::uuid($organizationId)) {
            return null;
        }
        foreach ($organizations as $organization) {
            if (($organization['id'] ?? null) === $organizationId) {
                return [
                    'id' => $organizationId,
                    'display_name' => (string) ($organization['display_name'] ?? ''),
                ];
            }
        }
        return null;
    }
}
