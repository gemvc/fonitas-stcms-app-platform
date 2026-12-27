<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Apps\{AppRelease, AppReleaseFile, AppShowcase, AppShowcaseController};

$assert = static function (bool $cond, string $label): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
};

// 1. AppShowcase validation
$validUuid = '11111111-1111-4111-8111-111111111111';
$baseApp = [
    'slug' => 'my-studio-app',
    'application_id' => $validUuid,
    'name' => 'My Studio App',
    'tagline_en' => 'Fast desktop audio editor',
    'tagline_de' => 'Schneller Desktop-Audio-Editor',
    'description_en' => "Line 1\nLine 2",
    'description_de' => '',
    'platforms' => ['windows', 'macos', 'invalid_os', 'macos'],
    'requirements_en' => '64-bit OS, 4 GB RAM',
    'requirements_de' => '',
    'install_guide_en' => "1. Download\n2. Install",
    'install_guide_de' => '',
    'sort_order' => '5',
    'is_published' => '1',
];

$parsed = AppShowcase::fromInput($baseApp);
$assert($parsed !== null, 'Valid AppShowcase accepted');
$assert($parsed->slug === 'my-studio-app', 'Slug normalized');
$assert($parsed->platforms === ['windows', 'macos'], 'Platforms filtered and deduplicated');
$assert($parsed->platformsCsv() === 'windows,macos', 'Platforms CSV');
$assert($parsed->forView('de')['tagline'] === 'Schneller Desktop-Audio-Editor', 'DE tagline used when present');
$assert($parsed->forView('de')['description'] === "Line 1\nLine 2", 'EN description fallback when DE empty');
$assert($parsed->forView('en')['shop_url'] === '/en/shop/' . $validUuid, 'Linked app shop URL');

$unlinked = AppShowcase::fromInput(['application_id' => ''] + $baseApp);
$assert($unlinked !== null && $unlinked->forView('de')['shop_url'] === '/de/shop', 'Unlinked app shop URL');

$assert(AppShowcase::fromInput(['slug' => '../evil'] + $baseApp) === null, 'Traversal slug rejected');
$assert(AppShowcase::fromInput(['slug' => '-bad'] + $baseApp) === null, 'Leading hyphen slug rejected');
$assert(AppShowcase::fromInput(['application_id' => 'not-a-uuid'] + $baseApp) === null, 'Invalid UUID rejected');
$assert(AppShowcase::fromInput(['name' => '   '] + $baseApp) === null, 'Blank name rejected');

// 2. AppRelease validation
$sha = str_repeat('a1', 32);
$baseRel = [
    'version' => '2.1.0-rc.1',
    'release_date' => '2026-12-20',
    'platform' => 'macos',
    'download_url' => 'https://downloads.example.com/my-app-2.1.0.dmg',
    'sha256' => $sha,
    'notes_en' => 'Added dark mode and performance fixes.',
    'notes_de' => 'Dunkelmodus und Leistungsverbesserungen.',
    'is_published' => '1',
];
$rel = AppRelease::fromInput($baseRel, 1);
$assert($rel !== null, 'Valid AppRelease accepted');
$assert($rel->version === '2.1.0-rc.1', 'Semver version preserved');
$assert($rel->sha256 === $sha, 'SHA-256 preserved');
$assert($rel->forView('de')['notes'] === 'Dunkelmodus und Leistungsverbesserungen.', 'DE release notes used');

$assert(AppRelease::fromInput(['download_url' => 'javascript:alert(1)'] + $baseRel, 1) === null, 'javascript: download URL rejected');
$assert(AppRelease::fromInput(['download_url' => 'https://user:pass@example.com/file'] + $baseRel, 1) === null, 'Credentialed URL rejected');
$assert(AppRelease::fromInput(['sha256' => 'not-64-hex'] + $baseRel, 1) === null, 'Invalid SHA-256 rejected');
$assert(AppRelease::fromInput(['release_date' => '2026-02-30'] + $baseRel, 1) === null, 'Invalid calendar date rejected');
$assert(AppRelease::fromInput(['platform' => 'solaris'] + $baseRel, 1) === null, 'Unsupported release platform rejected');
$assert(AppRelease::fromInput($baseRel, 0) === null, 'Zero showcase ID rejected');

