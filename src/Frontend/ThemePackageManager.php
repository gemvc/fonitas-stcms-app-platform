<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

use Twig\Environment as TwigEnvironment;
use Twig\Error\Error as TwigError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFunction;
use ZipArchive;

/**
 * Safe host-side Theme Package Installer, Custom Theme Builder, and ZIP Exporter.
 *
 * Security invariants:
 * - Never executes or extracts PHP files.
 * - Strict allowlist of files inside a theme directory: theme.json, layout.twig, theme.css.
 * - Never overwrites or deletes the built-in 'default' theme.
 * - Rejects symlinks, path traversal, ZIP bombs (pre-decompression & bounded stream read),
 *   unsandboxed Twig constructs, inline scripts/handlers, syntax errors, and external CSS URLs.
 */
final class ThemePackageManager
{
    private const ALLOWED_FILES = ['theme.json', 'layout.twig', 'theme.css'];
    private const MAX_ZIP_BYTES = 524288;      // 512 KB compressed
    private const MAX_TOTAL_BYTES = 262144;    // 256 KB uncompressed
    private const MAX_CSS_BYTES = 65536;       // 64 KB custom CSS
    private const MAX_LAYOUT_BYTES = 131072;   // 128 KB layout.twig

    private const SANDBOX_TAGS = ['block', 'if', 'for', 'set', 'with'];
    private const SANDBOX_FILTERS = [
        'e', 'escape', 'default', 'lower', 'upper', 'trim', 'length',
        'replace', 'slice', 'date', 'url_encode', 'capitalize', 'title',
        'nl2br', 'join', 'first', 'last', 'keys',
    ];
    private const SANDBOX_FUNCTIONS = ['vite_assets'];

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
            $declaredTotal = 0;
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

                // Pre-decompression size check (rejects declared ZIP bombs before reading).
                $declaredSize = (int) ($stat['size'] ?? -1);
                if ($declaredSize < 0 || $declaredSize > self::MAX_TOTAL_BYTES) {
                    return ['ok' => false, 'error' => 'zip_too_large'];
                }
                $declaredTotal += $declaredSize;
                if ($declaredTotal > self::MAX_TOTAL_BYTES) {
                    return ['ok' => false, 'error' => 'zip_too_large'];
                }

                // Bounded stream read (defends against forged ZIP headers claiming small sizes).
                $remaining = self::MAX_TOTAL_BYTES - $totalBytes;
                $bytes = self::readBoundedEntry($zip, $rawName, $remaining);
                if ($bytes === false) {
                    return ['ok' => false, 'error' => 'invalid_zip'];
                }
                if ($bytes === null) {
                    return ['ok' => false, 'error' => 'zip_too_large'];
                }
                $totalBytes += strlen($bytes);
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

