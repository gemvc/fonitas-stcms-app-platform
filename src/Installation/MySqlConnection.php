<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use PDO;

/**
 * Backward-compatible facade over {@see DatabaseConnection} supporting SQLite,
 * MySQL, MariaDB, and PostgreSQL via DB_DRIVER.
 */
final class MySqlConnection
{
    public static function manager(): ConnectionManagerInterface
    {
        return DatabaseConnection::manager();
    }

    public static function open(?ConnectionManagerInterface $manager = null): PDO
    {
        return DatabaseConnection::open($manager);
    }

    public static function openWith(
        string $host,
        string $port,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        string $ca,
        string $mode = 'production',
    ): PDO {
        return DatabaseConnection::openMysql($host, $port, $database, $user, $password, $ca, $mode);
    }

    public static function reset(): void
    {
        DatabaseConnection::reset();
    }
}
