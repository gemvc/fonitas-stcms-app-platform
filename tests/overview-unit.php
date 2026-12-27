<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Administration\OverviewHome;
use Fonitas\Platform\PanelAuth\{PanelGuard, PanelPrincipal, PanelRole, SupportScope};

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

$now = 1798000000;
$principal = static function (array $roles, SupportScope $scope = SupportScope::AllApps, array $apps = []) use ($now): PanelPrincipal {
    return new PanelPrincipal(
        'user-1',
        'staff@example.com',
        'Staff',
        null,
        null,
        $roles,
        $scope,
        $apps,
        $now,
        $now + 300,
        $now + 86400,
        'test',
    );
};

$admin = $principal([PanelRole::Admin]);
$support = $principal([PanelRole::Support]);
$content = $principal([PanelRole::Content]);
$finance = $principal([PanelRole::Finance]);
$scoped = $principal([PanelRole::Support], SupportScope::ScopedApps, ['44444444-4444-4444-8444-444444444444']);

$assert($admin->homePath('en') === '/en/admin', 'Admin lands on overview');
$assert($support->homePath('en') === '/en/admin', 'Support lands on overview');
$assert($content->homePath('de') === '/de/admin', 'Content lands on overview');
$assert($finance->homePath('en') === '/en/admin', 'Finance lands on overview');

$assert(PanelGuard::allows($admin, 'home') === true, 'Admin can open overview');
$assert(PanelGuard::allows($support, 'home') === true, 'Support can open overview');
$assert(PanelGuard::allows($content, 'home') === true, 'Content can open overview');
$assert(PanelGuard::allows($finance, 'home') === true, 'Finance can open overview');
$assert(PanelGuard::allows($support, 'system') === false, 'Support cannot open system desks');
$assert(PanelGuard::allows(null, 'home') === false, 'Anonymous cannot open overview');

$adminView = OverviewHome::visibility($admin);
$assert($adminView['show_license'] && $adminView['show_apps'] && $adminView['show_staff'] && $adminView['show_members'], 'Admin sees license, apps, staff, and members');
$assert($adminView['show_tickets'] && $adminView['show_sales'] && $adminView['show_onboarding'], 'Admin sees tickets, sales, and onboarding');

$supportView = OverviewHome::visibility($support);
$assert($supportView['show_tickets'] === true, 'Support sees ticket counts');
$assert($supportView['show_staff'] === false && $supportView['show_members'] === false, 'Support does not see staff or members');
$assert($supportView['show_sales'] === false, 'Support does not see sales');
$assert($supportView['show_onboarding'] === false, 'Support does not see owner onboarding');

$contentView = OverviewHome::visibility($content);
$assert($contentView['show_content'] === true && $contentView['show_apps'] === true, 'Content sees website work and apps');
$assert($contentView['show_staff'] === false && $contentView['show_tickets'] === false && $contentView['show_sales'] === false, 'Content does not see staff, tickets, or sales');

$financeView = OverviewHome::visibility($finance);
$assert($financeView['show_sales'] === true && $financeView['show_apps'] === true, 'Finance sees sales and apps');
$assert($financeView['show_staff'] === false && $financeView['show_tickets'] === false, 'Finance does not see staff or tickets');

$assert(OverviewHome::daysUntil($now + (280 * 86400), $now) === 280, '280 days until renewal');
$assert(OverviewHome::daysUntil($now + 3600, $now) === 1, 'Partial day still counts as 1 day');
$assert(OverviewHome::daysUntil($now - 10, $now) === 0, 'Expired license shows 0 days');

$adminActions = OverviewHome::actions($admin, 'en');
$supportActions = OverviewHome::actions($support, 'en');
$adminHrefs = array_column($adminActions, 'href');
$supportHrefs = array_column($supportActions, 'href');
$assert(in_array('/en/admin/staff', $adminHrefs, true) && in_array('/en/admin/finance', $adminHrefs, true), 'Admin actions include staff and finance');
$assert(in_array('/en/admin/tickets', $supportHrefs, true), 'Support actions include tickets');
$assert(!in_array('/en/admin/staff', $supportHrefs, true) && !in_array('/en/admin/customers', $supportHrefs, true), 'Support actions hide staff and customers');

