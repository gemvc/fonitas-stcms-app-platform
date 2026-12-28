<?php

declare(strict_types=1);

use Fonitas\Platform\Administration\AdminController;
use Fonitas\Platform\Apps\AppShowcaseController;
use Fonitas\Platform\Cms\CmsController;
use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Contact\ContactController;
use Fonitas\Platform\DeveloperBridge\CentralAppController;
use Fonitas\Platform\DeveloperBridge\CentralFinanceController;
use Fonitas\Platform\DeveloperBridge\CentralGrowthSupportController;
use Fonitas\Platform\DeveloperBridge\DeveloperBridgeController;
use Fonitas\Platform\Frontend\AppearanceController;
use Fonitas\Platform\Frontend\ThemeStudioController;
use Fonitas\Platform\Gallery\GalleryController;
use Fonitas\Platform\Help\HelpController;
use Fonitas\Platform\Marketing\MarketingController;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;
use Fonitas\Platform\Support\SupportController;
use Fonitas\Platform\Identity\IdentityController;
use Fonitas\Platform\CustomerDashboard\CommerceController;
use Fonitas\Platform\CustomerDashboard\LicenseController;
use Fonitas\Platform\Mail\MailConfiguration;
use Fonitas\Platform\Installation\InstallController;
use Fonitas\Platform\Installation\InstallWizard;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;
use Fonitas\Platform\Configuration\SitePaths;
use Fonitas\Platform\Website\AssetManifest;
use Fonitas\Platform\Website\HttpCache;
use Fonitas\Platform\Website\PlatformBootstrap;
use Fonitas\Platform\Website\PublicRouter;

if (!class_exists(SitePaths::class)) {
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        $autoload = dirname(__DIR__, 3) . '/autoload.php';
    }
    require $autoload;
}
if (!SitePaths::booted()) {
    SitePaths::boot(dirname(__DIR__));
}
$root = SitePaths::siteRoot();
if (PHP_SAPI === 'cli-server') {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_string($reqPath) && $reqPath !== '/' && !str_ends_with(strtolower($reqPath), '.php')) {
        $realPublic = realpath($root . '/public');
        $realFile = realpath($root . '/public' . $reqPath);
        if ($realPublic !== false && $realFile !== false
            && str_starts_with($realFile, $realPublic . DIRECTORY_SEPARATOR)
            && is_file($realFile)) {
            return false;
        }
    }
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Cache-Control: no-store');
foreach (HttpCache::securityHeaders() as $headerName => $headerValue) {
    header($headerName . ': ' . $headerValue);
}
if (InstallWizard::needed($root) || $path === '/install') {
    InstallController::handle($root);
    exit;
}
if ($method !== 'GET' && $method !== 'HEAD'
    && !($method === 'POST' && is_string($path) && (
        IdentityController::allowsPost($path)
        || CommerceController::allowsPost($path)
        || LicenseController::allowsPost($path)
        || AppearanceController::allowsPost($path)
        || ThemeStudioController::allowsPost($path)
        || AdminController::allowsPost($path)
        || AppShowcaseController::allowsPost($path)
        || GalleryController::allowsPost($path)
        || SupportController::allowsPost($path)
        || HelpController::allowsPost($path)
        || ContactController::allowsPost($path)
        || CmsController::allowsPost($path)
        || MarketingController::allowsPost($path)
        || DeveloperBridgeController::allowsPost($path)
        || CentralAppController::allowsPost($path)
        || CentralFinanceController::allowsPost($path)
        || CentralGrowthSupportController::allowsPost($path)
    ))) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
if ($path === '/health/live') {
    header('Content-Type: application/json');
    echo '{"status":"alive"}';
    exit;
}
try {
    Environment::load($root);
    RuntimeGate::assertHttpOrigin();
    RuntimeGate::assertAllowed($root);
    if ($path === '/') {
        $cookieLang = $_COOKIE['fonitas_lang'] ?? '';
        $redirectLang = in_array($cookieLang, ['en', 'de'], true)
            ? $cookieLang
            : Environment::value('DEFAULT_LANGUAGE', 'en');
        header('Location: /' . $redirectLang . '/');
        exit;
    }
    if ($path === '/health/ready') {
        MailConfiguration::load();
        $ready = in_array(PASSWORD_ARGON2ID, password_algos(), true) && AssetManifest::isReady($root) && (new Schema(MySqlConnection::open(), $root))->verifyIntegrity();
        header('Content-Type: application/json');
        http_response_code($ready ? 200 : 503);
        echo $ready ? '{"status":"ready"}' : '{"status":"not_ready"}';
        exit;
    }
    if (!AssetManifest::isReady($root)) {
        throw new RuntimeException('Built assets missing.');
    }
    $bootstrap = new \Gemvc\Stcms\Core\Bootstrap($root);
    $router = new PublicRouter($root, $bootstrap->getSupportedLanguages());
    // Environment::load() only permits STCMS_SESSION_COOKIE_SECURE=false on
    // loopback HTTP in FONITAS_ENV=development. STCMS's Application constructor
    // also checks $_ENV['APP_ENV']==='development' before disabling cookie_secure,
    // while Bootstrap::$config['APP_ENV'] stays 'production' for TemplateEngine.
    if (($_ENV['STCMS_SESSION_COOKIE_SECURE'] ?? 'true') === 'false'
        && Environment::value('FONITAS_ENV', 'production') === 'development') {
        $_ENV['APP_ENV'] = 'development';
    }
    try {
        $app = PlatformBootstrap::createApplication($root, $router);
    } finally {
        $_ENV['APP_ENV'] = 'production';
    }
    $app->run();
} catch (Throwable $error) {
    error_log('Fonitas bootstrap/readiness failed: ' . get_class($error));
    http_response_code(503);
    header('Content-Type: application/json');
    echo '{"status":"not_ready"}';
}
