<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Administration\OverviewHome;
use Fonitas\Platform\Apps\{AppRelease, AppShowcase, TestManifest, TestRequestController};
use Fonitas\Platform\PanelAuth\{PanelGuard, PanelPrincipal, PanelRole, SupportScope};

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

$now = 1798000000;
$principal = static function (array $roles) use ($now): PanelPrincipal {
    return new PanelPrincipal(
        'user-1',
        'staff@example.com',
        'Staff',
        null,
        null,
        $roles,
        SupportScope::AllApps,
        [],
        $now,
        $now + 300,
        $now + 86400,
        'test',
    );
};

$admin = $principal([PanelRole::Admin]);
$content = $principal([PanelRole::Content]);
$support = $principal([PanelRole::Support]);
$finance = $principal([PanelRole::Finance]);

$assert(TestRequestController::route('/en/admin/fonitas/test') === ['en', 'desk'], 'EN test request route');
$assert(TestRequestController::route('/de/admin/fonitas/test') === ['de', 'desk'], 'DE test request route');
$assert(TestRequestController::route('/en/admin/fonitas/test/') === null, 'Trailing slash rejected');
$assert(TestRequestController::route('/en/admin/fonitas') === null, 'SSO dashboard is not the test desk');
$assert(TestRequestController::allowsPost('/en/admin/fonitas/test') === false, 'Test desk is GET-only in this build');

$assert(PanelGuard::allows($admin, 'system') === true, 'Admin can open the test desk');
$assert(PanelGuard::allows($content, 'system') === false, 'Content cannot open the test desk');
$assert(PanelGuard::allows($support, 'system') === false, 'Support cannot open the test desk');
$assert(PanelGuard::allows($finance, 'system') === false, 'Finance cannot open the test desk');

$uuid = '11111111-1111-4111-8111-111111111111';
$sha = str_repeat('ab', 32);

$desktopApp = new AppShowcase(
    1, 'notes', $uuid, 'Notes', 'Fast notes', '', 'Desktop notes app', '',
    ['windows', 'macos'], '', '', 'Download and install.', '', 0, true,
);
$webApp = new AppShowcase(
    2, 'portal', $uuid, 'Portal', 'Web portal', '', 'Hosted web app', '',
    ['web'], '', '', '', '', 0, true,
);
$storeApp = new AppShowcase(
    3, 'mobile', $uuid, 'Mobile', 'Store app', '', 'iOS and Android app', '',
    ['ios', 'android'], '', '', '', '', 0, true,
);
$unlinked = new AppShowcase(
    4, 'local-only', null, 'Local', 'Local only', '', 'No Fonitas link', '',
    ['linux'], '', '', 'Install locally.', '', 0, true,
);

$hosted = new AppRelease(10, 1, '1.0.0', '2026-12-20', 'macos', null, $sha, 'First build', '', true, null, 'Notes.dmg', 1200, 'application/x-apple-diskimage', 'abc123.dmg');
$urlOnly = new AppRelease(11, 3, '1.0.0', '2026-12-20', 'ios', 'https://downloads.example.com/app.ipa', $sha, 'Store build', '', true);
$noHash = new AppRelease(12, 1, '1.0.1', '2026-12-21', 'macos', 'https://downloads.example.com/notes.dmg', null, 'Missing hash', '', true);

$central = [
    'id' => $uuid,
    'data_practices' => [
        'collects_personal_data' => false,
        'targets_children' => false,
        'medical' => false,
        'financial' => false,
    ],
];

$assert(TestManifest::types(['windows', 'macos']) === ['desktop'], 'Desktop platforms classify as desktop');
$assert(TestManifest::types(['web']) === ['web'], 'Web-only platforms classify as web');
$assert(TestManifest::types(['ios', 'android']) === ['store'], 'Mobile platforms classify as store');
$assert(TestManifest::types(['windows', 'web']) === ['desktop', 'web'], 'Mixed desktop and web keep both types');

$empty = TestManifest::evaluate(null, null, 0, false, null, null, 'en');
$assert($empty['ready'] === false, 'Empty selection is not ready');
$assert($empty['test_types'] === [], 'Empty selection shows no test types');

$desktopReady = TestManifest::evaluate($desktopApp, $hosted, 1, true, $central, 'https://apps.example.com', 'en');
$assert($desktopReady['ready'] === true, 'Complete desktop manifest is ready');
$assert(in_array('staff_qa', $desktopReady['test_types'], true), 'Ready desktop shows staff QA');
$assert(in_array('org_tester', $desktopReady['test_types'], true), 'Ready desktop shows organization tester as next step');
$assert(in_array('license_self_check', $desktopReady['test_types'], true), 'Ready desktop shows license self-check');

$desktopNoFile = TestManifest::evaluate($desktopApp, $noHash, 1, true, $central, 'https://apps.example.com', 'en');
$assert($desktopNoFile['ready'] === false, 'Desktop without hosted installer or SHA-256 stays blocked');

$webReady = TestManifest::evaluate($webApp, $urlOnly, 1, true, $central, 'https://apps.example.com', 'en');
$assert($webReady['ready'] === true, 'Complete web manifest is ready');
$assert(in_array('license_self_check', $webReady['test_types'], true), 'Ready web shows license self-check');

