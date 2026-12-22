<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

use Fonitas\Platform\Installation\MySqlConnection;
use PDO;

/**
 * Resolves the active frontend theme ViewModel for any request.
 * Public pages remain renderable with safe defaults if the database is unavailable.
 */
final class ThemeContext
{
    public static function load(string $root, ?PDO $pdo = null): array
    {
        $registry = new ThemeRegistry($root);
        try {
            $connection = $pdo ?? MySqlConnection::open();
            $settings = (new AppearanceRepository($connection))->load();
        } catch (\Throwable) {
            $settings = AppearanceSettings::defaults();
        }
        return $settings->forView($registry);
    }

    /** Return starter theme defaults without attempting a database connection. */
    public static function defaults(string $root): array
    {
        return AppearanceSettings::defaults()->forView(new ThemeRegistry($root));
    }
}
