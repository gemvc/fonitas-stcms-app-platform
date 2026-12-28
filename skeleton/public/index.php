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

// PHP's built-in server only serves an existing file when this router script
// returns false. A nested require of the package front controller cannot do that.
if (PHP_SAPI === 'cli-server') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_string($reqPath) && $reqPath !== '/' && !str_ends_with(strtolower($reqPath), '.php')) {
        $realPublic = realpath($siteRoot . '/public');
        $realFile = realpath($siteRoot . '/public' . $reqPath);
        if ($realPublic !== false && $realFile !== false
            && str_starts_with($realFile, $realPublic . DIRECTORY_SEPARATOR)
            && is_file($realFile)) {
            return false;
        }
    }
}

require \Fonitas\Platform\Configuration\SitePaths::packageRoot() . '/public/index.php';
