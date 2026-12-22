<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use Fonitas\Platform\Configuration\Environment;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Database\Connection\Pdo\PdoConnection;
use PDO;
use RuntimeException;

/**
 * Fonitas MySQL configuration & security policy adapter over gemvc/connection-pdo.
 *
 * Delegates actual PDO creation, MySQL TLS CA verification, and per-request
 * connection caching/reuse to {@see PdoConnection} ({@see ConnectionManagerInterface}).
 */
final class MySqlConnection
{
    private static ?string $configuredFingerprint = null;

    /**
     * Return the configured request-scoped GEMVC connection manager.
     *
     * Validates Fonitas's strict MySQL configuration and TLS policy before
     * applying it to {@see PdoConnection::getInstance()}, reusing the cached
     * connection across calls when configuration has not changed.
     */
    public static function manager(): ConnectionManagerInterface
    {
        $config = self::buildValidatedConfig(
            Environment::value('DB_HOST', 'localhost'),
            Environment::value('DB_PORT', '3306'),
            Environment::value('DB_NAME'),
            Environment::value('DB_USER'),
            Environment::value('DB_PASSWORD'),
            Environment::value('DB_SSL_CA'),
            Environment::value('FONITAS_ENV', 'production'),
            Environment::value('DB_COLLATION', 'utf8mb4_0900_ai_ci'),
        );

        // Enforce non-persistent connections and bounded connect timeout before PdoConnection initializes.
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

    /**
     * Acquire the request-scoped PDO connection from the given (or default) manager.
     */
    public static function open(?ConnectionManagerInterface $manager = null): PDO
    {
        return self::extractPdo($manager ?? self::manager());
    }

    /**
     * Open an isolated, request-only connection with explicit credentials (e.g., installer migrator account).
     *
     * Uses a dedicated {@see PdoConnection} instance so simultaneous runtime and
     * migration connections do not interfere with the shared singleton cache.
     */
    public static function openWith(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $ca,
        string $mode = 'production',
    ): PDO {
        $config = self::buildValidatedConfig(
            $host,
            $port,
            $database,
            $user,
            $password,
            $ca,
            $mode,
            Environment::value('DB_COLLATION', 'utf8mb4_0900_ai_ci'),
        );

        $_ENV['DB_PERSISTENT_CONNECTIONS'] = '0';
        $_ENV['DB_CONNECTION_TIMEOUT'] = '3';

        $isolated = new PdoConnection();
        $isolated->setConfig($config);

        return self::extractPdo($isolated);
    }

    /** Reset cached manager configuration and connections (intended for tests). */
    public static function reset(): void
    {
        self::$configuredFingerprint = null;
        PdoConnection::resetInstance();
    }

    /**
     * @return array{
     *     driver: string,
     *     host: string,
     *     port: int,
     *     database: string,
     *     username: string,
     *     password: string,
     *     charset: string,
     *     collation: string,
     *     ssl_ca: string,
     *     ssl_verify_server_cert: bool
     * }
     */
    private static function buildValidatedConfig(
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