$webNoOrigin = TestManifest::evaluate($webApp, $urlOnly, 1, true, $central, null, 'en');
$assert($webNoOrigin['ready'] === false, 'Web app without a public origin stays blocked');

$storeReady = TestManifest::evaluate($storeApp, $urlOnly, 1, true, $central, 'https://apps.example.com', 'en');
$assert($storeReady['ready'] === true, 'Complete store manifest is ready');
$assert(!in_array('license_self_check', $storeReady['test_types'], true), 'Store-only apps do not show license self-check');

$noSso = TestManifest::evaluate($desktopApp, $hosted, 1, false, null, 'https://apps.example.com', 'en');
$assert($noSso['ready'] === false, 'Missing SSO keeps the manifest blocked');

$noShot = TestManifest::evaluate($desktopApp, $hosted, 0, true, $central, 'https://apps.example.com', 'en');
$assert($noShot['ready'] === false, 'Missing screenshot keeps the manifest blocked');

$noLink = TestManifest::evaluate($unlinked, $hosted, 1, true, $central, 'https://apps.example.com', 'en');
$assert($noLink['ready'] === false, 'Unlinked local app stays blocked');

$noPractices = TestManifest::evaluate($desktopApp, $hosted, 1, true, ['id' => $uuid], 'https://apps.example.com', 'en');
$assert($noPractices['ready'] === false, 'Missing central data practices keep the manifest blocked');

$adminActions = OverviewHome::actions($admin, 'en');
$assert(in_array('/en/admin/fonitas/test', array_column($adminActions, 'href'), true), 'Admin overview links to the test request desk');
$assert(!in_array('/en/admin/fonitas/test', array_column(OverviewHome::actions($content, 'en'), 'href'), true), 'Content overview hides the test request desk');

$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(dirname(__DIR__) . '/templates'));
$twig->addFunction(new Twig\TwigFunction('vite_assets', static fn (): string => '', ['is_safe' => ['html']]));
$site = ['brand_name' => 'Acme', 'theme' => 'ocean', 'support_email' => 'help@acme.test', 'footer_text' => ''];

$adminSidebar = $twig->render('dashboard/_sidebar.twig', [
    'lang' => 'en',
    'section' => 'test_request',
    'site' => $site,
    'account' => ['email' => 'admin@example.com', 'role' => 'owner', 'roles' => ['PANEL_ADMIN']],
    'panel_principal' => ['email' => 'admin@example.com', 'display_name' => 'Admin', 'roles' => ['PANEL_ADMIN']],
]);
$assert(str_contains($adminSidebar, '/en/admin/fonitas/test'), 'Admin sidebar shows Fonitas test request');
$assert(str_contains($adminSidebar, 'Fonitas test request'), 'Admin sidebar uses the test request label');

$contentSidebar = $twig->render('dashboard/_sidebar.twig', [
    'lang' => 'en',
    'section' => 'apps',
    'site' => $site,
    'account' => ['email' => 'content@example.com', 'role' => 'support', 'roles' => ['PANEL_CONTENT']],
    'panel_principal' => ['email' => 'content@example.com', 'display_name' => 'Content', 'roles' => ['PANEL_CONTENT']],
]);
$assert(!str_contains($contentSidebar, '/en/admin/fonitas/test'), 'Content sidebar hides Fonitas test request');

$page = $twig->render('apps/test_request.twig', [
    'lang' => 'en',
    'section' => 'test_request',
    'csrf' => 'token',
    'account' => ['email' => 'admin@example.com', 'role' => 'owner', 'roles' => ['PANEL_ADMIN']],
    'panel_principal' => ['email' => 'admin@example.com', 'display_name' => 'Admin', 'roles' => ['PANEL_ADMIN']],
    'site' => $site,
    'theme' => ['brand_name' => 'Acme'],
    'apps' => [['id' => 1, 'name' => 'Notes']],
    'releases' => [['id' => 10, 'version' => '1.0.0']],
    'selected_app' => 1,
    'selected_release' => 10,
    'manifest' => $desktopReady,
]);
$assert(str_contains($page, 'Fonitas test request'), 'Test request page title is rendered');
$assert(str_contains($page, 'Notes'), 'Selected app is listed');
$assert(str_contains($page, 'disabled'), 'Request button stays disabled until a later submit build');

$blockedPage = $twig->render('apps/test_request.twig', [
    'lang' => 'en',
    'section' => 'test_request',
    'csrf' => 'token',
    'account' => ['email' => 'admin@example.com', 'role' => 'owner', 'roles' => ['PANEL_ADMIN']],
    'panel_principal' => ['email' => 'admin@example.com', 'display_name' => 'Admin', 'roles' => ['PANEL_ADMIN']],
    'site' => $site,
    'theme' => ['brand_name' => 'Acme'],
    'apps' => [['id' => 1, 'name' => 'Notes']],
    'releases' => [],
    'selected_app' => 1,
    'selected_release' => 0,
    'manifest' => $empty,
]);
$assert(str_contains($blockedPage, 'Complete the testing manifest'), 'Blocked page asks the admin to finish the manifest');

echo "Test request unit tests passed.\n";
