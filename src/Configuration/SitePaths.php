<?php

declare(strict_types=1);

namespace Fonitas\Platform\Configuration;

/**
 * Resolves the OEM site root separately from the Composer package root.
 * Site files win; missing OEM files fall back to package defaults.
 */
final class SitePaths
{
    private static ?string $siteRoot = null;
    private static ?string $packageRoot = null;

    public static function boot(string $siteRoot, ?string $packageRoot = null): void
    {
        self::$siteRoot = rtrim($siteRoot, '/');
        self::$packageRoot = rtrim($packageRoot ?? self::detectPackageRoot(), '/');
    }

    public static function reset(): void
    {
        self::$siteRoot = null;
        self::$packageRoot = null;
    }

    public static function booted(): bool
    {
        return self::$siteRoot !== null;
    }

    public static function bootFromCli(): string
    {
        $package = self::detectPackageRoot();
        $site = self::detectSiteRoot();
        self::boot($site, $package);
        return self::siteRoot();
    }

    public static function siteRoot(): string
    {
        return self::$siteRoot ?? self::detectSiteRoot();
    }

    public static function packageRoot(): string
    {
        return self::$packageRoot ?? self::detectPackageRoot();
    }

    public static function isSplit(): bool
    {
        return self::siteRoot() !== self::packageRoot();
    }

    public static function detectPackageRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function detectSiteRoot(?string $hint = null): string
    {
        if (is_string($hint) && $hint !== '') {
            if (!is_dir($hint) && !mkdir($hint, 0755, true) && !is_dir($hint)) {
                return rtrim($hint, '/');
            }
            return rtrim((string) realpath($hint) ?: $hint, '/');
        }
        $env = getenv('FONITAS_SITE_ROOT');
        if (is_string($env) && $env !== '' && is_dir($env)) {
            return rtrim($env, '/');
        }
        $cwd = getcwd();
        if (is_string($cwd) && (is_file($cwd . '/public/index.php') || is_file($cwd . '/.env') || is_file($cwd . '/composer.json'))) {
            return $cwd;
        }
        return self::detectPackageRoot();
    }

    public static function resolve(string $relative): ?string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }
        $site = self::siteRoot() . '/' . $relative;
        if (is_file($site) && !is_link($site)) {
            return $site;
        }
        $package = self::packageRoot() . '/' . $relative;
        if (is_file($package) && !is_link($package)) {
            return $package;
        }
        return null;
    }

    /** @return list<string> */
    public static function loaderPaths(): array
    {
        $paths = [];
        foreach (['pages', 'templates', 'components', 'email-templates'] as $dir) {
            foreach ([self::siteRoot(), self::packageRoot()] as $root) {
                $path = $root . '/' . $dir;
                if (is_dir($path) && !is_link($path) && !in_array($path, $paths, true)) {
                    $paths[] = $path;
                }
            }
        }
        return $paths;
    }

    public static function migrationsDir(): string
    {
        return self::packageRoot() . '/database/migrations';
    }

    public static function applicationsDir(): string
    {
        if (self::isSplit() || is_dir(self::siteRoot() . '/applications')) {
            return self::siteRoot() . '/applications';
        }
        return self::siteRoot() . '/var/app-releases';
    }

    public static function publicFilesDir(): string
    {
        return self::siteRoot() . '/public/files';
    }

    public static function emailTemplatesDir(): string
    {
        $site = self::siteRoot() . '/email-templates';
        if (is_dir($site) && !is_link($site)) {
            return $site;
        }
        return self::packageRoot() . '/email-templates';
    }

    public static function assetsBuildDir(): string
    {
        $site = self::siteRoot() . '/public/assets/build';
        if (is_file($site . '/.vite/manifest.json')) {
            return $site;
        }
        return self::packageRoot() . '/public/assets/build';
    }

    public static function themeDir(string $slug): ?string
    {
        foreach ([self::siteRoot(), self::packageRoot()] as $root) {
            $dir = $root . '/templates/themes/' . $slug;
            if (is_dir($dir) && !is_link($dir)) {
                return $dir;
            }
        }
        return null;
    }

    /** @return list<string> */
    public static function themeRoots(): array
    {
        $roots = [];
        foreach ([self::siteRoot(), self::packageRoot()] as $root) {
            $dir = $root . '/templates/themes';
            if (is_dir($dir) && !is_link($dir) && !in_array($dir, $roots, true)) {
                $roots[] = $dir;
            }
        }
        return $roots;
    }
}