    /** Verify an already-installed theme passes layout and CSS security checks before activation. */
    public function validateInstalledTheme(string $slug): bool
    {
        if (!ThemeRegistry::validSlug($slug)) {
            return false;
        }
        if ($slug === 'default') {
            return true;
        }
        $dir = $this->themeDir($slug);
        $layoutPath = $dir . '/layout.twig';
        if (is_link($dir) || !is_dir($dir) || is_link($layoutPath) || !is_file($layoutPath)) {
            return false;
        }
        $layout = file_get_contents($layoutPath);
        if (!is_string($layout) || !self::validLayout($layout)) {
            return false;
        }
        $cssPath = $dir . '/theme.css';
        if (is_file($cssPath)) {
            if (is_link($cssPath)) {
                return false;
            }
            $css = file_get_contents($cssPath);
            if (!is_string($css) || ($css !== '' && !self::validCss($css))) {
                return false;
            }
        }
        return true;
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

    /**
     * Validate a candidate layout.twig for XSS vectors, Twig sandbox policy compliance,
     * and syntax/runtime validity via STCMS's Twig engine before persistence or activation.
     */
    public static function validLayout(string $layout): bool
    {
        if ($layout === '' || strlen($layout) > self::MAX_LAYOUT_BYTES || !mb_check_encoding($layout, 'UTF-8')) {
            return false;
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $layout) === 1) {
            return false;
        }
        // Reject PHP tags, raw script/embed/iframe/object tags, inline JS event handlers, and dangerous URI schemes.
        if (preg_match('/<\?(?:php|=)|<\s*\/?\s*(?:script|iframe|object|embed|applet)\b|\bon[a-z]{2,}\s*=|(?:javascript|vbscript)\s*:|data\s*:\s*text\/html|http-equiv\s*=\s*["\']?\s*refresh/i', $layout) === 1) {
            return false;
        }
        // Must expose the main content block.
        if (preg_match('/\{%\s*block\s+content\s*%\}/', $layout) !== 1) {
            return false;
        }
        // Reject Twig introspection globals and raw/unescaped output filters.
        if (preg_match('/\b(?:_self|_context|_charset)\b|\|\s*raw\b/i', $layout) === 1) {
            return false;
        }

        // Compile and dry-render inside an isolated Twig Sandbox to enforce strict tag/filter/function allowlist
        // and prevent syntax or runtime errors from ever being saved or activating a broken theme.
        try {
            $twig = new TwigEnvironment(new ArrayLoader(['layout.twig' => $layout]), [
                'cache' => false,
                'debug' => false,
                'strict_variables' => false,
            ]);
            $policy = new SecurityPolicy(
                self::SANDBOX_TAGS,
                self::SANDBOX_FILTERS,
                [],
                [],
                self::SANDBOX_FUNCTIONS,
            );
            $twig->addExtension(new SandboxExtension($policy, true));
            $twig->addFunction(new TwigFunction('vite_assets', static fn (): string => '', ['is_safe' => ['html']]));

            $twig->render('layout.twig', [
                'lang' => 'en',
                'path' => '/en/',
                'theme' => [
                    'template' => 'preview',
                    'layout' => 'themes/default/layout.twig',
                    'color_palette' => 'ocean',
                    'font_palette' => 'modern-sans',
                    'brand_name' => 'Preview Brand',
                    'tagline' => 'Preview Tagline',
                    'custom_css_url' => '/media/theme/preview.css',
                ],
                'site' => [
                    'brand_name' => 'Preview Brand',
                    'theme' => 'ocean',
                    'support_email' => 'support@example.test',
                    'logo_url' => '/media/brand/logo',
                    'footer_text' => 'Preview footer',
                    'footer_pages' => [
                        ['slug' => 'privacy', 'title' => 'Privacy'],
                    ],
                ],
            ]);
        } catch (TwigError|\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Validate custom CSS: blocks external URLs (GDPR zero-external-asset guarantee),
     * CSS escape obfuscation, @import/@charset, script/expression vectors, and tag breakouts.
     */
    public static function validCss(string $css): bool
    {
        if (strlen($css) > self::MAX_CSS_BYTES || !mb_check_encoding($css, 'UTF-8')) {
            return false;
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $css) === 1) {
            return false;
        }
        // Strip CSS comments before inspecting directives so /* */ cannot split keywords.
        $normalized = preg_replace('#/\*.*?\*/#s', '', $css);
        if (!is_string($normalized)) {
            return false;
        }
        // Reject backslash escapes (prevents @\69mport, j\61vascript:, \75rl(...) bypasses).
        if (str_contains($normalized, '\\')) {
            return false;
        }
        if (preg_match('/@(?:import|charset)\b|javascript\s*:|vbscript\s*:|expression\s*\(|behavior\s*:|-moz-binding\s*:|<\s*\/?\s*(?:style|script)/i', $normalized) === 1) {
            return false;
        }
        // Enforce local-only url(...) references: only /assets/... or /media/... relative paths are permitted.
        if (preg_match_all('/url\s*\(([^)]*)\)/i', $normalized, $matches) > 0) {
            foreach ($matches[1] as $rawTarget) {
                $target = trim($rawTarget, " \t\n\r\0\x0B\"'");
                if (!preg_match('#^/(?:assets|media)/[A-Za-z0-9_./-]+$#D', $target) || str_contains($target, '..')) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Read a ZIP entry via stream with a strict byte ceiling.
     *
     * @return string|null|false String on success, null if entry exceeds $maxBytes, false on I/O failure.
     */
    private static function readBoundedEntry(ZipArchive $zip, string $entryName, int $maxBytes): string|null|false
    {
        $stream = $zip->getStream($entryName);
        if (!is_resource($stream)) {
            return false;
        }
        try {
            $buffer = '';
            $limit = $maxBytes + 1;
            while (!feof($stream)) {
                $chunk = fread($stream, min(8192, $limit - strlen($buffer)));
                if ($chunk === false) {
                    return false;
                }
                if ($chunk === '') {
                    break;
                }
                $buffer .= $chunk;
                if (strlen($buffer) > $maxBytes) {
                    return null;
                }
            }
            return $buffer;
        } finally {
            fclose($stream);
        }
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
        $path = \Fonitas\Platform\Configuration\SitePaths::booted()
            ? (\Fonitas\Platform\Configuration\SitePaths::resolve('templates/themes/default/layout.twig') ?? '')
            : $this->root . '/templates/themes/default/layout.twig';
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