$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(dirname(__DIR__) . '/templates'));
$twig->addFunction(new Twig\TwigFunction('vite_assets', static fn (): string => '', ['is_safe' => ['html']]));
$site = [
    'brand_name' => 'Acme',
    'theme' => 'ocean',
    'support_email' => 'help@acme.test',
    'footer_text' => '',
];
$base = [
    'lang' => 'en',
    'section' => 'overview',
    'csrf' => 'token',
    'account' => ['email' => 'staff@example.com', 'role' => 'support', 'roles' => ['PANEL_SUPPORT']],
    'site' => $site,
    'theme' => ['brand_name' => 'Acme'],
    'notice' => null,
    'home' => [
        'visibility' => $supportView,
        'license' => ['mode' => 'licensed', 'days_remaining' => 280, 'active' => true, 'renews_on' => '2027-10-03'],
        'apps' => [],
        'staff' => [['email' => 'owner@example.com', 'role' => 'owner']],
        'members' => [['email' => 'buyer@example.com', 'role' => 'customer']],
        'tickets' => ['all' => 9, 'open' => 3, 'answered' => 4, 'closed' => 2],
        'sales' => ['checkouts' => 12, 'grants' => 7],
        'actions' => $supportActions,
        'summary' => ['verified_users' => 4, 'total_users' => 5, 'support_users' => 1],
    ],
];
$supportHtml = $twig->render('admin/panel.twig', $base);
$assert(str_contains($supportHtml, 'Open tickets') || str_contains($supportHtml, 'Incoming'), 'Support overview shows ticket counts');
$assert(!str_contains($supportHtml, 'owner@example.com') && !str_contains($supportHtml, 'buyer@example.com'), 'Support overview hides staff and member emails');
$assert(!str_contains($supportHtml, 'Sold licenses') && !str_contains($supportHtml, 'Checkouts'), 'Support overview hides sales');

$adminHtml = $twig->render('admin/panel.twig', [
    'lang' => 'en',
    'section' => 'overview',
    'csrf' => 'token',
    'account' => ['email' => 'admin@example.com', 'role' => 'owner', 'roles' => ['PANEL_ADMIN']],
    'site' => $site,
    'theme' => ['brand_name' => 'Acme'],
    'notice' => null,
    'onboarding' => [
        'completed' => 5,
        'total' => 5,
        'percent' => 100,
        'all_done' => true,
        'steps' => [],
    ],
    'home' => [
        'visibility' => $adminView,
        'license' => ['mode' => 'licensed', 'days_remaining' => 280, 'active' => true, 'renews_on' => '2027-10-03'],
        'apps' => [['application_id' => '44444444-4444-4444-8444-444444444444', 'checkouts' => 2, 'grants' => 1]],
        'staff' => [['email' => 'owner@example.com', 'role' => 'owner']],
        'members' => [['email' => 'buyer@example.com', 'role' => 'customer', 'verified' => true]],
        'tickets' => ['all' => 9, 'open' => 3, 'answered' => 4, 'closed' => 2],
        'sales' => ['checkouts' => 12, 'grants' => 7],
        'actions' => $adminActions,
        'summary' => ['verified_users' => 4, 'total_users' => 5, 'support_users' => 1],
    ],
]);
$assert(str_contains($adminHtml, '280'), 'Admin overview shows days until renewal');
$assert(str_contains($adminHtml, 'owner@example.com') && str_contains($adminHtml, 'buyer@example.com'), 'Admin overview lists staff and members');
$assert(str_contains($adminHtml, '44444444-4444-4444-8444-444444444444'), 'Admin overview lists apps');
$assert(str_contains($adminHtml, '12') && str_contains($adminHtml, '7'), 'Admin overview shows sales and sold licenses');

echo "Overview unit tests passed.\n";
