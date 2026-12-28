<?php

declare(strict_types=1);

namespace Fonitas\Platform\Configuration;

/** Reads the installed package version from the Composer package root. */
final class PlatformVersion
{
    public static function current(): string
    {
        $path = SitePaths::packageRoot() . '/VERSION';
        $raw = is_file($path) && !is_link($path) ? trim((string) file_get_contents($path)) : '';
        return preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $raw) === 1 ? $raw : '0.0.0';
    }
}
