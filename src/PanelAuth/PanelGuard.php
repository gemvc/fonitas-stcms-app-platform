<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

use Fonitas\Platform\Identity\Account;

/**
 * Unified authorization helper for self-hosted admin/staff controllers.
 * Resolves either a centrally verified Ed25519 PanelPrincipal or a backward-
 * compatible local Owner/Support Account into consistent capability checks.
 */
final class PanelGuard
{
    public static function resolve(?PanelPrincipal $centralPrincipal, ?Account $localAccount, ?int $now = null): ?PanelPrincipal
    {
        $ts = $now ?? time();
        if ($centralPrincipal !== null && !$centralPrincipal->isExpired($ts)) {
            return $centralPrincipal;
        }
        if ($localAccount !== null) {
            return PanelPrincipal::fromLocalAccount($localAccount, $ts);
        }
        return null;
    }

    public static function allows(?PanelPrincipal $principal, string $capability, ?string $applicationId = null): bool
    {
        if ($principal === null) {
            return false;
        }
        return match ($capability) {
            'admin', 'system' => $principal->canManageSystem(),
            'home' => true,
            'content' => $principal->canManageContent(),
            'finance' => $principal->canManageFinance(),
            'support' => $principal->canManageSupport($applicationId),
            'support_queue' => $principal->canAccessSupportQueue(),
            default => false,
        };
    }
}
