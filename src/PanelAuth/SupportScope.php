<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

/** Application visibility scope for PANEL_SUPPORT staff members. */
enum SupportScope: string
{
    /** Access to support tickets across all applications bound to this installation. */
    case AllApps = 'ALL_APPS';

    /** Access restricted strictly to the explicit allowed_application_ids list. */
    case ScopedApps = 'SCOPED_APPS';
}
