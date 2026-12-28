<?php

declare(strict_types=1);

use Fonitas\Platform\Configuration\SitePaths;

$packageRoot = dirname(__DIR__);
$siteGuess = getcwd() ?: $packageRoot;
$autoload = null;
foreach ([$siteGuess . '/vendor/autoload.php', $packageRoot . '/vendor/autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    fwrite(STDERR, "Composer autoload is missing.\n");
    exit(1);
}
require $autoload;
return SitePaths::bootFromCli();
