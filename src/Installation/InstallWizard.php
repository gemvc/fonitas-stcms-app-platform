<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Configuration\PlatformVersion;
use Fonitas\Platform\Configuration\SitePaths;
use Fonitas\Platform\FonitasIntegration\Identifiers;
use Fonitas\Platform\Mail\MailConfiguration;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;
use RuntimeException;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;

/** Collects first-install settings and writes a private .env when none exists. */
final class InstallWizard
{
    public const PANEL_URL = 'https://developerpannel.fonitas.com/selfhosted';
    private const STEPS = ['welcome', 'site', 'fonitas', 'database', 'mail', 'review', 'done'];

    /** @var array<string, string> */
    private array $data = [
        'app_public_url' => '',
        'default_language' => 'en',
        'installation_id' => '',
        'local_trial' => '',
        'db_driver' => 'sqlite',
        'db_host' => 'localhost',
        'db_port' => '3306',
        'db_name' => 'fonitas',
        'db_user' => '',
        'db_password' => '',
        'db_ssl_ca' => '',
        'db_sslmode' => '',
        'mail_from' => '',
        'mailer_dsn' => '',
    ];
    private string $step = 'welcome';
    private string $error = '';

    public function __construct(private readonly string $root)
    {
    }

    public static function needed(string $root): bool
    {
        return !is_file($root . '/.env');
    }

    public function step(): string
    {
        return $this->step;
    }

    public function error(): string
    {
        return $this->error;
    }

    /** @return array<string, string> */
    public function data(): array
    {
        return $this->data;
    }

