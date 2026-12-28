<?php

declare(strict_types=1);

namespace Fonitas\Platform\Website;

final class AssetManifest
{
    public static function isReady(string $root): bool
    {
        $build = \Fonitas\Platform\Configuration\SitePaths::booted()
            ? \Fonitas\Platform\Configuration\SitePaths::assetsBuildDir()
            : $root . '/public/assets/build';
        $path = $build . '/.vite/manifest.json';
        if (!is_readable($path)) {
            return false;
        }
        $manifest = json_decode((string) file_get_contents($path), true);
        $entry = $manifest['assets/js/app.jsx'] ?? null;
        if (!is_array($entry) || !is_string($entry['file'] ?? null)
            || !is_array($entry['css'] ?? null) || $entry['css'] === []) {
            return false;
        }
        foreach ([$entry['file'], ...$entry['css']] as $file) {
            if (!is_string($file) || !preg_match('#^assets/[A-Za-z0-9_.-]+\.(?:js|css)$#D', $file)
                || !is_file($build . '/' . $file)) {
                return false;
            }
        }
        return true;
    }
}
