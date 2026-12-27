<?php

declare(strict_types=1);

use Fonitas\Platform\Administration\AdminController;
use Fonitas\Platform\Administration\SiteSettings;

require dirname(__DIR__) . '/vendor/autoload.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

// 1. Default settings match starter homepage expectations.
$defaults = SiteSettings::defaults();
$en = $defaults->forView('en');
$de = $defaults->forView('de');
$assert($en['brand_name'] === 'Fonitas App Platform', 'Default brand name');
$assert($en['theme'] === 'ocean', 'Default theme');
$assert($en['hero_title'] === 'Welcome to your application website.', 'Default EN hero');
$assert($de['hero_title'] === 'Willkommen auf Ihrer Anwendungswebsite.', 'Default DE hero');
$assert($en['support_email'] === null, 'Default support email is null');

// 2. Valid owner input is normalized and accepted.
$valid = SiteSettings::fromInput([
    'brand_name' => '  Acme Studio  ',
    'theme' => 'indigo',
    'support_email' => 'Support@Acme.Test',
    'hero_title_en' => 'Acme Desktop Suite',
    'hero_subtitle_en' => 'Fast native tools for teams.',
    'hero_title_de' => 'Acme Desktop Suite DE',
    'hero_subtitle_de' => 'Schnelle native Tools.',
    'footer_text_en' => '© Acme Studio',
    'footer_text_de' => '© Acme Studio DE',
]);
$assert($valid !== null, 'Valid settings accepted');
$assert($valid->brandName === 'Acme Studio', 'Brand name trimmed');
$assert($valid->theme === 'indigo', 'Theme preset preserved');
$assert($valid->supportEmail === 'support@acme.test', 'Support email normalized');
$assert($valid->forView('de')['footer_text'] === '© Acme Studio DE', 'DE footer selected');

// 3. Invalid inputs are rejected fail-closed.
$base = [
    'brand_name' => 'Acme',
    'theme' => 'forest',
    'support_email' => '',
    'hero_title_en' => 'Hello',
    'hero_subtitle_en' => 'World',
    'hero_title_de' => 'Hallo',
    'hero_subtitle_de' => 'Welt',
    'footer_text_en' => '',
    'footer_text_de' => '',
];
$assert(SiteSettings::fromInput($base) !== null, 'Empty optional fields accepted');
$assert(SiteSettings::fromInput(['theme' => 'custom;color:red'] + $base) === null, 'Arbitrary CSS theme rejected');
$assert(SiteSettings::fromInput(['brand_name' => '   '] + $base) === null, 'Blank brand name rejected');
$assert(SiteSettings::fromInput(['brand_name' => str_repeat('a', 81)] + $base) === null, 'Overlong brand name rejected');
$assert(SiteSettings::fromInput(['support_email' => 'not-an-email'] + $base) === null, 'Invalid support email rejected');
$assert(SiteSettings::fromInput(['hero_title_en' => "Bad\0Null"] + $base) === null, 'Control characters rejected');

// 4. Route matching and POST allowlist.
$assert(AdminController::route('/en/admin') === ['en', 'overview'], 'EN overview route');
$assert(AdminController::route('/de/admin/settings') === ['de', 'settings'], 'DE settings route');
$assert(AdminController::route('/en/admin/customers') === ['en', 'customers'], 'EN customers route');
$assert(AdminController::route('/en/admin/applications') === ['en', 'applications'], 'EN applications route');
$assert(AdminController::route('/en/admin/customers/revoke') === ['en', 'customers_revoke'], 'EN revoke route');
$assert(AdminController::route('/fr/admin') === null, 'Unsupported language rejected');
$assert(AdminController::route('/en/admin/unknown') === null, 'Unknown admin subroute rejected');
$assert(AdminController::route('/en/admin/../secret') === null, 'Traversal path rejected');

$assert(AdminController::allowsPost('/en/admin/settings') === true, 'POST allowed on settings');
$assert(AdminController::allowsPost('/de/admin/customers/revoke') === true, 'POST allowed on revoke');
$assert(AdminController::allowsPost('/en/admin') === false, 'POST denied on overview');
$assert(AdminController::allowsPost('/en/admin/customers') === false, 'POST denied on customers list');
$assert(AdminController::allowsPost('/en/admin/applications') === false, 'POST denied on applications');

// 5. Post-install quick-start onboarding checklist evaluation.
$fresh = \Fonitas\Platform\Administration\OnboardingChecklist::evaluate(false, 0, false, 0, 'en');
$assert($fresh['completed'] === 0 && $fresh['total'] === 5 && $fresh['percent'] === 0 && !$fresh['all_done'], 'Fresh install has 0/5 onboarding');
$assert($fresh['steps'][0]['href'] === '/en/admin/settings', 'EN branding link');
$assert($fresh['steps'][0]['secondary_href'] === '/en/account/owner/appearance', 'EN appearance link');

$partial = \Fonitas\Platform\Administration\OnboardingChecklist::evaluate(true, 1, false, 0, 'de');
$assert($partial['completed'] === 2 && $partial['percent'] === 40 && !$partial['all_done'], 'Partial onboarding 2/5 = 40%');
$assert($partial['steps'][1]['done'] === true && $partial['steps'][2]['done'] === false, 'App bound done, mail pending');
$assert($partial['steps'][4]['href'] === '/de/shop', 'DE storefront link');

$complete = \Fonitas\Platform\Administration\OnboardingChecklist::evaluate(true, 2, true, 3, 'en');
$assert($complete['completed'] === 5 && $complete['percent'] === 100 && $complete['all_done'], 'Completed onboarding 5/5 = 100%');

$pdo = new PDO('sqlite::memory:');
$checklist = new \Fonitas\Platform\Administration\OnboardingChecklist($pdo);
$defaultOwner = $checklist->forOwner(SiteSettings::defaults(), 0, 'en');
$assert($defaultOwner['steps'][0]['done'] === false, 'Default site settings leave branding incomplete');

$logoSettings = new SiteSettings(
    SiteSettings::DEFAULT_BRAND_NAME,
    SiteSettings::DEFAULT_THEME,
    null,
    SiteSettings::DEFAULT_HERO_TITLE_EN,
    SiteSettings::DEFAULT_HERO_SUBTITLE_EN,
    SiteSettings::DEFAULT_HERO_TITLE_DE,
    SiteSettings::DEFAULT_HERO_SUBTITLE_DE,
    SiteSettings::DEFAULT_FOOTER_EN,
    SiteSettings::DEFAULT_FOOTER_DE,
    'logo-etag-example',
);
$logoOwner = $checklist->forOwner($logoSettings, 0, 'en');
$assert($logoOwner['steps'][0]['done'] === true, 'Uploaded logo marks branding complete');

echo "Admin unit tests passed.\n";
