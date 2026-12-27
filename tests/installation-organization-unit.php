<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\DeveloperBridge\InstallationOrganization;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

$orgA = '22222222-2222-4222-8222-222222222222';
$orgB = '33333333-3333-4333-8333-333333333333';
$orgs = [
    ['id' => $orgA, 'display_name' => 'First Listed Org'],
    ['id' => $orgB, 'display_name' => 'Licensed Org'],
];

$licensed = InstallationOrganization::resolve($orgB, $orgA, $orgs, $orgA);
$assert($licensed !== null && $licensed['id'] === $orgB && $licensed['display_name'] === 'Licensed Org', 'Licensed organization wins over first listed org and assertion org');

$assertion = InstallationOrganization::resolve(null, $orgB, $orgs, $orgA);
$assert($assertion !== null && $assertion['id'] === $orgB, 'Assertion organization is used when no license organization is available');

$session = InstallationOrganization::resolve(null, null, $orgs, $orgB);
$assert($session !== null && $session['id'] === $orgB, 'Existing session organization is kept when it is still listed');

$single = InstallationOrganization::resolve(null, null, [['id' => $orgA, 'display_name' => 'Only Org']], null);
$assert($single !== null && $single['id'] === $orgA, 'A single listed organization can be pinned');

$ambiguous = InstallationOrganization::resolve(null, null, $orgs, null);
$assert($ambiguous === null, 'Multiple organizations without a license or assertion stay unpinned');

$missingLicense = InstallationOrganization::resolve($orgB, null, [['id' => $orgA, 'display_name' => 'First Listed Org']], null);
$assert($missingLicense !== null && $missingLicense['id'] === $orgB, 'Known licensed organization is pinned even if the membership list is incomplete');

$assertionOnly = InstallationOrganization::resolve(null, $orgB, [], $orgA);
$assert($assertionOnly !== null && $assertionOnly['id'] === $orgB, 'Assertion organization pins the session when the membership list is unavailable');

echo "Installation organization unit tests passed.\n";
