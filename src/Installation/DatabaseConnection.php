<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use Fonitas\Platform\Configuration\Environment;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Database\Connection\Pdo\PdoConnection;
use PDO;
use RuntimeException;

/**
 * Multi-database connection manager over gemvc/connection-pdo supporting
 * SQLite, MySQL, MariaDB, and PostgreSQL with strict production TLS policies.
 */
final class DatabaseConnection
{
    public const SUPPORTED_DRIVERS = ['mysql', 'mariadb', 'sqlite', 'pgsql'];

    private static ?string $configuredFingerprint = null;

    /** Return the configured request-scoped GEMVC connection manager. */
    public static function manager(): ConnectionManagerInterface
    {
        $driver = self::normalizeDriver(Environment::value('DB_DRIVER', 'mysql'));
        $mode = Environment::value('FONITAS_ENV', 'production');

        if ($driver === 'sqlite') {
            $rawPath = trim(Environment::value('DB_PATH', Environment::value('DB_NAME', '')));
            $config = self::buildSqliteConfig($rawPath !== '' ? $rawPath : 'var/database.sqlite');
        } elseif ($driver === 'pgsql') {
            $config = self::buildPgsqlConfig(
                Environment::value('DB_HOST', 'localhost'),
                Environment::value('DB_PORT', '5432'),
                Environment::value('DB_NAME'),
                Environment::value('DB_USER'),
                Environment::value('DB_PASSWORD'),
                Environment::value('DB_SSLMODE', ''),
                $mode,
            );
        } else {
            $defaultCollation = $driver === 'mariadb' ? 'utf8mb4_unicode_ci' : 'utf8mb4_0900_ai_ci';
            $config = self::buildMysqlConfig(
                Environment::value('DB_HOST', 'localhost'),
                Environment::value('DB_PORT', '3306'),
                Environment::value('DB_NAME'),
                Environment::value('DB_USER'),
                Environment::value('DB_PASSWORD'),
                Environment::value('DB_SSL_CA'),
                $mode,
                Environment::value('DB_COLLATION', $defaultCollation),
            );
        }

        $_ENV['DB_PERSISTENT_CONNECTIONS'] = '0';
        $_ENV['DB_CONNECTION_TIMEOUT'] = '3';

        $manager = PdoConnection::getInstance();
        $fingerprint = hash('sha256', (string) json_encode($config));
        if (self::$configuredFingerprint !== $fingerprint) {
            $manager->setConfig($config);
            self::$configuredFingerprint = $fingerprint;
        }

        return $manager;
    }

    /** Acquire the request-scoped PDO connection from the given (or default) manager. */
    public static function open(?ConnectionManagerInterface $manager = null): PDO
    {
        $pdo = self::extractPdo($manager ?? self::manager());
        self::configurePdo($pdo);
        return $pdo;
    }

    /** Open an isolated SQLite PDO connection (for CLI, installer, or tests). */
    public static function openSqlite(string $path): PDO
    {
        $config = self::buildSqliteConfig($path);
        $_ENV['DB_PERSISTENT_CONNECTIONS'] = '0';
        $_ENV['DB_CONNECTION_TIMEOUT'] = '3';

        $isolated = new PdoConnection();
        $isolated->setConfig($config);
        $pdo = self::extractPdo($isolated);
        self::configurePdo($pdo);
        return $pdo;
    }

    /** Open an isolated PostgreSQL PDO connection. */
    public static function openPgsql(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $sslmode = '',
        string $mode = 'production',
    ): PDO {
        $config = self::buildPgsqlConfig($host, $port, $database, $user, $password, $sslmode, $mode);
        $_ENV['DB_PERSISTENT_CONNECTIONS'] = '0';
        $_ENV['DB_CONNECTION_TIMEOUT'] = '3';

        $isolated = new PdoConnection();
        $isolated->setConfig($config);
        $pdo = self::extractPdo($isolated);
        self::configurePdo($pdo);
        return $pdo;
    }

    /** Open an isolated MySQL/MariaDB PDO connection (used by installer migrator account). */
    public static function openMysql(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $ca,
        string $mode = 'production',
        string $collation = '',
    ): PDO {
        $config = self::buildMysqlConfig(
            $host,
            $port,
            $database,
            $user,
            $password,
            $ca,
            $mode,
            $collation !== '' ? $collation : Environment::value('DB_COLLATION', 'utf8mb4_0900_ai_ci'),
        );

        $_ENV['DB_PERSISTENT_CONNECTIONS'] = '0';
        $_ENV['DB_CONNECTION_TIMEOUT'] = '3';

        $isolated = new PdoConnection();
        $isolated->setConfig($config);
        $pdo = self::extractPdo($isolated);
        self::configurePdo($pdo);
        return $pdo;
    }

    /** Reset cached manager configuration and connections (intended for tests). */
    public static function reset(): void
    {
        self::$configuredFingerprint = null;
        PdoConnection::resetInstance();
    }

