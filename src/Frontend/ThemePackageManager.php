<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

use ZipArchive;

/**
 * Safe host-side Theme Package Installer, Custom Theme Builder, and ZIP Exporter.
 *
 * Security invariants:
 * - Never executes or extracts PHP files.
 * - Strict allowlist of files inside a theme directory: theme.json, layout.twig, theme.css.
 * - Never overwrites or deletes the built-in 'default' theme.
 * - Rejects symlinks, path traversal, oversized archives, and layouts missing {% block content %}.
 */
final class ThemePackageManager
{
    private const ALLOWED_FILES = ['theme.json', 'layout.twig', 'theme.css'];
    private const MAX_ZIP_BYTES = 524288;      // 512 KB compressed
    private const MAX_TOTAL_BYTES = 262144;    // 256 KB uncompressed
    private const MAX_CSS_BYTES = 65536;       // 64 KB custom CSS
    private const MAX_LAYOUT_BYTES = 131072;   // 128 KB layout.twig

    public function __construct(private readonly string $root)
    {
    }

    /**
     * Install a theme from an uploaded ZIP archive into templates/themes/{slug}/.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function installZip(string $zipPath, string $slug): array
    {
        if (!ThemeRegistry::validSlug($slug) || $slug === 'default') {
            return ['ok' => false, 'error' => 'invalid_slug'];
        }
        if (!class_exists(ZipArchive::class)) {
            return ['ok' => false, 'error' => 'zip_unavailable'];
        }
        if (!is_file($zipPath) || filesize($zipPath) === false || filesize($zipPath) > self::MAX_ZIP_BYTES) {
            return ['ok' => false, 'error' => 'invalid_zip'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['ok' => false, 'error' => 'invalid_zip'];
        }

        try {
            if ($zip->numFiles < 1 || $zip->numFiles > 20) {
                return ['ok' => false, 'error' => 'invalid_zip'];
            }

            $extracted = [];
            $totalBytes = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    return ['ok' => false, 'error' => 'invalid_zip'];
                }
                $rawName = (string) ($stat['name'] ?? '');
                if ($rawName === '' || str_ends_with($rawName, '/')) {
                    continue;
                }
                if (str_contains($rawName, '..') || str_contains($rawName, '\\') || str_starts_with($rawName, '/')) {
                    return ['ok' => false, 'error' => 'unsafe_zip_entry'];
                }
                // Allow either flat files (layout.twig) or a single top-level folder (my-theme/layout.twig).
                $parts = explode('/', $rawName);
                if (count($parts) > 2) {
                    return ['ok' => false, 'error' => 'unsafe_zip_entry'];
                }
                $base = end($parts);
                if (!is_string($base) || !in_array($base, self::ALLOWED_FILES, true)) {
                    return ['ok' => false, 'error' => 'disallowed_file'];
                }
                if (isset($extracted[$base])) {
                    return ['ok' => false, 'error' => 'duplicate_file'];
                }
                $bytes = $zip->getFromIndex($i);
                if (!is_string($bytes)) {
                    return ['ok' => false, 'error' => 'invalid_zip'];
                }
                $totalBytes += strlen($bytes);
                if ($totalBytes > self::MAX_TOTAL_BYTES) {
                    return ['ok' => false, 'error' => 'zip_too_large'];
                }
                $extracted[$base] = $bytes;
            }
        } finally {
            $zip->close();
        }

        if (!isset($extracted['layout.twig']) || !self::validLayout($extracted['layout.twig'])) {
            return ['ok' => false, 'error' => 'invalid_layout'];
        }
        $css = $extracted['theme.css'] ?? '';
        if ($css !== '' && !self::validCss($css)) {
            return ['ok' => false, 'error' => 'invalid_css'];
        }
        $meta = self::parseThemeJson($extracted['theme.json'] ?? null, $slug);
        if ($meta === null) {
            return ['ok' => false, 'error' => 'invalid_manifest'];
        }

        return $this->writeTheme($slug, $meta, $extracted['layout.twig'], $css);
    }

    /**
     * Create or update a custom theme from the Theme Studio builder.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function saveCustomTheme(
        string $slug,
        string $name,
        string $category,
        string $description,
        string $customCss,
        ?string $layoutTwig = null,
    ): array {
        if (!ThemeRegistry::validSlug($slug) || $slug === 'default') {
            return ['ok' => false, 'error' => 'invalid_slug'];
        }
        $cleanName = AppearanceSettings::validText($name, 1, 80);
        $cleanCat = AppearanceSettings::validText($category, 1, 40) ?? 'Custom';
        $cleanDesc = AppearanceSettings::validText($description, 0, 200) ?? '';
        if ($cleanName === null) {
            return ['ok' => false, 'error' => 'invalid_manifest'];
        }

        $css = trim(str_replace(["\r\n", "\r"], "\n", $customCss));
        if ($css !== '' && !self::validCss($css)) {
            return ['ok' => false, 'error' => 'invalid_css'];
        }

        $layout = $layoutTwig !== null && trim($layoutTwig) !== ''
            ? str_replace(["\r\n", "\r"], "\n", $layoutTwig)
            : $this->readDefaultLayout();
        if ($layout === null || !self::validLayout($layout)) {
            return ['ok' => false, 'error' => 'invalid_layout'];
        }

        return $this->writeTheme($slug, [
            'name' => $cleanName,
            'category' => $cleanCat,
            'description' => $cleanDesc,
        ], $layout, $css);
    }

    /** Read an installed theme's editable files for the Theme Studio. */
    /** @return array{slug: string, name: string, category: string, description: string, layout: string, css: string}|null */
    public function readForEditor(string $slug): ?array
    {
        if (!ThemeRegistry::validSlug($slug)) {
            return null;
        }
        $dir = $this->themeDir($slug);
        $layoutPath = $dir . '/layout.twig';
        if (is_link($dir) || !is_dir($dir) || is_link($layoutPath) || !is_file($layoutPath)) {
            return null;
        }
        $layout = file_get_contents($layoutPath);
        if (!is_string($layout)) {
            return null;
        }
        $cssPath = $dir . '/theme.css';
        $css = (is_file($cssPath) && !is_link($cssPath)) ? (string) file_get_contents($cssPath) : '';
        $registry = new ThemeRegistry($this->root);
        $meta = $registry->templates()[$slug] ?? [
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'category' => 'Custom',
            'description' => '',
        ];
        return [
            'slug' => $slug,
            'name' => $meta['name'],
            'category' => $meta['category'],
            'description' => $meta['description'],
            'layout' => $layout,
            'css' => $css,
        ];
    }