// 3. Routing & POST allowlist
$assert(AppShowcaseController::route('/en/apps') === ['en', 'public_list', null], 'EN public apps list');
$assert(AppShowcaseController::route('/de/apps/my-studio-app') === ['de', 'public_detail', 'my-studio-app'], 'DE public app detail');
$assert(AppShowcaseController::route('/en/admin/apps') === ['en', 'admin_manage', null], 'EN admin apps');
$assert(AppShowcaseController::route('/de/admin/apps/delete') === ['de', 'admin_delete', null], 'DE admin apps delete');
$assert(AppShowcaseController::route('/en/admin/apps/release') === ['en', 'admin_release', null], 'EN admin release');
$assert(AppShowcaseController::route('/en/admin/apps/release/delete') === ['en', 'admin_release_delete', null], 'EN admin release delete');
$assert(AppShowcaseController::route('/en/admin/apps/12') === ['en', 'admin_detail', '12'], 'EN admin app detail');
$assert(AppShowcaseController::route('/de/admin/apps/7') === ['de', 'admin_detail', '7'], 'DE admin app detail');
$assert(AppShowcaseController::route('/en/apps/my-studio-app/releases/5/download') === ['en', 'public_download', 'my-studio-app/5'], 'EN hosted release download');
$assert(AppShowcaseController::route('/en/apps/INVALID_UPPER') === null, 'Uppercase slug rejected');
$assert(AppShowcaseController::route('/en/admin/apps/0') === null, 'Zero app id rejected');
$assert(AppShowcaseController::allowsPost('/en/admin/apps') === true, 'POST allowed on admin/apps');
$assert(AppShowcaseController::allowsPost('/en/admin/apps/release') === true, 'POST allowed on admin/apps/release');
$assert(AppShowcaseController::allowsPost('/en/apps/my-studio-app') === false, 'POST denied on public app page');
$assert(AppShowcaseController::allowsPost('/en/apps/my-studio-app/releases/5/download') === false, 'POST denied on hosted download');

$urlOnly = AppRelease::fromInput(['download_url' => 'https://downloads.example.com/app.zip', 'sha256' => ''] + $baseRel, 1);
$assert($urlOnly !== null && $urlOnly->downloadUrl !== null && $urlOnly->storageKey === null, 'Release accepts an external download URL');
$fileRelease = AppRelease::fromInput(['download_url' => '', 'sha256' => ''] + $baseRel, 1);
$assert($fileRelease !== null, 'Release metadata is valid without a URL when a file will be attached');

$tmp = tempnam(sys_get_temp_dir(), 'fonitas-rel-');
$assert(is_string($tmp), 'Temp installer path created');
file_put_contents($tmp, 'installer-bytes');
$okFile = AppReleaseFile::inspect('MyApp-1.0.0.dmg', 15, $tmp);
$assert($okFile !== null && $okFile['sha256'] === hash('sha256', 'installer-bytes'), 'SHA-256 is derived from uploaded bytes');
$assert($okFile['file_name'] === 'MyApp-1.0.0.dmg', 'Original installer name preserved');
$assert(AppReleaseFile::inspect('payload.php', 15, $tmp) === null, 'Disallowed installer type rejected');
$assert(AppReleaseFile::inspect('MyApp-1.0.0.dmg', AppReleaseFile::MAX_BYTES + 1, $tmp) === null, 'Oversized installer rejected');
$assert(AppReleaseFile::inspect('notes.txt', 15, $tmp) === null, 'Text file rejected as installer');
@unlink($tmp);

echo "App showcase & releases unit tests passed.\n";
