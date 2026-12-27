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
$assert($manager->saveCustomTheme('bad-css3', 'Bad', 'X', '', 'body { background: url(https://tracker.evil/p.png); }')['ok'] === false, 'External https:// url() rejected in CSS');
$assert($manager->saveCustomTheme('bad-css4', 'Bad', 'X', '', 'body { background: url(//tracker.evil/p.png); }')['ok'] === false, 'Protocol-relative // url() rejected in CSS');
$assert($manager->saveCustomTheme('bad-css5', 'Bad', 'X', '', 'body { background: url(data:image/svg+xml;base64,PHN2Zz4=); }')['ok'] === false, 'data: url() rejected in CSS');
$assert($manager->saveCustomTheme('bad-css6', 'Bad', 'X', '', '@\\69mport "https://evil.test/x.css";')['ok'] === false, 'CSS backslash escape obfuscation rejected');
$assert($manager->saveCustomTheme('bad-css7', 'Bad', 'X', '', 'body { width: ex/*split*/pression(alert(1)); }')['ok'] === false, 'Comment-split expression() rejected in CSS');
$assert($manager->saveCustomTheme('bad-css8', 'Bad', 'X', '', 'body { background: url(/media/../.env); }')['ok'] === false, 'Path traversal url() rejected in CSS');
$assert(ThemePackageManager::validCss('body { background: url("/media/brand/logo"); }') === true, 'Local /media/ url() allowed in CSS');
$assert(ThemePackageManager::validCss('body { background: url(/assets/build/bg.webp); }') === true, 'Local /assets/ url() allowed in CSS');

// Real built-in default layout.twig must pass strict sandbox validation
$realDefaultLayout = file_get_contents(dirname(__DIR__) . '/templates/themes/default/layout.twig');
$assert(is_string($realDefaultLayout) && ThemePackageManager::validLayout($realDefaultLayout) === true, 'Built-in default layout.twig passes sandbox validation');

// Reject PHP tags, syntax errors, Twig sandbox violations, and HTML/JS XSS vectors
$assert($manager->saveCustomTheme('bad-twig', 'Bad', 'X', '', '', '<html><body><?php echo 1; ?>{% block content %}{% endblock %}</body></html>')['ok'] === false, 'PHP tag rejected in layout');
$assert($manager->saveCustomTheme('no-block', 'Bad', 'X', '', '', '<html><body>No content block</body></html>')['ok'] === false, 'Layout without block content rejected');
$assert($manager->saveCustomTheme('syntax-err', 'Bad', 'X', '', '', '<html><body>{% if lang == "en" %}unclosed{% block content %}{% endblock %}</body></html>')['ok'] === false, 'Twig syntax error rejected before save');
$assert($manager->saveCustomTheme('xss-script', 'Bad', 'X', '', '', '<html><body><script>alert(1)</script>{% block content %}{% endblock %}</body></html>')['ok'] === false, '<script> tag rejected in layout');
$assert($manager->saveCustomTheme('xss-handler', 'Bad', 'X', '', '', '<html><body onload="alert(1)">{% block content %}{% endblock %}</body></html>')['ok'] === false, 'Inline JS event handler rejected in layout');
$assert($manager->saveCustomTheme('xss-js-uri', 'Bad', 'X', '', '', '<html><body><a href="javascript:alert(1)">x</a>{% block content %}{% endblock %}</body></html>')['ok'] === false, 'javascript: URI rejected in layout');
$assert($manager->saveCustomTheme('xss-iframe', 'Bad', 'X', '', '', '<html><body><iframe src="/x"></iframe>{% block content %}{% endblock %}</body></html>')['ok'] === false, '<iframe> tag rejected in layout');
$assert($manager->saveCustomTheme('xss-raw', 'Bad', 'X', '', '', '<html><body>{{ site.brand_name|raw }}{% block content %}{% endblock %}</body></html>')['ok'] === false, '|raw filter rejected in layout');
$assert($manager->saveCustomTheme('twig-include', 'Bad', 'X', '', '', '<html><body>{% include "admin/panel.twig" %}{% block content %}{% endblock %}</body></html>')['ok'] === false, '{% include %} rejected by Twig sandbox');
$assert($manager->saveCustomTheme('twig-source', 'Bad', 'X', '', '', '<html><body>{{ source("/etc/passwd") }}{% block content %}{% endblock %}</body></html>')['ok'] === false, 'source() rejected by Twig sandbox');
$assert($manager->saveCustomTheme('twig-const', 'Bad', 'X', '', '', '<html><body>{{ constant("PHP_VERSION") }}{% block content %}{% endblock %}</body></html>')['ok'] === false, 'constant() rejected by Twig sandbox');
$assert($manager->saveCustomTheme('twig-filter-rce', 'Bad', 'X', '', '', '<html><body>{{ ["id"]|filter("system") }}{% block content %}{% endblock %}</body></html>')['ok'] === false, 'filter() callable RCE rejected by Twig sandbox');
$assert($manager->saveCustomTheme('twig-context', 'Bad', 'X', '', '', '<html><body>{{ _context|length }}{% block content %}{% endblock %}</body></html>')['ok'] === false, '_context introspection rejected');