    /** Export an installed theme as a downloadable ZIP binary string. */
    public function exportZip(string $slug): ?string
    {
        if (!ThemeRegistry::validSlug($slug) || !class_exists(ZipArchive::class)) {
            return null;
        }
        $dir = $this->themeDir($slug);
        if (is_link($dir) || !is_dir($dir) || !is_file($dir . '/layout.twig')) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'fn-theme-');
        if (!is_string($tmp)) {
            return null;
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            return null;
        }
        foreach (self::ALLOWED_FILES as $file) {
            $path = $dir . '/' . $file;
            if (is_file($path) && !is_link($path)) {
                $zip->addFile($path, $slug . '/' . $file);
            }
        }
        $zip->close();
        $bytes = file_get_contents($tmp);
        @unlink($tmp);
        return is_string($bytes) ? $bytes : null;
    }

    public function deleteTheme(string $slug): bool
    {
        if (!ThemeRegistry::validSlug($slug) || $slug === 'default') {
            return false;
        }
        $dir = $this->themeDir($slug);
        if (is_link($dir) || !is_dir($dir)) {
            return false;
        }
        foreach (self::ALLOWED_FILES as $file) {
            $path = $dir . '/' . $file;
            if (is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }
        return @rmdir($dir);
    }

    public static function validLayout(string $layout): bool
    {
        if ($layout === '' || strlen($layout) > self::MAX_LAYOUT_BYTES || !mb_check_encoding($layout, 'UTF-8')) {
            return false;
        }
        // Must expose the main content block and never embed PHP tags.
        if (preg_match('/<\?(?:php|=)/i', $layout) === 1) {
            return false;
        }
        return preg_match('/\{%\s*block\s+content\s*%\}/', $layout) === 1;
    }

    public static function validCss(string $css): bool
    {
        if (strlen($css) > self::MAX_CSS_BYTES || !mb_check_encoding($css, 'UTF-8')) {
            return false;
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $css) === 1) {
            return false;
        }
        // Reject external @import, javascript: URLs, CSS expressions, and HTML tag breakouts.
        if (preg_match('/@import\b|javascript:|expression\s*\(|<\/style>/i', $css) === 1) {
            return false;
        }
        return true;
    }

    /** @return array{name: string, category: string, description: string}|null */
    private static function parseThemeJson(?string $raw, string $slug): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return [
                'name' => ucwords(str_replace('-', ' ', $slug)),
                'category' => 'Custom',
                'description' => '',
            ];
        }
        if (strlen($raw) > 4096) {
            return null;
        }
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        $name = AppearanceSettings::validText($data['name'] ?? ucwords(str_replace('-', ' ', $slug)), 1, 80);
        $category = AppearanceSettings::validText($data['category'] ?? 'Custom', 1, 40);
        $description = AppearanceSettings::validText($data['description'] ?? '', 0, 200);
        if ($name === null || $category === null || $description === null) {
            return null;
        }
        return ['name' => $name, 'category' => $category, 'description' => $description];
    }

    /** @param array{name: string, category: string, description: string} $meta
     *  @return array{ok: bool, error: ?string}
     */
    private function writeTheme(string $slug, array $meta, string $layout, string $css): array
    {
        $themesDir = $this->root . '/templates/themes';
        if (!is_dir($themesDir) && !@mkdir($themesDir, 0755, true)) {
            return ['ok' => false, 'error' => 'write_failed'];
        }
        $dir = $this->themeDir($slug);
        if (is_link($dir)) {
            return ['ok' => false, 'error' => 'write_failed'];
        }
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['ok' => false, 'error' => 'write_failed'];
        }

        $json = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($dir . '/theme.json', $json, LOCK_EX) === false
            || file_put_contents($dir . '/layout.twig', $layout, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'write_failed'];
        }
        $cssPath = $dir . '/theme.css';
        if ($css !== '') {
            if (file_put_contents($cssPath, $css . "\n", LOCK_EX) === false) {
                return ['ok' => false, 'error' => 'write_failed'];
            }
        } elseif (is_file($cssPath) && !is_link($cssPath)) {
            @unlink($cssPath);
        }
        return ['ok' => true, 'error' => null];
    }

    private function readDefaultLayout(): ?string
    {
        $path = $this->root . '/templates/themes/default/layout.twig';
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        return is_string($raw) ? $raw : null;
    }

    private function themeDir(string $slug): string
    {
        return $this->root . '/templates/themes/' . $slug;
    }
}
