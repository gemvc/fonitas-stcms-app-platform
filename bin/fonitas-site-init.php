<?php

declare(strict_types=1);

use Fonitas\Platform\Configuration\SitePaths;
use Fonitas\Platform\Installation\SiteSkeleton;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$packageRoot = dirname(__DIR__);
$autoload = $packageRoot . '/vendor/autoload.php';
if (!is_file($autoload)) {
    $autoload = dirname($packageRoot, 2) . '/autoload.php';
}
require $autoload;

$siteRoot = SitePaths::detectSiteRoot($argv[1] ?? null);
try {
    SiteSkeleton::publish($packageRoot, $siteRoot);
    fwrite(STDOUT, "OEM site folders are ready in {$siteRoot}.\n");
    fwrite(STDOUT, "Edit templates/, pages/, public/files/, applications/, and email-templates/. Read AI.md before asking an AI to change the site.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Site init failed (' . get_class($error) . ").\n");
    exit(1);
}