// Pre-activation validation catches post-install tampering on disk
$assert($manager->validateInstalledTheme('acme-studio') === true, 'Valid installed theme passes validateInstalledTheme()');
file_put_contents($tmpRoot . '/templates/themes/acme-studio/layout.twig', '{% if broken %}{% block content %}{% endblock %}');
$assert($manager->validateInstalledTheme('acme-studio') === false, 'Corrupted installed theme fails validateInstalledTheme()');
// Restore valid layout for ZIP export test
$assert($manager->saveCustomTheme('acme-studio', 'Acme Studio', 'SaaS', 'Custom studio look', ':root { --fn-primary: #0f766e; }')['ok'] === true, 'Restored valid custom theme');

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

    // ZIP bomb (> 256 KB uncompressed from small compressed payload) must be rejected before full allocation
    $bombZip = $tmpRoot . '/bomb.zip';
    $z3 = new ZipArchive();
    $z3->open($bombZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z3->addFromString('layout.twig', '{% block content %}{% endblock %}' . str_repeat('A', 300000));
    $z3->close();
    $assert($manager->installZip($bombZip, 'bomb-theme')['error'] === 'zip_too_large', 'Oversized/ZIP-bomb archive rejected');

    $assert($manager->deleteTheme('acme-reinstalled') === true, 'Reinstalled theme deleted');
}

// 4. Verify dashboard templates use the dedicated dashboard layout, not a website theme.
$repoRoot = dirname(__DIR__);
$dashboardTemplates = [
    'templates/admin/panel.twig',
    'templates/apps/admin.twig',
    'templates/cms/admin.twig',
    'templates/contact/admin.twig',
    'templates/developer_bridge/admin.twig',
    'templates/developer_bridge/app_detail.twig',
    'templates/developer_bridge/app_new.twig',
    'templates/developer_bridge/central_marketing.twig',
    'templates/developer_bridge/central_support.twig',
    'templates/developer_bridge/finance.twig',
    'templates/frontend/themes.twig',
    'templates/gallery/admin.twig',
    'templates/help/admin.twig',
    'templates/marketing/admin.twig',
    'templates/owner/appearance.twig',
    'templates/support/admin.twig',
    'templates/support/staff.twig',
];
foreach ($dashboardTemplates as $tpl) {
    $src = file_get_contents($repoRoot . '/' . $tpl);
    $assert(is_string($src) && str_contains($src, "{% extends 'dashboard/layout.twig' %}") && !str_contains($src, 'extends theme.layout'), "Dashboard template isolated: {$tpl}");
}
$identitySrc = file_get_contents($repoRoot . '/templates/identity/form.twig');
$assert(is_string($identitySrc) && str_contains($identitySrc, "{% extends 'themes/default/layout.twig' %}") && !str_contains($identitySrc, 'extends theme.layout'), 'Customer identity template stays on the website layout');
$dashboardLayout = file_get_contents($repoRoot . '/templates/dashboard/layout.twig');
$assert(is_string($dashboardLayout) && str_contains($dashboardLayout, 'dash-sidebar') && !str_contains($dashboardLayout, 'theme.custom_css_url'), 'Dashboard layout is independent of website theme CSS');
$assert(is_file($repoRoot . '/templates/dashboard/_sidebar.twig'), 'Dashboard sidebar partial exists');
$assert(str_contains($dashboardLayout, 'dash-footer'), 'Dashboard layout includes a footer');
$assert(str_contains($dashboardLayout, "_lang_switch.twig"), 'Dashboard layout uses the language modal switcher');
$assert(is_file($repoRoot . '/templates/_lang_switch.twig'), 'Language switcher partial exists');
$assert(is_file($repoRoot . '/assets/css/dashboard.css'), 'Dashboard stylesheet exists');

// 5. Delete custom theme & protect default
$assert($manager->deleteTheme('default') === false, 'Cannot delete default theme');
$assert($manager->deleteTheme('acme-studio') === true, 'Custom theme deleted');

// 6. Controller routes & POST allowlist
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
@unlink($tmpRoot . '/bomb.zip');
@rmdir($tmpRoot);

echo "Theme studio & ZIP installer security unit tests passed.\n";