    /** @param array<string, mixed> $input */
    public function restore(array $input, string $step): void
    {
        foreach ($this->data as $key => $default) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $this->data[$key] = $input[$key];
            }
        }
        if (in_array($step, self::STEPS, true)) {
            $this->step = $step;
        }
    }

    public function bindRequestOrigin(string $origin): void
    {
        $origin = rtrim($origin, '/');
        if (!$this->validOrigin($origin)) {
            return;
        }
        if ($this->data['app_public_url'] === '' || $this->data['app_public_url'] !== $origin) {
            $this->data['app_public_url'] = $origin;
        }
        if ($this->isLocal() && $this->data['mailer_dsn'] === '') {
            $this->data['mail_from'] = $this->data['mail_from'] !== '' ? $this->data['mail_from'] : 'accounts@localhost.test';
            $this->data['mailer_dsn'] = 'null://null';
        }
    }

    public function back(): bool
    {
        $this->error = '';
        $previous = [
            'site' => 'welcome',
            'fonitas' => 'site',
            'database' => 'fonitas',
            'mail' => 'database',
            'review' => 'mail',
        ];
        if (!isset($previous[$this->step])) {
            return false;
        }
        $this->step = $previous[$this->step];
        return true;
    }

    /** @param array<string, mixed> $post */
    public function apply(array $post): bool
    {
        $this->error = '';
        $step = is_string($post['step'] ?? null) ? $post['step'] : '';
        if ($step !== $this->step) {
            $this->error = 'invalid';
            return false;
        }
        if ($step === 'welcome') {
            $this->step = 'site';
            return true;
        }
        if ($step === 'site') {
            $url = $this->clean($post['app_public_url'] ?? null);
            $lang = $this->clean($post['default_language'] ?? null);
            if ($url === null || !$this->validOrigin($url) || !in_array($lang, ['en', 'de'], true)) {
                $this->error = 'site';
                return false;
            }
            $this->data['app_public_url'] = $url;
            $this->data['default_language'] = $lang;
            $this->step = 'fonitas';
            return true;
        }
        if ($step === 'fonitas') {
            $id = strtolower($this->clean($post['installation_id'] ?? '') ?? '');
            $trial = ($post['local_trial'] ?? '') === '1' ? '1' : '';
            $local = $this->isLocal();
            if ($id !== '' && !Identifiers::uuid($id)) {
                $this->error = 'fonitas';
                return false;
            }
            if ($id === '' && !($local && $trial === '1')) {
                $this->error = 'fonitas';
                return false;
            }
            $this->data['installation_id'] = $id;
            $this->data['local_trial'] = $local && $id === '' ? '1' : '';
            $this->step = 'database';
            return true;
        }
        if ($step === 'database') {
            $driver = strtolower($this->clean($post['db_driver'] ?? '') ?? '');
            if (!in_array($driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
                $this->error = 'database';
                return false;
            }
            $this->data['db_driver'] = $driver;
            if ($driver !== 'sqlite') {
                foreach (['db_host', 'db_port', 'db_name', 'db_user', 'db_password'] as $field) {
                    $value = $this->clean($post[$field] ?? null);
                    if ($value === null || $value === '') {
                        $this->error = 'database';
                        return false;
                    }
                    $this->data[$field] = $value;
                }
                $this->data['db_ssl_ca'] = $this->clean($post['db_ssl_ca'] ?? '') ?? '';
                $this->data['db_sslmode'] = $this->clean($post['db_sslmode'] ?? '') ?? '';
            }
            $this->step = 'mail';
            return true;
        }
        if ($step === 'mail') {
            $from = $this->clean($post['mail_from'] ?? null);
            $dsn = $this->clean($post['mailer_dsn'] ?? null);
            if ($from === null || $dsn === null) {
                $this->error = 'mail';
                return false;
            }
            if ($this->placeholderMailer($dsn)) {
                $this->error = 'mail';
                return false;
            }
            try {
                MailConfiguration::fromSettings($this->data['app_public_url'], $from, $dsn, $this->isLocal());
            } catch (RuntimeException) {
                $this->error = 'mail';
                return false;
            }
            $this->data['mail_from'] = $from;
            $this->data['mailer_dsn'] = $dsn;
            $this->step = 'review';
            return true;
        }
        $this->error = 'invalid';
        return false;
    }

    public function write(): bool
    {
        $this->error = '';
        if (!self::needed($this->root) || $this->step !== 'review') {
            $this->error = 'write';
            return false;
        }
        $values = $this->envValues();
        $lines = '';
        foreach ($values as $key => $value) {
            $lines .= $key . '="' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value) . "\"\n";
        }
        $temp = tempnam($this->root, '.env-');
        $rootReal = realpath($this->root);
        if ($temp === false || $rootReal === false || realpath(dirname($temp)) !== $rootReal) {
            $this->error = 'write';
            return false;
        }
        try {
            if (!chmod($temp, 0600) || file_put_contents($temp, $lines, LOCK_EX) !== strlen($lines) || !link($temp, $this->root . '/.env')) {
                $this->error = 'write';
                return false;
            }
        } finally {
            @unlink($temp);
        }
        $licenseDir = $this->root . '/var/runtime-license';
        if (!is_dir($licenseDir)) {
            mkdir($licenseDir, 0700, true);
        }
        if ($this->data['db_driver'] === 'sqlite') {
            $sqlite = $this->root . '/var/database.sqlite';
            if (!is_file($sqlite)) {
                touch($sqlite);
                chmod($sqlite, 0600);
            }
        }
        try {
            Environment::load($this->root);
            RuntimeGate::assertAllowed($this->root);
            $schema = new Schema(MySqlConnection::open(), $this->root);
            $schema->install();
            if (!$schema->isReady()) {
                throw new RuntimeException('Installation verification failed.');
            }
        } catch (\Throwable) {
            $this->error = 'schema';
            $this->step = 'done';
            return true;
        }
        $this->step = 'done';
        return true;
    }

    public function render(string $lang, string $csrf = ''): string
    {
        $loader = new FilesystemLoader(SitePaths::loaderPaths());
        $twig = new TwigEnvironment($loader, ['autoescape' => 'html']);
        $css = '';
        $js = '';
        $build = SitePaths::assetsBuildDir();
        $manifestPath = $build . '/.vite/manifest.json';
        if (is_readable($manifestPath)) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            $entry = is_array($manifest) ? ($manifest['assets/js/app.jsx'] ?? null) : null;
            if (is_array($entry) && is_string($entry['file'] ?? null)) {
                $js = '/assets/build/' . $entry['file'];
                $cssFile = $entry['css'][0] ?? null;
                if (is_string($cssFile)) {
                    $css = '/assets/build/' . $cssFile;
                }
            }
        }
        return $twig->render('install.twig', [
            'lang' => $lang === 'de' ? 'de' : 'en',
            'step' => $this->step,
            'error' => $this->error,
            'data' => $this->data,
            'panel_url' => self::PANEL_URL,
            'local' => $this->isLocal() || $this->data['app_public_url'] === '',
            'css' => $css,
            'js' => $js,
            'csrf' => $csrf,
            'platform_version' => PlatformVersion::current(),
        ]);
    }

    /** @return array<string, string> */
    private function envValues(): array
    {
        $local = $this->isLocal();
        $values = [
            'FONITAS_ENV' => $local ? 'development' : 'production',
            'APP_ENV' => 'production',
            'DEFAULT_LANGUAGE' => $this->data['default_language'],
            'API_BASE_URL' => 'https://api.fonitas.com/api/v1',
            'STCMS_AUTH_ENABLED' => 'false',
            'STCMS_SESSION_COOKIE_SECURE' => $local ? 'false' : 'true',
            'APP_PUBLIC_URL' => $this->data['app_public_url'],
            'DB_DRIVER' => $this->data['db_driver'],
            'MAIL_FROM' => $this->data['mail_from'],
            'MAILER_DSN' => $this->data['mailer_dsn'],
            'FONITAS_RUNTIME_LICENSE_DIR' => 'var/runtime-license',
            'FONITAS_SELFHOSTED_FIXTURE' => $local ? 'true' : 'false',
        ];
        if ($this->data['db_driver'] === 'sqlite') {
            $values['DB_PATH'] = 'var/database.sqlite';
        } else {
            $values['DB_HOST'] = $this->data['db_host'];
            $values['DB_PORT'] = $this->data['db_port'];
            $values['DB_NAME'] = $this->data['db_name'];
            $values['DB_USER'] = $this->data['db_user'];
            $values['DB_PASSWORD'] = $this->data['db_password'];
            if ($this->data['db_driver'] === 'pgsql') {
                $values['DB_SSLMODE'] = $this->data['db_sslmode'];
            } else {
                $values['DB_SSL_CA'] = $this->data['db_ssl_ca'];
            }
        }
        if ($this->data['installation_id'] !== '') {
            $values['FONITAS_INSTALLATION_ID'] = $this->data['installation_id'];
            $values['FONITAS_LICENSE_PROTOCOL'] = 'web_v1';
            $values['FONITAS_WEB_ISSUER'] = 'https://web-license.fonitas.com';
        }
        return $values;
    }

    private function isLocal(): bool
    {
        return preg_match('#\Ahttp://(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z#', $this->data['app_public_url']) === 1;
    }

    private function validOrigin(string $url): bool
    {
        if (preg_match('#\Ahttp://(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z#', $url) === 1) {
            return true;
        }
        $parts = parse_url($url);
        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && is_string($parts['host'] ?? null) && $parts['host'] !== ''
            && !isset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])
            && (($parts['path'] ?? '') === '' || ($parts['path'] ?? '') === '/');
    }

    private function placeholderMailer(string $dsn): bool
    {
        return str_contains($dsn, 'USERNAME') || str_contains($dsn, 'PASSWORD') || str_contains($dsn, 'smtp.your-domain.com') || str_contains($dsn, 'smtp.example.com');
    }

    private function clean(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return null;
        }
        return trim($value);
    }
}
