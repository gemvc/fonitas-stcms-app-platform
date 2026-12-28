<?php

declare(strict_types=1);

namespace Fonitas\Platform\Administration;

use Fonitas\Platform\PanelAuth\PanelPrincipal;

/** Role-filtered landing snapshot rules for the staff overview after sign-in. */
final class OverviewHome
{
    /**
     * @return array{
     *   show_license: bool,
     *   show_apps: bool,
     *   show_staff: bool,
     *   show_members: bool,
     *   show_tickets: bool,
     *   show_sales: bool,
     *   show_content: bool,
     *   show_onboarding: bool,
     *   show_branding: bool
     * }
     */
    public static function visibility(PanelPrincipal $principal): array
    {
        $admin = $principal->isAdmin();

        return [
            'show_license' => true,
            'show_apps' => $admin || $principal->canManageFinance() || $principal->canManageContent(),
            'show_staff' => $admin,
            'show_members' => $admin,
            'show_tickets' => $principal->canAccessSupportQueue(),
            'show_sales' => $principal->canManageFinance(),
            'show_content' => $principal->canManageContent(),
            'show_onboarding' => $admin,
            'show_branding' => $admin || $principal->canManageContent(),
        ];
    }

    public static function daysUntil(int $validUntil, int $now): int
    {
        if ($validUntil <= $now) {
            return 0;
        }

        return (int) ceil(($validUntil - $now) / 86400);
    }

    /**
     * @return list<array{href: string, key: string}>
     */
    public static function actions(PanelPrincipal $principal, string $lang): array
    {
        $prefix = '/' . ($lang === 'de' ? 'de' : 'en');
        $actions = [];

        if ($principal->canAccessSupportQueue()) {
            $actions[] = ['href' => $prefix . '/admin/tickets', 'key' => 'tickets'];
            if ($principal->isAdmin() || $principal->supportScope->value === 'ALL_APPS') {
                $actions[] = ['href' => $prefix . '/admin/messages', 'key' => 'messages'];
            }
        }
        if ($principal->canManageContent()) {
            $actions[] = ['href' => $prefix . '/admin/pages', 'key' => 'pages'];
            $actions[] = ['href' => $prefix . '/admin/gallery', 'key' => 'gallery'];
            $actions[] = ['href' => $prefix . '/admin/help', 'key' => 'help'];
            $actions[] = ['href' => $prefix . '/account/owner/appearance', 'key' => 'appearance'];
            $actions[] = ['href' => $prefix . '/admin/marketing', 'key' => 'marketing'];
        }
        if ($principal->canManageFinance()) {
            $actions[] = ['href' => $prefix . '/admin/finance', 'key' => 'finance'];
        }
        if ($principal->canManageSystem()) {
            $actions[] = ['href' => $prefix . '/admin/customers', 'key' => 'customers'];
            $actions[] = ['href' => $prefix . '/admin/applications', 'key' => 'applications'];
            $actions[] = ['href' => $prefix . '/admin/fonitas/test', 'key' => 'test_request'];
            $actions[] = ['href' => $prefix . '/admin/staff', 'key' => 'staff'];
            $actions[] = ['href' => $prefix . '/admin/settings', 'key' => 'branding'];
        }

        return $actions;
    }
}
