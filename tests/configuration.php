<?php

declare(strict_types=1);

use Fonitas\Platform\Configuration\Environment;
use Gemvc\Stcms\Core\Bootstrap;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = sys_get_temp_dir() . '/fonitas-config-' . bin2hex(random_bytes(8));
mkdir($root . '/pages/en', 0700, true);
file_put_contents($root . '/pages/en/index.twig', 'test');
file_put_contents($root . '/.env', "APP_ENV=development\nSTCMS_AUTH_ENABLED=true\nSTCMS_SESSION_COOKIE_SECURE=false\nAPI_BASE_URL=http://ignored.invalid\nDEFAULT_LANGUAGE=de\n");
try {
    putenv('APP_ENV=production');
    putenv('STCMS_AUTH_ENABLED=false');
    putenv('STCMS_SESSION_COOKIE_SECURE=true');
    putenv('API_BASE_URL=https://api.example.test');
    putenv('DEFAULT_LANGUAGE=en');
    $_SERVER['REQUEST_URI'] = '/en/';
    Environment::load($root);
    $bootstrap = new Bootstrap($root);
    if ($bootstrap->getConfigValue('APP_ENV') !== 'production'
        || $bootstrap->getConfigValue('API_BASE_URL') !== 'https://api.example.test'
        || $bootstrap->getConfigValue('DEFAULT_LANGUAGE') !== 'en'
        || $_ENV['STCMS_AUTH_ENABLED'] !== 'false'
        || $_ENV['STCMS_SESSION_COOKIE_SECURE'] !== 'true') {
        throw new RuntimeException('Process configuration overridden.');
    }
    echo "Configuration precedence passed.\n";
} finally {
    unlink($root . '/pages/en/index.twig');
    unlink($root . '/.env');
    rmdir($root . '/pages/en');
    rmdir($root . '/pages');
    rmdir($root);
}
