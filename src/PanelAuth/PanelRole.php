<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

/**
 * Fine-grained panel staff roles managed centrally in Fonitas Organization
 * and enforced locally on self-hosted panels.
 */
enum PanelRole: string
{
    /** Full administrative access to all panel modules, settings, publishing, and team. */
    case Admin = 'PANEL_ADMIN';

    /** Content management: CMS pages, Help/Docs, Gallery, App Showcase, Themes, and Marketing. */
    case Content = 'PANEL_CONTENT';

    /** Financial read/operations: revenue, refunds, invoices, balances, and settlements. */
    case Finance = 'PANEL_FINANCE';

    /** Customer support tickets & inbox (all apps or restricted to specific application UUIDs). */
    case Support = 'PANEL_SUPPORT';
}
