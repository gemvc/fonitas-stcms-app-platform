<?php

declare(strict_types=1);

$siteRoot = dirname(__DIR__);
$autoload = $siteRoot . '/vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo '{"status":"not_ready"}';
    exit;
}
require $autoload;

\Fonitas\Platform\Configuration\SitePaths::boot($siteRoot);
require \Fonitas\Platform\Configuration\SitePaths::packageRoot() . '/public/index.php';
