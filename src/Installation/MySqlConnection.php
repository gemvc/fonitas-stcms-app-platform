<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use Fonitas\Platform\Configuration\Environment;
use PDO;
use Pdo\Mysql;
use RuntimeException;

final class MySqlConnection
{
    public static function open(): PDO
    {
        return self::openWith(
            Environment::value('DB_HOST', 'localhost'),
            Environment::value('DB_PORT', '3306'),
            Environment::value('DB_NAME'),
            Environment::value('DB_USER'),
            Environment::value('DB_PASSWORD'),
            Environment::value('DB_SSL_CA'),
            Environment::value('FONITAS_ENV', 'production'),
        );
    }

    /** Explicit configuration for an isolated, request-only migration connection. */
    public static function openWith(string $host, string $port, string $database, string $user,
        #[\SensitiveParameter] string $password, string $ca, string $mode = 'production'): PDO
    {
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host)
            || !preg_match('/^[0-9]{1,5}$/D', $port) || (int) $port < 1 || (int) $port > 65535
            || !preg_match('/^[a-zA-Z0-9_]+$/D', $database) || $user === '' || $password === ''
            || !in_array($mode, ['production', 'development'], true)) {
            throw new RuntimeException('Invalid MySQL configuration.');
        }
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => 3,
        ];
        // localhost uses the MySQL Unix socket. Remote production connections require verified TLS.
        if ($host !== 'localhost' && $mode === 'production') {
            if ($ca === '' || !is_readable($ca)) {
                throw new RuntimeException('A readable CA is required for remote MySQL.');
            }
            $options[Mysql::ATTR_SSL_CA] = $ca;
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }

        return new PDO(
            "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
            $user,
            $password,
            $options,
        );
    }
}
