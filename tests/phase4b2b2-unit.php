<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\CustomerDashboard\{CommerceController, LicenseController};

function fail4b2b2(string $msg): never
{
    fwrite(STDERR, "FAIL: {$msg}\n");
    exit(1);
}

function ok4b2b2(bool $cond, string $msg): void
{
    if (!$cond) {
        fail4b2b2($msg);
    }
}

$uuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

// 1. CommerceController expired-session replacement routes
ok4b2b2(CommerceController::route('/en/account/commerce/replace') === ['en', 'account/commerce/replace', null], 'route /en/account/commerce/replace');
ok4b2b2(CommerceController::route('/de/account/commerce/replace') === ['de', 'account/commerce/replace', null], 'route /de/account/commerce/replace');
ok4b2b2(CommerceController::allowsPost('/en/account/commerce/replace') === true, 'allowsPost replace');
ok4b2b2(CommerceController::allowsPost('/de/account/commerce') === false, 'disallows POST on commerce history');

// 2. LicenseController subscription mutation routes
foreach (['cancel', 'resume', 'change-plan'] as $subAction) {
    $path = "/en/account/licenses/{$uuid}/subscription/{$subAction}";
    ok4b2b2(LicenseController::route($path) === ['en', "subscription/{$subAction}", $uuid], "route {$path}");
    ok4b2b2(LicenseController::allowsPost($path) === true, "allowsPost {$path}");
    $dePath = "/de/account/licenses/{$uuid}/subscription/{$subAction}";
    ok4b2b2(LicenseController::route($dePath) === ['de', "subscription/{$subAction}", $uuid], "route {$dePath}");
}

// 3. Reject invalid UUIDs and unknown subscription actions
ok4b2b2(LicenseController::route('/en/account/licenses/not-a-uuid/subscription/cancel') === null, 'reject invalid uuid');
ok4b2b2(LicenseController::route("/en/account/licenses/{$uuid}/subscription/delete") === null, 'reject unknown action');
ok4b2b2(LicenseController::allowsPost("/en/account/licenses/{$uuid}/subscription") === false, 'subscription read route is GET-only');

echo "Phase 4B2B2 unit tests passed.\n";
