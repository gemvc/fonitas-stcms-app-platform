<?php

declare(strict_types=1);

use Fonitas\Installer\BrowserSetup;
use Fonitas\Installer\SetupActivation;
use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Installation\{DatabaseConnection, Schema};
use Fonitas\Platform\Mail\{MailConfiguration, SmtpMailerFactory};

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/installer/ReleasePackage.php';
require $root . '/installer/BrowserSetup.php';
require $root . '/installer/SetupActivation.php';

$assertions = 0;
$assert = static function (bool $cond, string $msg) use (&$assertions): void {
    ++$assertions;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

// 1. Local origin detection
$assert(BrowserSetup::isLocalOrigin('http://localhost'), 'http://localhost allowed as local origin');
$assert(BrowserSetup::isLocalOrigin('http://localhost:8080'), 'http://localhost:8080 allowed as local origin');
$assert(BrowserSetup::isLocalOrigin('http://127.0.0.1:8000'), 'http://127.0.0.1:8000 allowed as local origin');
$assert(!BrowserSetup::isLocalOrigin('http://example.com'), 'remote HTTP rejected');
$assert(!BrowserSetup::isLocalOrigin('http://evil.localhost'), 'subdomain localhost rejected');
$assert(!BrowserSetup::isLocalOrigin('http://localhost:8080/sub'), 'path on localhost rejected');
$assert(!BrowserSetup::isLocalOrigin('https://localhost'), 'https://localhost is not http local origin');

// 2. BrowserSetup::settings() & hostAllowed() for both local trial & production HTTPS
$setupToken = str_repeat('a', 64);
$localConfig = BrowserSetup::settings([
    'origin' => 'http://localhost:8080',
    'release_base' => 'https://releases.fonitas.com/selfhosted/1.0.0',
    'version' => '1.0.0',
    'commit' => str_repeat('1', 40),
    'public_key' => str_repeat('2', 64),
    'setup_hash' => hash('sha256', $setupToken),
]);
$assert(BrowserSetup::hostAllowed($localConfig, ['HTTP_HOST' => 'localhost:8080', 'QUERY_STRING' => '']), 'local HTTP hostAllowed without HTTPS=on');
$assert(!BrowserSetup::hostAllowed($localConfig, ['HTTP_HOST' => 'localhost:9999', 'QUERY_STRING' => '']), 'wrong local port rejected');

$prodConfig = BrowserSetup::settings([
    'origin' => 'https://app.example.com',
    'release_base' => 'https://releases.fonitas.com/selfhosted/1.0.0',
    'version' => '1.0.0',
    'commit' => str_repeat('1', 40),
    'public_key' => str_repeat('2', 64),
    'setup_hash' => hash('sha256', $setupToken),
]);
$assert(!BrowserSetup::hostAllowed($prodConfig, ['HTTP_HOST' => 'app.example.com', 'QUERY_STRING' => '']), 'production HTTPS rejects missing HTTPS=on');
$assert(BrowserSetup::hostAllowed($prodConfig, ['HTTPS' => 'on', 'HTTP_HOST' => 'app.example.com', 'QUERY_STRING' => '']), 'production HTTPS passes with HTTPS=on');

// 3. SetupActivation::validForm() for sqlite, mysql, mariadb, pgsql
$baseForm = [
    'action' => 'activate',
    'setup_token' => $setupToken,
    'enrollment_key' => '',
    'db_driver' => 'sqlite',
    'db_host' => '',
    'db_port' => '',
    'db_name' => '',
    'db_user' => '',
    'db_password' => '',
    'migration_user' => '',
    'migration_password' => '',
    'db_ssl_ca' => '',
    'mail_from' => '',
    'mailer_dsn' => '',
];
$assert(SetupActivation::validForm($baseForm), 'SQLite form valid with blank server credentials and blank local mail');

$badDriver = $baseForm;
$badDriver['db_driver'] = 'oracle';
$assert(!SetupActivation::validForm($badDriver), 'unsupported db_driver rejected');

$pgForm = $baseForm;
$pgForm['db_driver'] = 'pgsql';
$pgForm['db_host'] = 'localhost';
$pgForm['db_port'] = '5432';
$pgForm['db_name'] = 'fonitas';
$pgForm['db_user'] = 'fonitas_runtime';
$pgForm['db_password'] = 'secret1';
$pgForm['migration_user'] = 'fonitas_migrator';
$pgForm['migration_password'] = 'secret2';
$pgForm['db_sslmode'] = 'require';
$assert(SetupActivation::validForm($pgForm), 'PostgreSQL form valid');

$badSslMode = $baseForm;
$badSslMode['db_driver'] = 'mysql';
$badSslMode['db_sslmode'] = 'require';
$assert(!SetupActivation::validForm($badSslMode), 'db_sslmode rejected for non-pgsql');

// 4. End-to-end local trial SQLite activation via SetupActivation::activate()
$tmpBase = realpath(sys_get_temp_dir()) . '/fonitas-inst-' . bin2hex(random_bytes(6));
$private = $tmpBase . '/private';
$stageDirName = 'release-' . str_repeat('b', 32);
$stageRoot = $private . '/' . $stageDirName;

mkdir($stageRoot . '/public/assets/build/.vite', 0700, true);
mkdir($stageRoot . '/public/assets/build/assets', 0700, true);
mkdir($stageRoot . '/pages/en', 0700, true);
mkdir($stageRoot . '/vendor', 0700, true);
chmod($private, 0700);
chmod($stageRoot, 0700);

// Minimal valid Vite manifest + built assets for AssetManifest::isReady()
file_put_contents($stageRoot . '/public/assets/build/assets/app.js', "console.log('ok');\n");
file_put_contents($stageRoot . '/public/assets/build/assets/app.css', "body{}\n");
file_put_contents($stageRoot . '/public/assets/build/.vite/manifest.json', json_encode([
    'assets/js/app.jsx' => ['file' => 'assets/app.js', 'css' => ['assets/app.css']],
], JSON_THROW_ON_ERROR));
file_put_contents($stageRoot . '/pages/en/index.twig', '<h1>Local Trial</h1>');
file_put_contents($stageRoot . '/vendor/autoload.php', "<?php require " . var_export($root . '/vendor/autoload.php', true) . ";\n");

// Setup lock & staged.json
$lockFile = $private . '/setup.lock';
touch($lockFile);
chmod($lockFile, 0600);
$stagedJson = json_encode([
    'format' => 1,
    'origin' => $localConfig['origin'],
    'version' => $localConfig['version'],
    'commit' => $localConfig['commit'],
    'sha256' => str_repeat('3', 64),
    'root' => $stageDirName,
], JSON_THROW_ON_ERROR) . "\n";
file_put_contents($private . '/staged.json', $stagedJson);
chmod($private . '/staged.json', 0600);

try {
    $publicDir = SetupActivation::activate($localConfig, $private, $baseForm);
    $assert($publicDir === $stageRoot . '/public', 'SQLite local trial activation returned public dir');
    $assert(is_file($stageRoot . '/.env'), '.env created');
    $assert((fileperms($stageRoot . '/.env') & 0777) === 0600, '.env has mode 0600');
    $assert(is_file($stageRoot . '/var/database.sqlite'), 'SQLite database file created');
    $assert(is_file($private . '/activated.json'), 'activated.json marker created');

    // Verify MailConfiguration + SmtpMailerFactory accept null://null in local trial mode
    $mailCfg = MailConfiguration::load();
    $assert($mailCfg->dsn === 'null://null', 'local trial defaulted to null://null mailer');
    $mailer = SmtpMailerFactory::create($mailCfg);
    $assert($mailer instanceof \Symfony\Component\Mailer\MailerInterface, 'SmtpMailerFactory builds NullTransport mailer');

    // Verify all 25 migrations are ready on the newly created SQLite database
    $pdo = DatabaseConnection::openSqlite($stageRoot . '/var/database.sqlite');
    $assert((new Schema($pdo, $stageRoot))->isReady(), 'SQLite database passes Schema::isReady()');

    // Replay must be rejected
    $replayRejected = false;
    try {
        SetupActivation::activate($localConfig, $private, $baseForm);
    } catch (RuntimeException $e) {
        $replayRejected = str_contains($e->getMessage(), 'already completed');
    }
    $assert($replayRejected, 'replay after activation rejected');

    // 5. Verify tools/build-installer.php generates a valid standalone install.php for http://localhost:8080
    $builtInstaller = $tmpBase . '/install.php';
    $cmd = sprintf(
        'printf %s | php %s %s %s %s %s %s %s',
        escapeshellarg($setupToken . "\n"),
        escapeshellarg($root . '/tools/build-installer.php'),
        escapeshellarg('http://localhost:8080'),
        escapeshellarg('https://releases.fonitas.com/selfhosted/1.0.0'),
        escapeshellarg('1.0.0'),
        escapeshellarg(str_repeat('1', 40)),
        escapeshellarg(str_repeat('2', 64)),
        escapeshellarg($builtInstaller),
    );
    exec($cmd, $out, $code);
    $assert($code === 0 && is_file($builtInstaller), 'build-installer.php succeeds for http://localhost:8080');
    exec('php -l ' . escapeshellarg($builtInstaller), $lintOut, $lintCode);
    $assert($lintCode === 0, 'generated install.php passes php -l');
} finally {
    DatabaseConnection::reset();
    $cleanup = static function (string $dir) use (&$cleanup): void {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . '/' . $item;
            if (is_dir($p) && !is_link($p)) {
                $cleanup($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    };
    $cleanup($tmpBase);
}

echo "Installer multi-DB & local trial unit tests passed ({$assertions} assertions).\n";
