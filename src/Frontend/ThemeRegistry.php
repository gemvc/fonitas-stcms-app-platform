<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

/**
 * Discovers installed frontend templates and defines the built-in
 * 10 color palettes and 10 GDPR-safe font palettes.
 *
 * Strict allowlist only: user input never selects arbitrary Twig paths.
 */
final class ThemeRegistry
{
    private const MAX_TEMPLATES = 64;

    /** @var array<string, array{slug:string,name:string,category:string,description:string,layout:string}> */
    private readonly array $templates;

    public const COLOR_PALETTES = [
        'ocean'    => ['en' => 'Ocean Blue',     'de' => 'Ozeanblau',       'mode' => 'light', 'swatches' => ['#f5f8fa', '#14526b', '#167b9b']],
        'emerald'  => ['en' => 'Emerald Fresh',  'de' => 'Smaragdgrün',     'mode' => 'light', 'swatches' => ['#f3faf7', '#0f6b4f', '#10b981']],
        'slate'    => ['en' => 'Nordic Slate',   'de' => 'Nordisch Schiefer','mode' => 'light', 'swatches' => ['#f8fafc', '#1e293b', '#475569']],
        'sunset'   => ['en' => 'Warm Sunset',    'de' => 'Sonnenuntergang', 'mode' => 'light', 'swatches' => ['#fff8f5', '#c2410c', '#ea580c']],
        'royal'    => ['en' => 'Royal Indigo',   'de' => 'Königsindigo',    'mode' => 'light', 'swatches' => ['#f5f6ff', '#3730a3', '#4f46e5']],
        'rose'     => ['en' => 'Rose Studio',    'de' => 'Rosé Studio',     'mode' => 'light', 'swatches' => ['#fff5f7', '#9f1239', '#e11d48']],
        'amber'    => ['en' => 'Amber Craft',    'de' => 'Bernstein',       'mode' => 'light', 'swatches' => ['#fffbeb', '#92400e', '#d97706']],
        'forest'   => ['en' => 'Deep Forest',    'de' => 'Tiefwald',        'mode' => 'light', 'swatches' => ['#f4f8f4', '#1b4332', '#2d6a4f']],
        'midnight' => ['en' => 'Midnight Pro',   'de' => 'Mitternacht Pro', 'mode' => 'dark',  'swatches' => ['#0b1220', '#111b2e', '#38bdf8']],
        'obsidian' => ['en' => 'Obsidian Mono',  'de' => 'Obsidian Mono',   'mode' => 'dark',  'swatches' => ['#0e0f12', '#181a20', '#a78bfa']],
    ];

    public const FONT_PALETTES = [
        'modern-sans'     => ['en' => 'Modern Sans',     'de' => 'Modern Sans',       'sample' => 'System UI · Clean & neutral'],
        'geometric'       => ['en' => 'Geometric',       'de' => 'Geometrisch',       'sample' => 'Avenir / Century · Crisp tech'],
        'editorial-serif' => ['en' => 'Editorial Serif', 'de' => 'Editorial Serif',   'sample' => 'Georgia / Charter · Classic'],
        'tech-mono'       => ['en' => 'Tech Mono',       'de' => 'Tech Mono',         'sample' => 'Mono headings · Sans body'],
        'humanist'        => ['en' => 'Humanist',        'de' => 'Humanistisch',      'sample' => 'Optima / Candara · Warm'],
        'swiss'           => ['en' => 'Swiss Grid',      'de' => 'Schweizer Raster',  'sample' => 'Helvetica Neue · Bold clarity'],
        'classic-book'    => ['en' => 'Classic Book',    'de' => 'Klassisches Buch',  'sample' => 'Palatino / Garamond · Literary'],
        'studio-contrast' => ['en' => 'Studio Contrast', 'de' => 'Studio Kontrast',   'sample' => 'Serif headings · Sans body'],
        'minimal-clean'   => ['en' => 'Minimal Clean',   'de' => 'Minimalistisch',    'sample' => 'SF Pro / Roboto · Ultra light'],
        'code-craft'      => ['en' => 'Code Craft',      'de' => 'Code Craft',        'sample' => 'Developer monospace accents'],
    ];

    public function __construct(string $root)
    {
        $themeRoots = [$root . '/templates/themes'];
        if (\Fonitas\Platform\Configuration\SitePaths::booted() && $root === \Fonitas\Platform\Configuration\SitePaths::siteRoot()) {
            $themeRoots = \Fonitas\Platform\Configuration\SitePaths::themeRoots();
        }
        $found = [];
        foreach ($themeRoots as $themesDir) {
            if (!is_dir($themesDir) || is_link($themesDir)) {
                continue;
            }
            $entries = scandir($themesDir);
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if (count($found) >= self::MAX_TEMPLATES) {
                    break;
                }
                if (!self::validSlug($entry) || isset($found[$entry])) {
                    continue;
                }
                $dir = $themesDir . '/' . $entry;
                $layout = $dir . '/layout.twig';
                if (is_link($dir) || !is_dir($dir) || is_link($layout) || !is_file($layout)) {
                    continue;
                }
                $meta = self::readMetadata($dir . '/theme.json', $entry);
                $cssFile = $dir . '/theme.css';
                $found[$entry] = [
                    'slug' => $entry,
                    'name' => $meta['name'],
                    'category' => $meta['category'],
                    'description' => $meta['description'],
                    'layout' => 'themes/' . $entry . '/layout.twig',
                    'has_custom_css' => is_file($cssFile) && !is_link($cssFile),
                ];
            }
        }
        if (!isset($found['default'])) {
            $found['default'] = [
                'slug' => 'default',
                'name' => 'Default Starter',
                'category' => 'General',
                'description' => 'Clean modular starter theme.',
                'layout' => 'themes/default/layout.twig',
                'has_custom_css' => false,
            ];
        }
        ksort($found, SORT_STRING);
        $this->templates = $found;
    }

    public static function validSlug(mixed $slug): bool
    {
        return is_string($slug) && strlen($slug) <= 64
            && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1;
    }

    /** @return array{name:string,category:string,description:string} */
    private static function readMetadata(string $path, string $slug): array
    {
        $fallback = [
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'category' => 'General',
            'description' => '',
        ];
        if (!is_file($path) || is_link($path) || filesize($path) > 4096) {
            return $fallback;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            return $fallback;
        }
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $fallback;
        }
        if (!is_array($data)) {
            return $fallback;
        }
        $clean = static fn (mixed $v, int $max, string $default): string =>
            is_string($v) && trim($v) !== '' && strlen($v) <= $max && !preg_match('/[\x00-\x1f\x7f]/', $v)
                ? trim($v) : $default;
        return [
            'name' => $clean($data['name'] ?? null, 80, $fallback['name']),
            'category' => $clean($data['category'] ?? null, 40, $fallback['category']),
            'description' => $clean($data['description'] ?? null, 200, $fallback['description']),
        ];
    }

    /** @return array<string, array{slug:string,name:string,category:string,description:string,layout:string}> */
    public function templates(): array
    {
        return $this->templates;
    }

    public function hasTemplate(mixed $slug): bool
    {
        return is_string($slug) && isset($this->templates[$slug]);
    }

    public function hasColorPalette(mixed $slug): bool
    {
        return is_string($slug) && isset(self::COLOR_PALETTES[$slug]);
    }

    public function hasFontPalette(mixed $slug): bool
    {
        return is_string($slug) && isset(self::FONT_PALETTES[$slug]);
    }

    public function layoutFor(string $slug): string
    {
        return ($this->templates[$slug] ?? $this->templates['default'])['layout'];
    }
}
