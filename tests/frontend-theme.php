<?php

declare(strict_types=1);

use Fonitas\Platform\Frontend\{AppearanceController, AppearanceSettings, ThemeRegistry};

spl_autoload_register(static function (string $class): void {
    $prefix = 'Fonitas\\Platform\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

function check(bool $cond, string $label): void
{
    if (!$cond) {
        throw new RuntimeException('Frontend theme assertion failed: ' . $label);
    }
    echo "PASS: {$label}\n";
}

// 1. Verify exact 10 color palettes and 10 font palettes.
check(count(ThemeRegistry::COLOR_PALETTES) === 10, 'exactly 10 color palettes defined');
check(count(ThemeRegistry::FONT_PALETTES) === 10, 'exactly 10 font palettes defined');

// 2. Verify real repository registry discovers default theme with metadata.
$realRegistry = new ThemeRegistry(dirname(__DIR__));
check($realRegistry->hasTemplate('default'), 'real repo has default template');
check($realRegistry->layoutFor('default') === 'themes/default/layout.twig', 'default layout path');
check($realRegistry->layoutFor('../etc/passwd') === 'themes/default/layout.twig', 'unknown/traversal slug falls back to default');

// 3. Verify synthetic themes directory discovery & security checks.
$tmp = sys_get_temp_dir() . '/fonitas-theme-' . bin2hex(random_bytes(8));
mkdir($tmp . '/templates/themes/default', 0700, true);
mkdir($tmp . '/templates/themes/saas-pro', 0700, true);
mkdir($tmp . '/templates/themes/InvalidUpper', 0700, true);
mkdir($tmp . '/templates/themes/no-layout', 0700, true);
file_put_contents($tmp . '/templates/themes/default/layout.twig', 'default');
file_put_contents($tmp . '/templates/themes/saas-pro/layout.twig', 'saas');
file_put_contents($tmp . '/templates/themes/saas-pro/theme.json', json_encode(['name' => 'SaaS Pro', 'category' => 'SaaS', 'description' => 'Modern SaaS layout']));
file_put_contents($tmp . '/templates/themes/InvalidUpper/layout.twig', 'bad');
symlink($tmp . '/templates/themes/default', $tmp . '/templates/themes/linked-theme');

try {
    $reg = new ThemeRegistry($tmp);
    check($reg->hasTemplate('default'), 'discovers default');
    check($reg->hasTemplate('saas-pro'), 'discovers valid custom theme');
    check($reg->templates()['saas-pro']['name'] === 'SaaS Pro', 'reads theme.json name');
    check(!$reg->hasTemplate('InvalidUpper'), 'rejects uppercase slug');
    check(!$reg->hasTemplate('no-layout'), 'rejects theme without layout.twig');
    check(!$reg->hasTemplate('linked-theme'), 'rejects symlinked theme directory');
    check($reg->hasColorPalette('midnight') && !$reg->hasColorPalette('unknown'), 'validates color palette allowlist');
    check($reg->hasFontPalette('tech-mono') && !$reg->hasFontPalette('comic-sans'), 'validates font palette allowlist');

    // 4. Verify AppearanceSettings validation and safe ViewModel fallback.
    $defaults = AppearanceSettings::defaults()->forView($reg);
    check($defaults['template'] === 'default' && $defaults['color_palette'] === 'ocean' && $defaults['font_palette'] === 'modern-sans', 'default ViewModel values');

    $tampered = (new AppearanceSettings('../evil', 'bad-color', 'bad-font', '', ''))->forView($reg);
    check($tampered['template'] === 'default' && $tampered['layout'] === 'themes/default/layout.twig', 'tampered template falls back safely');
    check($tampered['color_palette'] === 'ocean' && $tampered['font_palette'] === 'modern-sans', 'tampered palettes fall back safely');
    check($tampered['brand_name'] === AppearanceSettings::DEFAULT_BRAND_NAME, 'empty brand falls back safely');

    check(AppearanceSettings::validText('  Acme Studio  ', 1, 120) === 'Acme Studio', 'validText trims clean brand');
    check(AppearanceSettings::validText("Bad\nBrand", 1, 120) === null, 'validText rejects control chars');
    check(AppearanceSettings::validText('', 1, 120) === null, 'validText enforces min length');
    check(AppearanceSettings::validText('', 0, 255) === '', 'validText allows empty optional tagline');

    // 5. Verify AppearanceController routing.
    check(AppearanceController::route('/en/account/owner/appearance') === 'en', 'routes /en/account/owner/appearance');
    check(AppearanceController::route('/de/account/owner/appearance') === 'de', 'routes /de/account/owner/appearance');
    check(AppearanceController::allowsPost('/en/account/owner/appearance') === true, 'allows POST on appearance route');
    check(AppearanceController::route('/fr/account/owner/appearance') === null, 'rejects unsupported language');
    check(AppearanceController::route('/en/account/owner/other') === null, 'rejects unknown owner subroute');
} finally {
    foreach ([
        $tmp . '/templates/themes/linked-theme',
        $tmp . '/templates/themes/default/layout.twig',
        $tmp . '/templates/themes/saas-pro/layout.twig',
        $tmp . '/templates/themes/saas-pro/theme.json',
        $tmp . '/templates/themes/InvalidUpper/layout.twig',
        $tmp . '/templates/themes/default',
        $tmp . '/templates/themes/saas-pro',
        $tmp . '/templates/themes/InvalidUpper',
        $tmp . '/templates/themes/no-layout',
        $tmp . '/templates/themes',
        $tmp . '/templates',
        $tmp,
    ] as $p) {
        if (is_link($p) || is_file($p)) {
            @unlink($p);
        } elseif (is_dir($p)) {
            @rmdir($p);
        }
    }
}
echo "All frontend theme unit tests passed.\n";
