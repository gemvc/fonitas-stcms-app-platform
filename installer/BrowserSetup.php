<?php
declare(strict_types=1);

namespace Fonitas\Installer;

/** A generated bootstrap is pinned to one origin, one release and one setup authorization. */
final class BrowserSetup
{
    /** Strictly build-time settings. No URL, directory, key or release comes from a form. */
    public static function settings(array $config): array
    {
        if (array_keys($config) !== ['origin', 'release_base', 'version', 'commit', 'public_key', 'setup_hash']
            || (!self::httpsUrl($config['origin'], true) && !self::isLocalOrigin($config['origin']))
            || !self::httpsUrl($config['release_base'], false)
            || !is_string($config['version']) || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[a-zA-Z0-9.-]+)?\z/', $config['version'])
            || !is_string($config['commit']) || !preg_match('/\A[0-9a-f]{40}\z/', $config['commit'])
            || !is_string($config['public_key']) || !preg_match('/\A[0-9a-f]{64}\z/', $config['public_key'])
            || !is_string($config['setup_hash']) || !preg_match('/\A[0-9a-f]{64}\z/', $config['setup_hash'])) {
            throw new \RuntimeException('Invalid installer configuration.');
        }
        return $config;
    }

    /** Loopback HTTP origins are permitted exclusively for local developer trial installs (XAMPP/MAMP/Mac). */
    public static function isLocalOrigin(mixed $url): bool
    {
        if (!is_string($url) || strlen($url) > 128 || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'http'
            || !in_array($parts['host'] ?? '', ['localhost', '127.0.0.1'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '') {
            return false;
        }
        $port = $parts['port'] ?? 80;
        if ($port < 1 || $port > 65535) {
            return false;
        }
        return $url === 'http://' . $parts['host'] . ($port === 80 ? '' : ':' . $port);
    }

    private static function httpsUrl(mixed $url, bool $origin): bool
    {
        if (!is_string($url) || strlen($url) > 1024 || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !preg_match('/\A[a-z0-9.-]+\z/', $parts['host'] ?? '')) {
            return false;
        }
        $port = $parts['port'] ?? 443;
        $path = $parts['path'] ?? '';
        if ($port < 1 || $port > 65535 || ($origin && $path !== '')
            || (!$origin && !preg_match('#\A(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*\z#', $path))) {
            return false;
        }
        return $url === 'https://' . $parts['host'] . ($port === 443 ? '' : ':' . $port) . $path;
    }

    public static function hostAllowed(array $config, array $server): bool
    {
        if (self::isLocalOrigin($config['origin'])) {
            return strtolower((string) ($server['HTTP_HOST'] ?? '')) === substr($config['origin'], 7)
                && ($server['QUERY_STRING'] ?? '') === '';
        }
        return ($server['HTTPS'] ?? '') === 'on'
            && strtolower((string) ($server['HTTP_HOST'] ?? '')) === substr($config['origin'], 8)
            && ($server['QUERY_STRING'] ?? '') === '';
    }

    private static function isHostCheck(array $post): bool
    {
        return count($post) === 2 && ($post['action'] ?? null) === 'check-host'
            && array_key_exists('setup_token', $post);
    }

    public static function authorized(array $config, array $server, #[\SensitiveParameter] array $post): bool
    {
        $token = $post['setup_token'] ?? null;
        return self::hostAllowed($config, $server) && ($server['REQUEST_METHOD'] ?? '') === 'POST'
            && ($server['HTTP_ORIGIN'] ?? '') === $config['origin']
            && strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''), 2)[0])) === 'application/x-www-form-urlencoded'
            && (count($post) === 1 || self::isHostCheck($post) || SetupActivation::validForm($post)) && is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token)
            && hash_equals($config['setup_hash'], hash('sha256', $token));
    }

    public static function preflight(): void
    {
        if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 90000 || !in_array(PASSWORD_ARGON2ID, password_algos(), true)) {
            throw new \RuntimeException('PHP 8.4 or 8.5 with Argon2id is required.');
        }
        foreach (['curl', 'sodium', 'zip', 'pdo', 'session'] as $extension) {
            if (!extension_loaded($extension)) {
                throw new \RuntimeException('Required PHP extension missing.');
            }
        }
        if (!extension_loaded('pdo_sqlite') && !extension_loaded('pdo_mysql') && !extension_loaded('pdo_pgsql')) {
            throw new \RuntimeException('At least one PDO database driver (pdo_sqlite, pdo_mysql, or pdo_pgsql) is required.');
        }
    }

    /** The bootstrap runs from an empty dedicated document root; keep the application above it. */
    public static function privateDirectory(array $config, string $documentRoot, string $script): string
    {
        $public = realpath($documentRoot);
        if ($public === false || $public === '/' || !is_dir($public) || is_link($documentRoot)
            || realpath($script) !== $public . '/install.php' || is_link($script)) {
            throw new \RuntimeException('Use a dedicated document root with install.php at its root.');
        }
        $entries = scandir($public);
        if ($entries === false) {
            throw new \RuntimeException('Cannot inspect document root.');
        }
        foreach ($entries as $entry) {
            if (!in_array($entry, ['.', '..', 'install.php', '.well-known'], true)) {
                throw new \RuntimeException('Refusing to install into a nonempty document root.');
            }
        }
        $private = dirname($public) . '/fonitas-setup-' . substr(hash('sha256', $config['origin']), 0, 24);
        if (!file_exists($private) && !@mkdir($private, 0700) && !is_dir($private)) {
            throw new \RuntimeException('A writable private sibling directory is required.');
        }
        clearstatcache(true, $private);
        if (is_link($private) || realpath($private) !== $private || !is_dir($private)
            || (fileperms($private) & 0777) !== 0700 || !is_writable($private)) {
            throw new \RuntimeException('Private setup directory must be writable and mode 0700.');
        }
        return $private;
    }

    /** Probe only a new private scratch directory. Never touch setup/activation markers. */
    private static function checkStorage(string $private): void
    {
        $probe = $private . '/host-check-' . bin2hex(random_bytes(16));
        if (!mkdir($probe, 0700)) {
            throw new \RuntimeException('Cannot create private host check directory.');
        }
        $file = null;
        $original = $probe . '/original';
        $linked = $probe . '/linked';
        $renamed = $probe . '/renamed';
        try {
            if ((fileperms($probe) & 0777) !== 0700) {
                throw new \RuntimeException('Private directory permissions unsupported.');
            }
            $file = fopen($original, 'xb');
            $bytes = random_bytes(32);
            if ($file === false || !chmod($original, 0600)
                || !flock($file, LOCK_EX | LOCK_NB) || fwrite($file, $bytes) !== strlen($bytes)
                || !fflush($file) || !fsync($file)
                || !link($original, $linked) || !rename($linked, $renamed)) {
                throw new \RuntimeException('Required private file operations unavailable.');
            }
            clearstatcache(true, $renamed);
            if ((fileperms($renamed) & 0777) !== 0600
                || file_get_contents($renamed) !== $bytes) {
                throw new \RuntimeException('Private file permissions or contents mismatch.');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            $clean = true;
            foreach ([$original, $linked, $renamed] as $path) {
                if (is_file($path) || is_link($path)) {
                    $clean = unlink($path) && $clean;
                }
            }
            if (!rmdir($probe) || !$clean) {
                throw new \RuntimeException('Could not clean private host check files.');
            }
        }
    }

    /** Only reached after exact-origin POST and setup-token authorization. */
    private static function checkHost(array $config, string $script): void
    {
        try {
            self::preflight();
            foreach (['curl_init', 'curl_setopt_array', 'sodium_crypto_sign_verify_detached',
                'mkdir', 'fopen', 'flock', 'chmod', 'link', 'rename', 'fflush', 'fsync', 'unlink', 'rmdir'] as $function) {
                if (!function_exists($function)) {
                    throw new \RuntimeException('Required function unavailable.');
                }
            }
        } catch (\Throwable $error) {
            error_log('Fonitas host check: PHP requirements unavailable.');
            self::page(503, 'Host check failed: PHP 8.4/8.5, Argon2id, cURL, sodium, ZIP, PDO MySQL, session and required file functions must be available.', true);
            return;
        }
        try {
            $private = self::privateDirectory($config, (string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), $script);
        } catch (\Throwable $error) {
            error_log('Fonitas host check: private directory unavailable.');
            self::page(503, 'Host check failed: use a dedicated HTTPS document root containing only install.php (and optional .well-known) with a writable private mode-0700 sibling.', true);
            return;
        }
        try {
            self::checkStorage($private);
        } catch (\Throwable $error) {
            error_log('Fonitas host check: private filesystem operations unavailable.');
            self::page(503, 'Host check failed: private storage permissions, locking, hard links, atomic rename, sync or cleanup are unavailable. Contact the hosting operator.', true);
            return;
        }
        self::page(200, 'Host check passed: PHP requirements and private filesystem operations are available. No package was downloaded, no license was consumed and no database was accessed. Release capacity, central connectivity, database, SMTP and cutover are verified separately.', true);
    }

    /** Download to a new private file. TLS, protocol, length, status and deadline are enforced. */
    private static function download(string $url, string $path, int $max): void
    {
        $out = fopen($path, 'xb');
        if ($out === false) {
            throw new \RuntimeException('Cannot create private download.');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            fclose($out);
            unlink($path);
            throw new \RuntimeException('Cannot initialize transfer.');
        }
        $size = 0;
        try {
            if (!chmod($path, 0600) || !curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS_STR => 'HTTPS', CURLOPT_REDIR_PROTOCOLS_STR => 'HTTPS',
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
                CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 180,
                CURLOPT_HTTPHEADER => ['Accept-Encoding: identity'],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use ($out, $max, &$size): int {
                    $length = strlen($bytes);
                    if ($size + $length > $max) {
                        return 0;
                    }
                    $n = fwrite($out, $bytes);
                    if ($n !== $length) {
                        return 0;
                    }
                    $size += $length;
                    return $length;
                },
            ]) || curl_exec($curl) !== true || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200
                || $size < 1 || !fflush($out)) {
                throw new \RuntimeException('Release download failed.');
            }
        } finally {
            fclose($out);
            // CurlHandle is automatically released.
        }
    }

    /** No state-changing traffic occurs without authorization in serve().
     * Returns a verified private stage; never copies to the web root.
     */
    public static function stage(array $config, string $private): string
    {
        $config = self::settings($config);
        if (realpath($private) !== $private || is_link($private) || !is_dir($private)
            || (fileperms($private) & 0777) !== 0700) {
            throw new \RuntimeException('Invalid private setup directory.');
        }
        $lockPath = $private . '/setup.lock';
        if (is_link($lockPath)) {
            throw new \RuntimeException('Invalid setup lock.');
        }
        $old = umask(0077);
        try {
            $lock = fopen($lockPath, 'c+b');
        } finally {
            umask($old);
        }
        if ($lock === false) {
            throw new \RuntimeException('Cannot open setup lock.');
        }
        try {
            $stat = fstat($lock);
            if (!is_array($stat) || ($stat['mode'] & 0170777) !== 0100600 || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Setup already running or lock not private.');
            }
            $marker = $private . '/staged.json';
            // A prior success or an interrupted promotion always requires explicit recovery.
            // Never replace a release, consume a second setup authorization or delete an unknown path.
            if (file_exists($marker) || is_link($marker) || glob($private . '/release-*') !== []) {
                throw new \RuntimeException('A staged release already exists. Do not reinstall over it.');
            }
            $download = $private . '/download-' . bin2hex(random_bytes(16));
            if (!mkdir($download, 0700)) {
                throw new \RuntimeException('Cannot create download directory.');
            }
            try {
                self::download($config['release_base'] . '/manifest.json', $download . '/manifest.json', 4096);
                self::download($config['release_base'] . '/manifest.sig', $download . '/manifest.sig', 64);
                $json = file_get_contents($download . '/manifest.json');
                $signature = file_get_contents($download . '/manifest.sig');
                $key = hex2bin($config['public_key']);
                if (!is_string($json) || !is_string($signature) || strlen($signature) !== 64
                    || !sodium_crypto_sign_verify_detached($signature, $json, $key)) {
                    throw new \RuntimeException('Invalid release signature.');
                }
                $manifest = ReleasePackage::manifest($json);
                if ($manifest['version'] !== $config['version'] || $manifest['commit'] !== $config['commit']) {
                    throw new \RuntimeException('Release does not match the pinned installer version.');
                }
                $archive = $download . '/' . ReleasePackage::ARCHIVE;
                self::download($config['release_base'] . '/' . ReleasePackage::ARCHIVE, $archive, $manifest['bytes']);
                $stage = ReleasePackage::stage($json, $signature, $key, $archive, $private);
                $record = json_encode([
                    'format' => 1, 'origin' => $config['origin'], 'version' => $manifest['version'],
                    'commit' => $manifest['commit'], 'sha256' => $manifest['sha256'], 'root' => basename($stage),
                ], JSON_THROW_ON_ERROR) . "\n";
                $temp = tempnam($private, '.staged-');
                if ($temp === false || dirname($temp) !== $private) {
                    throw new \RuntimeException('Cannot record staged release.');
                }
                try {
                    if (!chmod($temp, 0600) || file_put_contents($temp, $record, LOCK_EX) !== strlen($record)
                        || !rename($temp, $marker)) {
                        throw new \RuntimeException('Cannot record staged release.');
                    }
                } finally {
                    if (is_file($temp)) {
                        unlink($temp);
                    }
                }
                return $stage;
            } finally {
                foreach (['manifest.json', 'manifest.sig', ReleasePackage::ARCHIVE] as $name) {
                    if (is_file($download . '/' . $name)) {
                        unlink($download . '/' . $name);
                    }
                }
                rmdir($download);
            }
        } finally {
            fclose($lock);
        }
    }

    private static function page(int $status, string $message, bool $form = false): void
    {
        http_response_code($status);
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Fonitas Selfhosted Setup</title><h1>Fonitas Selfhosted Setup</h1><p>'
            . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        if ($form) {
            echo '<h2>Check host requirements (optional)</h2><form method="post" action="/install.php" autocomplete="off">'
                . '<input type="hidden" name="action" value="check-host">'
                . '<p><label>Setup authorization <input name="setup_token" type="password" required maxlength="64" autocomplete="off"></label></p>'
                . '<button type="submit">Check host requirements</button></form>'
                . '<h2>1. Verify and stage release</h2><form method="post" action="/install.php" autocomplete="off">'
                . '<p><label>Setup authorization <input name="setup_token" type="password" required maxlength="64" autocomplete="off"></label></p>'
                . '<button type="submit">Download and verify release</button></form>'
                . '<h2>2. Activate verified release</h2><form method="post" action="/install.php" autocomplete="off">'
                . '<input type="hidden" name="action" value="activate">'
                . '<p>Choose SQLite (zero-config, ideal for local trial), MySQL 8.4, MariaDB, or PostgreSQL. For SQLite, leave server host/credentials blank.</p>'
                . '<p><label>Database engine <select name="db_driver">'
                . '<option value="sqlite">SQLite (zero-config file database)</option>'
                . '<option value="mysql" selected>MySQL 8.4</option>'
                . '<option value="mariadb">MariaDB</option>'
                . '<option value="pgsql">PostgreSQL</option>'
                . '</select></label></p>';
            foreach ([
                ['setup_token', 'Setup authorization', 'password', '', true],
                ['installation_id', 'Fonitas installation UUID (for web_v1 license; leave empty for legacy or local trial)', 'text', '', false],
                ['web_issuer', 'Fonitas web license issuer origin (optional, e.g. https://web-license.fonitas.com)', 'text', '', false],
                ['enrollment_key', 'One-time enrollment key (leave empty for recovery or local trial)', 'password', '', false],
                ['db_host', 'Database host (MySQL/MariaDB/PostgreSQL only)', 'text', 'localhost', false],
                ['db_port', 'Database port (3306 MySQL/MariaDB, 5432 PostgreSQL)', 'text', '3306', false],
                ['db_name', 'Database name (MySQL/MariaDB/PostgreSQL only)', 'text', '', false],
                ['db_user', 'Runtime username (MySQL/MariaDB/PostgreSQL only)', 'text', '', false],
                ['db_password', 'Runtime password (MySQL/MariaDB/PostgreSQL only)', 'password', '', false],
                ['migration_user', 'Migration username (MySQL/MariaDB/PostgreSQL only)', 'text', '', false],
                ['migration_password', 'Migration password (MySQL/MariaDB/PostgreSQL only)', 'password', '', false],
                ['db_ssl_ca', 'Trusted CA path (remote MySQL/MariaDB only)', 'text', '', false],
                ['db_sslmode', 'PostgreSQL SSL mode (optional, e.g. require, verify-full)', 'text', '', false],
                ['mail_from', 'Local mail sender email (optional on localhost trial)', 'email', '', false],
                ['mailer_dsn', 'SMTPS connection DSN (optional on localhost trial; defaults to null://null)', 'password', '', false],
            ] as [$name, $label, $type, $value, $required]) {
                echo '<p><label>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ' <input name="' . $name
                    . '" type="' . $type . '" value="' . $value . '" maxlength="2048"'
                    . ($required ? ' required' : '') . ' autocomplete="off"></label></p>';
            }
            echo '<button type="submit">Activate and configure application</button></form>';
        }
        echo '</html>';
    }

    public static function serve(array $config, string $script): void
    {
        ini_set('display_errors', '0');
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        try {
            self::settings($config);
            if (!self::hostAllowed($config, $_SERVER)) {
                self::page(403, 'Use the registered HTTPS origin without query parameters.');
                return;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
                self::page(200, 'Enter the private setup authorization supplied by your deployment operator.', true);
                return;
            }
            if (!self::authorized($config, $_SERVER, $_POST)) {
                self::page(403, 'Setup authorization denied.');
                return;
            }
            if (self::isHostCheck($_POST)) {
                self::checkHost($config, $script);
                return;
            }
            self::preflight();
            $private = self::privateDirectory($config, (string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), $script);
            if (($_POST['action'] ?? '') === 'activate') {
                $public = SetupActivation::activate($config, $private, $_POST);
                self::page(200, 'License and database verified. Setup is closed. Point your web server DocumentRoot to ' . $public
                    . ', verify /health/ready, remove install.php from public access, and sign in with your Fonitas account at '
                    . $config['origin'] . '/en/admin/fonitas.');
                return;
            }
            self::stage($config, $private);
            self::page(200, 'Release verified and staged privately. Continue with license and database setup below.', true);
        } catch (\Throwable $error) {
            // Diagnostics must not expose host paths, secrets, remote bodies or stack traces to the browser.
            error_log('Fonitas setup stopped: ' . get_class($error));
            self::page(503, 'Setup could not continue. Check PHP requirements, private storage, signed release availability and whether a previous stage exists. Existing data was preserved.');
        }
    }
}
