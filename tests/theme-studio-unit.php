<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Frontend\{AppearanceSettings, ThemePackageManager, ThemeRegistry, ThemeStudioController};

$assert = static function (bool $cond, string $label): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
};

// Create an isolated temp root with a minimal default theme
$tmpRoot = sys_get_temp_dir() . '/fonitas-theme-studio-' . bin2hex(random_bytes(6));
mkdir($tmpRoot . '/templates/themes/default', 0755, true);
file_put_contents($tmpRoot . '/templates/themes/default/theme.json', '{"name":"Default","category":"General","description":"Base"}');
file_put_contents($tmpRoot . '/templates/themes/default/layout.twig', '<!doctype html><html><body>{% block content %}{% endblock %}</body></html>');

$manager = new ThemePackageManager($tmpRoot);

// 1. Create custom theme by cloning default + adding custom CSS
$res = $manager->saveCustomTheme('acme-studio', 'Acme Studio', 'SaaS', 'Custom studio look', ':root { --fn-primary: #0f766e; }');
$assert($res['ok'] === true, 'Custom theme created');

$registry = new ThemeRegistry($tmpRoot);
$assert($registry->hasTemplate('acme-studio'), 'ThemeRegistry discovers custom theme');
$assert(($registry->templates()['acme-studio']['has_custom_css'] ?? false) === true, 'Custom CSS detected');

$view = (new AppearanceSettings('acme-studio', 'ocean', 'modern-sans', 'Acme', ''))->forView($registry);
$assert($view['custom_css_url'] === '/media/theme/acme-studio.css', 'custom_css_url exposed');

// 2. Reject invalid CSS, PHP tags in layout, missing content block, and overwriting default
$assert($manager->saveCustomTheme('default', 'Hack', 'X', '', '')['ok'] === false, 'Cannot overwrite default theme');
$assert($manager->saveCustomTheme('bad-css', 'Bad', 'X', '', '@import url("https://evil.test/x.css");')['ok'] === false, '@import rejected in CSS');
$assert($manager->saveCustomTheme('bad-css2', 'Bad', 'X', '', 'body { background: url(javascript:alert(1)); }')['ok'] === false, 'javascript: rejected in CSS');
$assert($manager->saveCustomTheme('bad-twig', 'Bad', 'X', '', '', '<html><body><?php echo 1; ?>{% block content %}{% endblock %}</body></html>')['ok'] === false, 'PHP tag rejected in layout');
$assert($manager->saveCustomTheme('no-block', 'Bad', 'X', '', '', '<html><body>No content block</body></html>')['ok'] === false, 'Layout without block content rejected');

// 3. Export ZIP & re-install into a new slug (if ZipArchive is available)
if (class_exists(ZipArchive::class)) {
    $zipBytes = $manager->exportZip('acme-studio');
    $assert(is_string($zipBytes) && strlen($zipBytes) > 50, 'Theme exported to ZIP');

    $zipPath = $tmpRoot . '/export.zip';
    file_put_contents($zipPath, $zipBytes);

    $installOk = $manager->installZip($zipPath, 'acme-reinstalled');
    $assert($installOk['ok'] === true, 'Valid exported ZIP installs into new slug');
    $assert((new ThemeRegistry($tmpRoot))->hasTemplate('acme-reinstalled'), 'Reinstalled theme discovered');

    // Malicious ZIP containing PHP file must be rejected
    $evilZip = $tmpRoot . '/evil.zip';
    $z = new ZipArchive();
    $z->open($evilZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('layout.twig', '{% block content %}{% endblock %}');
    $z->addFromString('shell.php', '<?php system("id");');
    $z->close();
    $assert($manager->installZip($evilZip, 'evil-theme')['error'] === 'disallowed_file', 'PHP file inside ZIP rejected');

    // Traversal ZIP entry must be rejected
    $travZip = $tmpRoot . '/trav.zip';
    $z2 = new ZipArchive();
    $z2->open($travZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z2->addFromString('../escape.twig', '{% block content %}{% endblock %}');
    $z2->close();
    $assert($manager->installZip($travZip, 'trav-theme')['error'] === 'unsafe_zip_entry', 'Traversal ZIP entry rejected');

    $assert($manager->deleteTheme('acme-reinstalled') === true, 'Reinstalled theme deleted');
}

// 4. Delete custom theme & protect default
$assert($manager->deleteTheme('default') === false, 'Cannot delete default theme');
$assert($manager->deleteTheme('acme-studio') === true, 'Custom theme deleted');

// 5. Controller routes & POST allowlist
$assert(ThemeStudioController::route('/media/theme/acme-studio.css') === ['en', 'theme_css', 'acme-studio'], 'CSS route');
$assert(ThemeStudioController::route('/en/admin/themes') === ['en', 'admin_list', null], 'EN admin themes');
$assert(ThemeStudioController::route('/de/admin/themes/install') === ['de', 'admin_install', null], 'DE install route');
$assert(ThemeStudioController::route('/en/admin/themes/save') === ['en', 'admin_save', null], 'EN save route');
$assert(ThemeStudioController::route('/de/admin/themes/activate') === ['de', 'admin_activate', null], 'DE activate route');
$assert(ThemeStudioController::route('/en/admin/themes/delete') === ['en', 'admin_delete', null], 'EN delete route');
$assert(ThemeStudioController::route('/en/admin/themes/export/default') === ['en', 'admin_export', 'default'], 'Export ZIP route');
$assert(ThemeStudioController::allowsPost('/en/admin/themes/install') === true, 'POST allowed on install');
$assert(ThemeStudioController::allowsPost('/en/admin/themes/export/default') === false, 'POST denied on export');
$assert(ThemeStudioController::allowsPost('/media/theme/default.css') === false, 'POST denied on CSS');

// Cleanup temp directory
foreach (glob($tmpRoot . '/templates/themes/default/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmpRoot . '/templates/themes/default');
@rmdir($tmpRoot . '/templates/themes');
@rmdir($tmpRoot . '/templates');
@unlink($tmpRoot . '/export.zip');
@unlink($tmpRoot . '/evil.zip');
@unlink($tmpRoot . '/trav.zip');
@rmdir($tmpRoot);

echo "Theme studio & ZIP installer unit tests passed.\n";
