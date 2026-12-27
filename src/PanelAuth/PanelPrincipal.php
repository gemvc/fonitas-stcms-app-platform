<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

use Fonitas\Platform\Identity\Account;
use Fonitas\Platform\Identity\Role;

/**
 * Immutable authenticated panel staff principal with fine-grained RBAC checks
 * and app-scoped support authorization. Supports both centrally signed Ed25519
 * Fonitas assertions and backward-compatible local Owner/Support accounts.
 */
final readonly class PanelPrincipal
{
    /**
     * @param list<PanelRole> $roles
     * @param list<string> $allowedApplicationIds
     */
    public function __construct(
        public string $userId,
        public string $email,
        public string $displayName,
        public ?string $organizationId,
        public ?string $installationId,
        public array $roles,
        public SupportScope $supportScope,
        public array $allowedApplicationIds,
        public int $issuedAt,
        public int $recheckAfter,
        public int $expiresAt,
        public string $source,
    ) {
    }

    /** Bridge existing local Owner / Support accounts into the unified RBAC model. */
    public static function fromLocalAccount(Account $account, ?int $now = null): ?self
    {
        $ts = $now ?? time();
        if ($account->role === Role::Owner) {
            return new self(
                'local:' . $account->id,
                $account->email,
                $account->email,
                null,
                null,
                [PanelRole::Admin],
                SupportScope::AllApps,
                [],
                $ts,
                $ts + 300,
                $ts + 86400,
                'local_owner',
            );
        }
        if ($account->role === Role::Support) {
            return new self(
                'local:' . $account->id,
                $account->email,
                $account->email,
                null,
                null,
                [PanelRole::Support],
                SupportScope::AllApps,
                [],
                $ts,
                $ts + 300,
                $ts + 86400,
                'local_support',
            );
        }
        return null;
    }

    public function hasRole(PanelRole $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(PanelRole::Admin);
    }

    /** First desk a signed-in staff member should open after authentication. */
    public function homePath(string $lang): string
    {
        return '/' . ($lang === 'de' ? 'de' : 'en') . '/admin';
    }

    /** CMS, Help/Docs, Gallery, App Showcase, Appearance/Themes, and Email Marketing. */
    public function canManageContent(): bool
    {
        return $this->isAdmin() || $this->hasRole(PanelRole::Content);
    }

    /** Sales, revenue, refunds, invoices, balances, and settlements. */
    public function canManageFinance(): bool
    {
        return $this->isAdmin() || $this->hasRole(PanelRole::Finance);
    }

    /** System settings, central workspace bridge, app publishing/QA, and customer directory. */
    public function canManageSystem(): bool
    {
        return $this->isAdmin();
    }

    /**
     * Check whether this principal can view/reply to support tickets.
     * - PANEL_ADMIN: always allowed.
     * - PANEL_SUPPORT + ALL_APPS: allowed for all apps (and un-scoped tickets).
     * - PANEL_SUPPORT + SCOPED_APPS: allowed only when $applicationId is in allowedApplicationIds.
     */
    public function canManageSupport(?string $applicationId = null): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        if (!$this->hasRole(PanelRole::Support)) {
            return false;
        }
        if ($this->supportScope === SupportScope::AllApps) {
            return true;
        }
        return $applicationId !== null && in_array($applicationId, $this->allowedApplicationIds, true);
    }

    /** Whether this principal may open the admin support queue (filtered by allowedSupportApplicationIds()). */
    public function canAccessSupportQueue(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        if (!$this->hasRole(PanelRole::Support)) {
            return false;
        }
        return $this->supportScope === SupportScope::AllApps || $this->allowedApplicationIds !== [];
    }

    /**
     * Return null when unrestricted (Admin or Support/ALL_APPS), or the strict
     * list of allowed application UUIDs for Support/SCOPED_APPS.
     *
     * @return list<string>|null
     */
    public function allowedSupportApplicationIds(): ?array
    {
        if ($this->isAdmin()) {
            return null;
        }
        if (!$this->hasRole(PanelRole::Support)) {
            return [];
        }
        return $this->supportScope === SupportScope::AllApps ? null : $this->allowedApplicationIds;
    }

    public function needsOnlineRecheck(?int $now = null): bool
    {
        return ($now ?? time()) >= $this->recheckAfter;
    }

    public function isExpired(?int $now = null): bool
    {
        return ($now ?? time()) >= $this->expiresAt;
    }

    /**
     * Non-secret view representation compatible with existing admin templates
     * expecting account.email and account.role, plus central RBAC metadata.
     *
     * @return array{email: string, role: string, display_name: string, roles: list<string>, support_scope: string, source: string, expires_at: string, expires_at_unix: int}
     */
    public function forView(): array
    {
        return [
            'email' => $this->email,
            'role' => $this->isAdmin() ? Role::Owner->value : Role::Support->value,
            'display_name' => $this->displayName,
            'roles' => array_map(static fn (PanelRole $r): string => $r->value, $this->roles),
            'support_scope' => $this->supportScope->value,
            'source' => $this->source,
            'expires_at' => gmdate('Y-m-d H:i', $this->expiresAt) . ' UTC',
            'expires_at_unix' => $this->expiresAt,
        ];
    }

    /**
     * Build a non-persisted Account value object (id=0) for central-only staff
     * sessions so existing audit-column and template helpers work without
     * requiring a local identity_users row.
     */
    public function toCompatAccount(): Account
    {
        return new Account(
            0,
            $this->email,
            null,
            true,
            $this->isAdmin() ? Role::Owner : Role::Support,
            0,
            array_map(static fn (PanelRole $r): string => $r->value, $this->roles),
            $this->supportScope->value,
            $this->expiresAt,
        );
    }
}
