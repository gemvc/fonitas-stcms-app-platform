<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use RuntimeException;

/** Publishes the OEM site folders without overwriting owner edits. */
final class SiteSkeleton
{
    public static function publish(string $packageRoot, string $siteRoot): void
    {
        $packageRoot = rtrim($packageRoot, '/');
        $siteRoot = rtrim($siteRoot, '/');
        if (!is_dir($packageRoot) || is_link($packageRoot)) {
            throw new RuntimeException('Package root is missing.');
        }
        if (!is_dir($siteRoot) && !mkdir($siteRoot, 0755, true) && !is_dir($siteRoot)) {
            throw new RuntimeException('Could not create the site root.');
        }

        self::copyTree($packageRoot . '/skeleton', $siteRoot);
        foreach (['pages', 'templates', 'components', 'assets', 'email-templates'] as $dir) {
            self::copyTree($packageRoot . '/' . $dir, $siteRoot . '/' . $dir);
        }
        foreach (['public/files', 'applications', 'email-templates', 'var'] as $dir) {
            $path = $siteRoot . '/' . $dir;
            if (!is_dir($path) && !mkdir($path, $dir === 'var' || $dir === 'applications' ? 0700 : 0755, true) && !is_dir($path)) {
                throw new RuntimeException('Could not create ' . $dir);
            }
        }
        // The public front controller is platform glue, not an OEM template.
        self::copyFile($packageRoot . '/skeleton/public/index.php', $siteRoot . '/public/index.php', true);
        $build = $packageRoot . '/public/assets/build';
        if (is_dir($build)) {
            self::copyTree($build, $siteRoot . '/public/assets/build', true);
        }
    }

    private static function copyTree(string $from, string $to, bool $overwrite = false): void
    {
        if (!is_dir($from) || is_link($from)) {
            return;
        }
        if (!is_dir($to) && !mkdir($to, 0755, true) && !is_dir($to)) {
            throw new RuntimeException('Could not create ' . $to);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink()) {
                continue;
            }
            $target = $to . '/' . $iterator->getSubPathName();
            if ($entry->isDir()) {
                if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
                    throw new RuntimeException('Could not create ' . $target);
                }
                continue;
            }
            if ($entry->isFile() && ($overwrite || !is_file($target))) {
                self::copyFile($entry->getPathname(), $target, $overwrite);
            }
        }
    }

    private static function copyFile(string $from, string $to, bool $overwrite = false): void
    {
        $parent = dirname($to);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException('Could not create ' . $parent);
        }
        if (!$overwrite && is_file($to)) {
            return;
        }
        if (!copy($from, $to)) {
            throw new RuntimeException('Could not publish ' . $to);
        }
    }
}
