<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Configuration\PlatformVersion;
use Fonitas\Platform\Configuration\SitePaths;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

$package = dirname(__DIR__);
SitePaths::boot($package);
$expected = trim((string) file_get_contents($package . '/VERSION'));
$assert(preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $expected) === 1, 'VERSION file contains a semantic version');
$assert(PlatformVersion::current() === $expected, 'Platform version is read from the package VERSION file');

$en = (string) file_get_contents($package . '/pages/en/index.twig');
$de = (string) file_get_contents($package . '/pages/de/index.twig');
$assert(str_contains($en, 'platform_version'), 'English homepage shows the platform version');
$assert(str_contains($de, 'platform_version'), 'German homepage shows the platform version');
$assert(str_contains($en, 'Welcome to your application website'), 'English homepage keeps the welcome heading');

echo "Platform version unit tests passed.\n";
