<?php
declare(strict_types=1);

namespace Fonitas\Installer;

/** Dedicated first-install transaction. Only BrowserSetup's authorized action calls this in production. */
final class SetupActivation
{
    public const FIELDS = ['action', 'setup_token', 'enrollment_key', 'db_host', 'db_port', 'db_name',
        'db_user', 'db_password', 'migration_user', 'migration_password', 'db_ssl_ca', 'mail_from', 'mailer_dsn'];
    public const OPTIONAL_FIELDS = ['installation_id', 'web_issuer', 'db_driver', 'db_sslmode'];
    private const SUPPORTED_DRIVERS = ['mysql', 'mariadb', 'sqlite', 'pgsql'];

    public static function validForm(#[\SensitiveParameter] array $form): bool
    {
        $keys = array_keys($form);
        $allowed = array_merge(self::FIELDS, self::OPTIONAL_FIELDS);
        if (array_diff(self::FIELDS, $keys) !== [] || array_diff($keys, $allowed) !== [] || ($form['action'] ?? '') !== 'activate') {
            return false;
        }
        foreach ($form as $value) {
            if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                return false;
            }
        }
        $driver = strtolower(trim($form['db_driver'] ?? 'mysql'));
        if ($driver === '') {
            $driver = 'mysql';
        }
        if (!in_array($driver, self::SUPPORTED_DRIVERS, true)) {
            return false;
        }
        $sslmode = $form['db_sslmode'] ?? '';
        if (!in_array($sslmode, ['', 'disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
            return false;
        }
        if ($driver !== 'pgsql' && $sslmode !== '') {
            return false;
        }
        $installationId = $form['installation_id'] ?? '';
        $webIssuer = $form['web_issuer'] ?? '';
        $isWebV1 = $installationId !== '';
        if ($isWebV1) {
            if (preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $installationId) !== 1) {
                return false;
            }
            if ($webIssuer !== '') {
                $parts = parse_url($webIssuer);
                if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
                    || !is_string($parts['host'] ?? null) || $parts['host'] === ''
                    || isset($parts['port'], $parts['user'], $parts['pass'], $parts['path'], $parts['query'], $parts['fragment'])) {
                    return false;
                }
            }
            $validKey = $form['enrollment_key'] === '' || (trim($form['enrollment_key']) !== '' && strlen($form['enrollment_key']) <= 256);
        } else {
            if ($webIssuer !== '') {
                return false;
            }
            $validKey = $form['enrollment_key'] === '' || preg_match('/\Afsh_e_[0-9a-f]{64}\z/', $form['enrollment_key']) === 1;
        }
        if (!$validKey) {
            return false;
        }
        if ($form['mail_from'] !== '' && filter_var($form['mail_from'], FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        if ($driver === 'sqlite') {
            return true;
        }

        return preg_match('/\A[a-zA-Z0-9.-]+\z/', $form['db_host']) === 1
            && preg_match('/\A[0-9]{1,5}\z/', $form['db_port']) === 1
            && (int) $form['db_port'] > 0 && (int) $form['db_port'] <= 65535
            && preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $form['db_name']) === 1
            && $form['db_user'] !== '' && $form['migration_user'] !== ''
            && strcasecmp($form['db_user'], $form['migration_user']) !== 0
            && strcasecmp($form['db_user'], 'root') !== 0 && strcasecmp($form['migration_user'], 'root') !== 0
            && $form['db_password'] !== '' && $form['migration_password'] !== '';
    }

    private static function readPrivate(string $path): ?string
    {
        if (is_link($path)) {
            throw new \RuntimeException('Unexpected private symlink.');
        }
        if (!file_exists($path)) {
            return null;
        }
        if (!is_file($path) || (fileperms($path) & 0777) !== 0600 || filesize($path) > 32768) {
            throw new \RuntimeException('Invalid private setup state.');
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new \RuntimeException('Cannot read private setup state.');
        }
        return $contents;
    }

    /** Atomic, exclusive publication: never replace operator configuration or a previous setup marker. */
    private static function createPrivate(string $path, #[\SensitiveParameter] string $contents): void
    {
        $temp = tempnam(dirname($path), '.setup-');
        if ($temp === false || dirname($temp) !== dirname($path)) {
            throw new \RuntimeException('Cannot create private setup file.');
        }
        try {
            if (!chmod($temp, 0600) || file_put_contents($temp, $contents, LOCK_EX) !== strlen($contents)
                || !link($temp, $path)) {
                throw new \RuntimeException('Cannot publish private setup file.');
            }
        } finally {
            unlink($temp);
        }
    }

    private static function json(string $path): ?array
    {
        $contents = self::readPrivate($path);
        if ($contents === null) {
            return null;
        }
        $value = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new \RuntimeException('Invalid setup record.');
        }
        return $value;
    }

    private static function record(string $path, array $data): void
    {
        self::createPrivate($path, json_encode($data, JSON_THROW_ON_ERROR) . "\n");
    }

    private static function ensureDirectory(string $path): void
    {
        if (!file_exists($path) && !mkdir($path, 0700)) {
            throw new \RuntimeException('Cannot create private application directory.');
        }
        if (is_link($path) || realpath($path) !== $path || !is_dir($path)
            || (fileperms($path) & 0777) !== 0700 || !is_writable($path)) {
            throw new \RuntimeException('Invalid private application directory.');
        }
    }

    private static function root(array $config, string $private): string
    {
        $marker = self::json($private . '/staged.json');
        if ($marker === null || ($marker['format'] ?? null) !== 1
            || ($marker['origin'] ?? null) !== $config['origin'] || ($marker['version'] ?? null) !== $config['version']
            || ($marker['commit'] ?? null) !== $config['commit']
            || !is_string($marker['sha256'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $marker['sha256'])
            || !is_string($marker['root'] ?? null) || !preg_match('/\Arelease-[0-9a-f]{32}\z/', $marker['root'])) {
            throw new \RuntimeException('No matching verified release stage.');
        }
        $root = $private . '/' . $marker['root'];
        if (!is_dir($root)) {
            throw new \RuntimeException('Verified release directory missing.');
        }
        self::ensureDirectory($root);
        if (!is_file($root . '/vendor/autoload.php') || !is_dir($root . '/public')) {
            throw new \RuntimeException('Verified release stage incomplete.');
        }
        return $root;
    }

    private static function dotenv(#[\SensitiveParameter] array $values): string
    {
        $lines = '';
        foreach ($values as $key => $value) {
            // Validate round-trip against the exact released Symfony Dotenv parser.
            $lines .= $key . '="' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value) . "\"\n";
        }
        if ((new \Symfony\Component\Dotenv\Dotenv())->parse($lines) !== $values) {
            throw new \RuntimeException('Configuration cannot be encoded safely.');
        }
        return $lines;
    }

    private static function driverFromForm(array $form): string
    {
        $driver = strtolower(trim($form['db_driver'] ?? 'mysql'));
        return $driver === '' ? 'mysql' : $driver;
    }

    private static function configuration(array $config, string $root, #[\SensitiveParameter] array $form): array
    {
        if (!self::validForm($form)) {
            throw new \RuntimeException('Invalid setup configuration.');
        }
        $driver = self::driverFromForm($form);
        $isLocal = BrowserSetup::isLocalOrigin($config['origin']);
        $mailFrom = $form['mail_from'] !== '' ? $form['mail_from'] : ($isLocal ? 'accounts@localhost.test' : '');
        $mailerDsn = $form['mailer_dsn'] !== '' ? $form['mailer_dsn'] : ($isLocal ? 'null://null' : '');
        if ($mailFrom === '' || $mailerDsn === '') {
            throw new \RuntimeException('Invalid SMTP configuration.');
        }

        $hasLicenseInput = ($form['installation_id'] ?? '') !== '' || $form['enrollment_key'] !== '';
        $values = [
            'FONITAS_ENV' => $isLocal ? 'development' : 'production',
            'APP_ENV' => 'production',
            'DEFAULT_LANGUAGE' => 'en',
            'API_BASE_URL' => 'https://api.fonitas.com/api/v1',
            'STCMS_AUTH_ENABLED' => 'false',
            'STCMS_SESSION_COOKIE_SECURE' => $isLocal ? 'false' : 'true',
            'FONITAS_SELFHOSTED_FIXTURE' => ($isLocal && !$hasLicenseInput) ? 'true' : 'false',
            'APP_PUBLIC_URL' => $config['origin'],
            'DB_DRIVER' => $driver,
        ];

        if ($driver === 'sqlite') {
            $values['DB_PATH'] = 'var/database.sqlite';
        } elseif ($driver === 'pgsql') {
            $values['DB_HOST'] = $form['db_host'];
            $values['DB_PORT'] = $form['db_port'];
            $values['DB_NAME'] = $form['db_name'];
            $values['DB_USER'] = $form['db_user'];
            $values['DB_PASSWORD'] = $form['db_password'];
            $values['DB_SSLMODE'] = $form['db_sslmode'] ?? '';
        } else {
            $ca = $form['db_ssl_ca'];
            if (!$isLocal && $form['db_host'] !== 'localhost') {
                if ($ca === '' || !str_starts_with($ca, '/') || realpath($ca) !== $ca
                    || !is_file($ca) || !is_readable($ca)) {
                    throw new \RuntimeException('Remote MySQL requires a local trusted CA file.');
                }
            } elseif ($form['db_host'] === 'localhost' && $ca !== '') {
                throw new \RuntimeException('Clear CA path for Unix socket connection.');
            }
            $values['DB_HOST'] = $form['db_host'];
            $values['DB_PORT'] = $form['db_port'];
            $values['DB_NAME'] = $form['db_name'];
            $values['DB_USER'] = $form['db_user'];
            $values['DB_PASSWORD'] = $form['db_password'];
            $values['DB_SSL_CA'] = $ca;
            if ($driver === 'mariadb') {
                $values['DB_COLLATION'] = 'utf8mb4_unicode_ci';
            }
        }

        $values['MAIL_FROM'] = $mailFrom;
        $values['MAILER_DSN'] = $mailerDsn;
        $values['FONITAS_RUNTIME_LICENSE_DIR'] = 'var/runtime-license';
        $values['FONITAS_BINDING_FILE'] = 'var/fonitas-binding.json';

        if (($form['installation_id'] ?? '') !== '') {
            $values['FONITAS_LICENSE_PROTOCOL'] = 'web_v1';
            $values['FONITAS_INSTALLATION_ID'] = $form['installation_id'];
            if (($form['web_issuer'] ?? '') !== '') {
                $values['FONITAS_WEB_ISSUER'] = $form['web_issuer'];
            }
        }
        return $values;
    }

    private static function identity(\PDO $pdo, string $driver): array
    {
        if ($driver === 'sqlite') {
            return [
                'server_id' => 'sqlite',
                'db_name' => 'main',
                'account' => 'sqlite',
                'version' => (string) $pdo->query('SELECT sqlite_version()')->fetchColumn(),
            ];
        }
        if ($driver === 'pgsql') {
            $identity = $pdo->query('SELECT current_database() AS db_name, current_user AS account, version() AS version')
                ->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($identity) || !is_string($identity['db_name'] ?? null) || !is_string($identity['account'] ?? null)) {
                throw new \RuntimeException('Dedicated PostgreSQL accounts required.');
            }
            $identity['server_id'] = 'pgsql:' . $identity['db_name'];
            return $identity;
        }
        $identity = $pdo->query('SELECT @@server_uuid AS server_id, DATABASE() AS db_name, CURRENT_USER() AS account, VERSION() AS version')
            ->fetch(\PDO::FETCH_ASSOC);
        $version = is_array($identity) ? (string) ($identity['version'] ?? '') : '';
        $validVersion = $driver === 'mariadb'
            ? (stripos($version, 'mariadb') !== false || preg_match('/\A(?:10\.[6-9]|1[1-9]\.)/', $version) === 1)
            : preg_match('/\A8\.4\./', $version) === 1;
        if (!is_array($identity) || !$validVersion
            || !is_string($identity['server_id'] ?? null) || $identity['server_id'] === ''
            || !is_string($identity['db_name'] ?? null) || !is_string($identity['account'] ?? null)
            || str_starts_with(strtolower($identity['account']), 'root@')) {
            throw new \RuntimeException($driver === 'mariadb' ? 'Dedicated MariaDB accounts required.' : 'Dedicated MySQL 8.4 accounts required.');
        }
        return $identity;
    }

    /** @return list<string> */
    private static function listTables(\PDO $db, string $driver): array
    {
        if ($driver === 'sqlite') {
            $rows = $db->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'")->fetchAll(\PDO::FETCH_COLUMN);
            return array_map('strval', $rows ?: []);
        }
        if ($driver === 'pgsql') {
            $rows = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema()")->fetchAll(\PDO::FETCH_COLUMN);
            return array_map('strval', $rows ?: []);
        }
        $tables = $db->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM);
        if (array_filter($tables, static fn ($row) => $row[1] !== 'BASE TABLE') !== []) {
            throw new \RuntimeException('Database contains unrelated objects.');
        }
        return array_map('strval', array_column($tables, 0));
    }

    /** Matching DB reservation is required before resuming any migration in a nonempty schema. */
    private static function reservation(\PDO $db, string $driver, string $id, bool $create): void
    {
        $names = self::listTables($db, $driver);
        $allowed = ['platform_setup_reservation', 'platform_schema_migrations', 'platform_installation',
            'identity_users', 'identity_tokens', 'identity_rate_limits', 'identity_mail_jobs',
            'commerce_checkout_attempts', 'oem_purchase_grants', 'admin_site_settings', 'gallery_items',
            'support_tickets', 'support_messages', 'support_mail_jobs', 'help_articles',
            'contact_messages', 'contact_mail_jobs', 'cms_pages', 'site_appearance',
            'app_showcases', 'app_releases', 'marketing_email_templates',
            'marketing_campaigns', 'marketing_mail_jobs', 'marketing_unsubscribes'];
        if (array_diff($names, $allowed) !== []) {
            throw new \RuntimeException('Database contains unrelated objects.');
        }
        if (!in_array('platform_setup_reservation', $names, true)) {
            if ($names !== []) {
                throw new \RuntimeException('Database already belongs to another installation.');
            }
            if (!$create) {
                return;
            }
            $ddl = ($driver === 'mysql' || $driver === 'mariadb')
                ? 'CREATE TABLE platform_setup_reservation (id CHAR(32) NOT NULL PRIMARY KEY) ENGINE=InnoDB'
                : 'CREATE TABLE platform_setup_reservation (id CHAR(32) NOT NULL PRIMARY KEY)';
            $db->exec($ddl);
        }
        $rows = $db->query('SELECT id FROM platform_setup_reservation')->fetchAll(\PDO::FETCH_COLUMN);
        if ($rows === [] && array_diff($names, ['platform_setup_reservation']) === []) {
            if (!$create) {
                return;
            }
            $stmt = $db->prepare('INSERT INTO platform_setup_reservation (id) VALUES (?)');
            $stmt->execute([$id]);
            return;
        }
        if ($rows !== [$id]) {
            throw new \RuntimeException('Database reservation does not match this setup.');
        }
    }

    /** The optional factory is solely for offline test injection; never taken from HTTP or generated settings. */
    public static function activate(array $config, string $private, #[\SensitiveParameter] array $form, ?\Closure $managerFactory = null): string
    {
        BrowserSetup::settings($config);
        if (!self::validForm($form) || !hash_equals($config['setup_hash'], hash('sha256', $form['setup_token'])) || realpath($private) !== $private || !is_dir($private)
            || (fileperms($private) & 0777) !== 0700 || is_link($private)) {
            throw new \RuntimeException('Invalid setup state.');
        }
        $lockPath = $private . '/setup.lock';
        if (is_link($lockPath) || !is_file($lockPath) || (fileperms($lockPath) & 0777) !== 0600) {
            throw new \RuntimeException('Missing private setup lock.');
        }
        $lock = fopen($lockPath, 'r+b');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open setup lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB) || self::readPrivate($private . '/activated.json') !== null) {
                throw new \RuntimeException('Setup already completed or running.');
            }
            $root = self::root($config, $private);
            require_once $root . '/vendor/autoload.php';
            $values = self::configuration($config, $root, $form);
            // Do not silently override administrator/server settings or let a fixture bypass run in production.
            foreach ($values as $name => $value) {
                $process = getenv($name);
                if ($process !== false && $process !== $value) {
                    throw new \RuntimeException('Conflicting process configuration.');
                }
            }
            $driver = self::driverFromForm($form);
            $isLocal = BrowserSetup::isLocalOrigin($config['origin']);
            \Fonitas\Platform\Mail\MailConfiguration::fromSettings($config['origin'], $values['MAIL_FROM'], $values['MAILER_DSN'], $isLocal);
            $env = self::dotenv($values);
            $previous = self::readPrivate($root . '/.env');
            if ($previous !== null && !hash_equals($previous, $env)) {
                throw new \RuntimeException('Existing configuration cannot be overwritten by setup.');
            }

            self::ensureDirectory($root . '/var');
            self::ensureDirectory($root . '/var/runtime-license');

            if ($driver === 'sqlite') {
                $dbPath = \Fonitas\Platform\Configuration\Environment::resolvePath($root, $values['DB_PATH']);
                if (!file_exists($dbPath)) {
                    $old = umask(0077);
                    try {
                        $fh = fopen($dbPath, 'xb');
                        if ($fh === false) {
                            throw new \RuntimeException('Cannot create SQLite database.');
                        }
                        fclose($fh);
                        chmod($dbPath, 0600);
                    } finally {
                        umask($old);
                    }
                }
                $runtime = \Fonitas\Platform\Installation\DatabaseConnection::openSqlite($dbPath);
                $migrator = $runtime;
            } elseif ($driver === 'pgsql') {
                $openPg = static fn (string $user, #[\SensitiveParameter] string $password): \PDO =>
                    \Fonitas\Platform\Installation\DatabaseConnection::openPgsql(
                        $values['DB_HOST'], $values['DB_PORT'], $values['DB_NAME'],
                        $user, $password, $values['DB_SSLMODE'], $values['FONITAS_ENV']
                    );
                $runtime = $openPg($values['DB_USER'], $values['DB_PASSWORD']);
                $migrator = $openPg($form['migration_user'], $form['migration_password']);
            } else {
                $open = static fn (string $user, #[\SensitiveParameter] string $password): \PDO =>
                    \Fonitas\Platform\Installation\DatabaseConnection::openMysql(
                        $values['DB_HOST'], $values['DB_PORT'], $values['DB_NAME'],
                        $user, $password, $values['DB_SSL_CA'], $values['FONITAS_ENV'],
                        $values['DB_COLLATION'] ?? 'utf8mb4_0900_ai_ci'
                    );
                $runtime = $open($values['DB_USER'], $values['DB_PASSWORD']);
                $migrator = $open($form['migration_user'], $form['migration_password']);
            }

            $runtimeId = self::identity($runtime, $driver);
            $migrationId = self::identity($migrator, $driver);
            if ($driver !== 'sqlite' && ($runtimeId['server_id'] !== $migrationId['server_id'] || $runtimeId['db_name'] !== $migrationId['db_name']
                || $runtimeId['account'] === $migrationId['account'] || $runtimeId['db_name'] !== $values['DB_NAME'])) {
                throw new \RuntimeException('Separate runtime and migration accounts on the same database required.');
            }

            $lockName = 'fonitas:' . substr(hash('sha256', $migrationId['db_name']), 0, 48);
            if ($driver === 'mysql' || $driver === 'mariadb') {
                $dbLock = $migrator->prepare('SELECT GET_LOCK(?, 10)');
                $dbLock->execute([$lockName]);
                if ((int) $dbLock->fetchColumn() !== 1) {
                    throw new \RuntimeException('Cannot reserve database.');
                }
            } elseif ($driver === 'pgsql') {
                $dbLock = $migrator->prepare('SELECT pg_try_advisory_lock(hashtext(?))');
                $dbLock->execute([$lockName]);
                if (!$dbLock->fetchColumn()) {
                    throw new \RuntimeException('Cannot reserve database.');
                }
            }
            try {
                $path = $private . '/activation.json';
                $state = self::json($path);
                if ($state === null) {
                    if (self::listTables($migrator, $driver) !== []) {
                        throw new \RuntimeException('Initial setup requires a new empty database.');
                    }
                    $state = ['id' => bin2hex(random_bytes(16)), 'root' => basename($root),
                        'server' => $migrationId['server_id'], 'database' => $migrationId['db_name'], 'config_hash' => hash('sha256', $env)];
                } elseif (!is_string($state['id'] ?? null) || !preg_match('/\A[0-9a-f]{32}\z/', $state['id'])
                    || ($state['root'] ?? null) !== basename($root) || ($state['server'] ?? null) !== $migrationId['server_id']
                    || ($state['database'] ?? null) !== $migrationId['db_name'] || ($state['config_hash'] ?? null) !== hash('sha256', $env)) {
                    throw new \RuntimeException('Setup cannot switch database or configuration during recovery.');
                }
                self::reservation($migrator, $driver, $state['id'], false);
                if ($previous === null) {
                    self::createPrivate($root . '/.env', $env);
                }
                \Fonitas\Platform\Configuration\Environment::load($root);
                foreach ($values as $name => $value) {
                    if (\Fonitas\Platform\Configuration\Environment::value($name) !== $value) {
                        throw new \RuntimeException('Effective configuration differs from setup.');
                    }
                }
                \Fonitas\Platform\Mail\MailConfiguration::load();
                if (!\Fonitas\Platform\Website\AssetManifest::isReady($root)) {
                    throw new \RuntimeException('Release assets missing.');
                }
                if (!file_exists($path)) {
                    self::record($path, $state);
                }
                $useFixture = ($values['FONITAS_SELFHOSTED_FIXTURE'] ?? 'false') === 'true' && $isLocal && $managerFactory === null;
                $manager = null;
                if (!$useFixture) {
                    $manager = $managerFactory === null
                        ? \Fonitas\Platform\RuntimeLicense\RuntimeGate::manager($root)
                        : $managerFactory($root, $config['origin']);
                    if (!$manager instanceof \Fonitas\Platform\RuntimeLicense\RuntimeLicense) {
                        throw new \RuntimeException('Invalid runtime manager.');
                    }
                    if (!$manager->check(time(), true)) {
                        $store = new \Fonitas\Platform\RuntimeLicense\StateStore($root, $root . '/var/runtime-license');
                        $licenseState = $store->locked(fn () => $store->read());
                        if (($licenseState !== null && !$licenseState['pending']) || $form['enrollment_key'] === ''
                            || !$manager->enroll($form['enrollment_key'], time())) {
                            throw new \RuntimeException('Runtime license enrollment or recovery failed.');
                        }
                    }
                    if (!$manager->check(time())) {
                        throw new \RuntimeException('Valid runtime license required before migrations.');
                    }
                }
                self::reservation($migrator, $driver, $state['id'], true);
                (new \Fonitas\Platform\Installation\Schema($migrator, $root))->install();
                if (!(new \Fonitas\Platform\Installation\Schema($runtime, $root))->isReady()
                    || ($manager !== null && !$manager->check(time()))) {
                    throw new \RuntimeException('Application readiness verification failed.');
                }
                self::record($private . '/activated.json', ['format' => 1, 'root' => basename($root),
                    'origin' => $config['origin'], 'version' => $config['version'], 'commit' => $config['commit']]);
                return $root . '/public';
            } finally {
                if ($driver === 'mysql' || $driver === 'mariadb') {
                    $release = $migrator->prepare('SELECT RELEASE_LOCK(?)');
                    $release->execute([$lockName]);
                } elseif ($driver === 'pgsql') {
                    $release = $migrator->prepare('SELECT pg_advisory_unlock(hashtext(?))');
                    $release->execute([$lockName]);
                }
            }
        } finally {
            fclose($lock);
        }
    }
}