    public static function normalizeDriver(string $raw): string
    {
        $driver = strtolower(trim($raw));
        if ($driver === '' || $driver === 'mysql') {
            return 'mysql';
        }
        if ($driver === 'mariadb') {
            return 'mariadb';
        }
        if ($driver === 'sqlite' || $driver === 'sqlite3') {
            return 'sqlite';
        }
        if ($driver === 'pgsql' || $driver === 'postgres' || $driver === 'postgresql') {
            return 'pgsql';
        }
        throw new RuntimeException('Unsupported database driver.');
    }

    /** @return array<string, mixed> */
    private static function buildSqliteConfig(string $path): array
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            $trimmed = 'var/database.sqlite';
        }
        if ($trimmed !== ':memory:') {
            $projectRoot = \Fonitas\Platform\Configuration\SitePaths::booted()
                ? \Fonitas\Platform\Configuration\SitePaths::siteRoot()
                : dirname(__DIR__, 2);
            $trimmed = Environment::resolvePath($projectRoot, $trimmed);
            $dir = dirname($trimmed);
            if (!is_dir($dir)) {
                throw new RuntimeException('SQLite database directory does not exist.');
            }
            $realDir = realpath($dir);
            $realPublic = realpath($projectRoot . '/public');
            if ($realDir !== false && $realPublic !== false
                && ($realDir === $realPublic || str_starts_with($realDir, $realPublic . DIRECTORY_SEPARATOR))) {
                throw new RuntimeException('SQLite database must reside outside public root.');
            }
            if (!is_writable($dir) && (!is_file($trimmed) || !is_writable($trimmed))) {
                throw new RuntimeException('SQLite database path is not writable.');
            }
        }
        return [
            'driver' => 'sqlite',
            'database' => $trimmed,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildPgsqlConfig(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $sslmode,
        string $mode,
    ): array {
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host)
            || !preg_match('/^[0-9]{1,5}$/D', $port) || (int) $port < 1 || (int) $port > 65535
            || !preg_match('/^[a-zA-Z0-9_]+$/D', $database) || $user === '' || $password === ''
            || !in_array($mode, ['production', 'development'], true)) {
            throw new RuntimeException('Invalid PostgreSQL configuration.');
        }
        $allowedSslModes = ['', 'disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];
        if (!in_array($sslmode, $allowedSslModes, true)) {
            throw new RuntimeException('Invalid PostgreSQL sslmode.');
        }
        $effectiveSslMode = $sslmode;
        if ($host !== 'localhost' && $host !== '127.0.0.1' && $mode === 'production') {
            if ($effectiveSslMode === '') {
                $effectiveSslMode = 'require';
            } elseif (in_array($effectiveSslMode, ['disable', 'allow', 'prefer'], true)) {
                throw new RuntimeException('TLS is required for remote production PostgreSQL.');
            }
        }
        return [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => (int) $port,
            'database' => $database,
            'username' => $user,
            'password' => $password,
            'charset' => 'UTF8',
            'sslmode' => $effectiveSslMode,
        ];
    }

    /** @return array<string, mixed> */
    private static function buildMysqlConfig(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $ca,
        string $mode,
        string $collation,
    ): array {
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host)
            || !preg_match('/^[0-9]{1,5}$/D', $port) || (int) $port < 1 || (int) $port > 65535
            || !preg_match('/^[a-zA-Z0-9_]+$/D', $database) || $user === '' || $password === ''
            || !in_array($mode, ['production', 'development'], true)
            || !preg_match('/^[a-zA-Z0-9_]+$/D', $collation)) {
            throw new RuntimeException('Invalid MySQL configuration.');
        }

        // localhost uses the MySQL Unix socket. Remote production connections require verified TLS.
        $sslCa = '';
        if ($host !== 'localhost' && $mode === 'production') {
            if ($ca === '' || !is_file($ca) || !is_readable($ca)) {
                throw new RuntimeException('A readable CA is required for remote MySQL.');
            }
            $sslCa = $ca;
        }

        return [
            'driver' => 'mysql',
            'host' => $host,
            'port' => (int) $port,
            'database' => $database,
            'username' => $user,
            'password' => $password,
            'charset' => 'utf8mb4',
            'collation' => $collation,
            'ssl_ca' => $sslCa,
            'ssl_verify_server_cert' => true,
        ];
    }

    private static function configurePdo(PDO $pdo): void
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if (SqlDialect::driver($pdo) === SqlDialect::SQLITE) {
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA journal_mode = WAL');
        }
    }

    private static function extractPdo(ConnectionManagerInterface $manager): PDO
    {
        $connection = $manager->getConnection('default');
        if ($connection === null) {
            throw new RuntimeException('Database connection failed.');
        }
        $driver = $connection->getConnection();
        if (!$driver instanceof PDO) {
            $manager->releaseConnection($connection, true);
            throw new RuntimeException('Database connection did not return a PDO instance.');
        }

        return $driver;
    }
}
