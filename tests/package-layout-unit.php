<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Configuration\SitePaths;
use Fonitas\Platform\Installation\SiteSkeleton;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

$package = dirname(__DIR__);
SitePaths::boot($package);
$assert(SitePaths::siteRoot() === $package, 'Developing this repository uses one root');
$assert(SitePaths::packageRoot() === $package, 'Package root is the repository while developing');
$assert(SitePaths::isSplit() === false, 'Repository checkout is not a split install');
$assert(is_file(SitePaths::resolve('pages/en/index.twig') ?? ''), 'Package homepage template resolves');
$assert(is_file(SitePaths::resolve('templates/themes/default/layout.twig') ?? ''), 'Default theme layout resolves');
$assert(str_ends_with(SitePaths::migrationsDir(), '/database/migrations'), 'Migrations stay in the package');

$site = sys_get_temp_dir() . '/fonitas-site-' . bin2hex(random_bytes(6));
mkdir($site . '/pages/en', 0700, true);
mkdir($site . '/templates/themes/default', 0700, true);
file_put_contents($site . '/pages/en/index.twig', 'site-home');
file_put_contents($site . '/templates/themes/default/layout.twig', 'site-layout');
SitePaths::boot($site, $package);
$assert(SitePaths::isSplit() === true, 'A separate site root is a split install');
$assert(SitePaths::resolve('pages/en/index.twig') === $site . '/pages/en/index.twig', 'Site homepage overrides the package');
$assert(SitePaths::resolve('pages/de/index.twig') === $package . '/pages/de/index.twig', 'Missing site page falls back to the package');
$assert(SitePaths::resolve('templates/apps/public.twig') === $package . '/templates/apps/public.twig', 'Missing site template falls back to the package');
$assert(SitePaths::loaderPaths()[0] === $site . '/pages', 'Twig loads site pages first');
$assert(in_array($package . '/templates', SitePaths::loaderPaths(), true), 'Twig still loads package templates');
$assert(SitePaths::applicationsDir() === $site . '/applications', 'Split installs store uploaded applications in a visible site folder');

$published = sys_get_temp_dir() . '/fonitas-skel-' . bin2hex(random_bytes(6));
mkdir($published, 0700, true);
SiteSkeleton::publish($package, $published);
$assert(is_file($published . '/AI.md'), 'Published site includes the AI guideline');
$assert(is_file($published . '/pages/en/index.twig'), 'Published site includes homepage templates');
$assert(is_file($published . '/templates/themes/default/layout.twig'), 'Published site includes UI templates');
$assert(is_dir($published . '/public/files'), 'Published site includes a public files folder');
$assert(is_dir($published . '/applications'), 'Published site includes an applications folder');
$assert(is_dir($published . '/email-templates'), 'Published site includes email templates');
$assert(is_file($published . '/email-templates/layout.html'), 'Published site includes an editable email layout');
$assert(is_file($published . '/public/index.php'), 'Published site includes the public front controller');
$front = (string) file_get_contents($published . '/public/index.php');
$assert(str_contains($front, "PHP_SAPI === 'cli-server'") && str_contains($front, 'return false;'), 'Published front controller serves existing public files on the PHP built-in server');
$assert(strpos($front, 'return false;') < strpos($front, "packageRoot() . '/public/index.php'"), 'Published front controller returns static files before loading the package router');
if (is_file($package . '/public/assets/build/.vite/manifest.json')) {
    $assert(is_file($published . '/public/assets/build/.vite/manifest.json'), 'Published site includes built frontend assets');
}
$bootstrap = (string) file_get_contents($package . '/src/Website/PlatformBootstrap.php');
$assert(str_contains($bootstrap, "'production'"), 'Local cookie handling keeps TemplateEngine on built production assets');
$assert(!is_dir($published . '/src'), 'Published site does not expose package PHP sources');
$assert(!is_dir($published . '/database'), 'Published site does not expose migrations');
file_put_contents($published . '/pages/en/index.twig', 'owner-edit');
file_put_contents($published . '/public/index.php', 'stale-front-controller');
if (is_file($published . '/public/assets/build/.vite/manifest.json')) {
    file_put_contents($published . '/public/assets/build/.vite/manifest.json', '{"stale":true}');
}
SiteSkeleton::publish($package, $published);
$assert(file_get_contents($published . '/pages/en/index.twig') === 'owner-edit', 'Republish does not overwrite owner template edits');
$assert(str_contains((string) file_get_contents($published . '/public/index.php'), 'return false;'), 'Republish refreshes the platform front controller');
if (is_file($package . '/public/assets/build/.vite/manifest.json')) {
    $assert(file_get_contents($published . '/public/assets/build/.vite/manifest.json') === file_get_contents($package . '/public/assets/build/.vite/manifest.json'), 'Republish refreshes built frontend assets');
}

$composer = json_decode((string) file_get_contents($package . '/composer.json'), true);
$assert(is_array($composer) && ($composer['type'] ?? '') === 'library', 'Package composer type is library');
$assert(isset($composer['bin']) && in_array('bin/fonitas-site-init.php', $composer['bin'], true), 'Composer exposes the site init command');

$ai = (string) file_get_contents($package . '/skeleton/AI.md');
$assert(str_contains($ai, 'templates/') && str_contains($ai, 'pages/') && str_contains($ai, 'Do not edit vendor/'), 'AI guideline limits work to OEM folders');

foreach ([$site . '/pages/en/index.twig', $site . '/templates/themes/default/layout.twig'] as $file) {
    @unlink($file);
}
@rmdir($site . '/pages/en');
@rmdir($site . '/pages');
@rmdir($site . '/templates/themes/default');
@rmdir($site . '/templates/themes');
@rmdir($site . '/templates');
@rmdir($site);

echo "Package layout unit tests passed.\n";
