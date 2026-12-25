<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use PDO;

/**
 * Small SQL portability helper across SQLite, MySQL/MariaDB, and PostgreSQL.
 */
final class SqlDialect
{
    public const MYSQL = 'mysql';
    public const SQLITE = 'sqlite';
    public const PGSQL = 'pgsql';

    /** Normalize PDO driver name to one of mysql, sqlite, or pgsql. */
    public static function driver(PDO $pdo): string
    {
        $raw = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        return match ($raw) {
            'sqlite', 'sqlite2' => self::SQLITE,
            'pgsql', 'postgres', 'postgresql' => self::PGSQL,
            default => self::MYSQL,
        };
    }

    /** Current UTC timestamp string compatible with DATETIME/TIMESTAMP/TEXT across all drivers. */
    public static function utcNow(?int $timestamp = null): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp ?? time());
    }

    /** UTC timestamp offset by $seconds from now (positive or negative). */
    public static function utcAfter(int $seconds, ?int $timestamp = null): string
    {
        return gmdate('Y-m-d H:i:s', ($timestamp ?? time()) + $seconds);
    }

    /** Row-level lock suffix; empty on SQLite where database-level write transactions serialize writers. */
    public static function forUpdate(PDO $pdo, bool $skipLocked = false): string
    {
        if (self::driver($pdo) === self::SQLITE) {
            return '';
        }
        return $skipLocked ? ' FOR UPDATE SKIP LOCKED' : ' FOR UPDATE';
    }

    /**
     * Begin a write transaction. Uses BEGIN IMMEDIATE on SQLite to avoid
     * SQLITE_BUSY deadlocks when upgrading a read transaction to a write.
     */
    public static function beginWrite(PDO $pdo): void
    {
        if (self::driver($pdo) === self::SQLITE) {
            $pdo->exec('BEGIN IMMEDIATE');
            return;
        }
        $pdo->beginTransaction();
    }

    /** Portable expression returning the whole-minute difference from $startCol to $endCol. */
    public static function minutesDiffExpr(PDO $pdo, string $startCol, string $endCol): string
    {
        return match (self::driver($pdo)) {
            self::SQLITE => "((julianday({$endCol}) - julianday({$startCol})) * 1440.0)",
            self::PGSQL => "(EXTRACT(EPOCH FROM ({$endCol} - {$startCol})) / 60.0)",
            default => "TIMESTAMPDIFF(MINUTE, {$startCol}, {$endCol})",
        };
    }

    /** Portable check for whether a table exists in the active database/schema. */
    public static function tableExists(PDO $pdo, string $table): bool
    {
        $driver = self::driver($pdo);
        if ($driver === self::SQLITE) {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$table]);
            return $stmt->fetchColumn() !== false;
        }
        if ($driver === self::PGSQL) {
            $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?');
            $stmt->execute([$table]);
            return $stmt->fetchColumn() !== false;
        }
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Portable INSERT ... DO NOTHING / INSERT IGNORE statement.
     *
     * @param list<string> $columns
     * @param list<string> $conflictColumns Columns forming the unique/primary key for PGSQL/SQLite.
     */
    public static function insertIgnoreSql(PDO $pdo, string $table, array $columns, array $conflictColumns = []): string
    {
        $cols = implode(', ', $columns);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        return match (self::driver($pdo)) {
            self::SQLITE => "INSERT OR IGNORE INTO {$table} ({$cols}) VALUES ({$placeholders})",
            self::PGSQL => "INSERT INTO {$table} ({$cols}) VALUES ({$placeholders}) ON CONFLICT"
                . ($conflictColumns !== [] ? ' (' . implode(', ', $conflictColumns) . ')' : '')
                . ' DO NOTHING',
            default => "INSERT IGNORE INTO {$table} ({$cols}) VALUES ({$placeholders})",
        };
    }

    /**
     * Portable single-row UPSERT for columns whose conflict update replaces values with incoming EXCLUDED/VALUES.
     *
     * @param list<string> $columns
     * @param list<string> $conflictColumns
     * @param list<string> $updateColumns
     * @param list<string> $valuesSql Optional custom SQL expressions per column (defaults to '?').
     */
    public static function upsertSql(
        PDO $pdo,
        string $table,
        array $columns,
        array $conflictColumns,
        array $updateColumns,
        array $valuesSql = [],
    ): string {
        $cols = implode(', ', $columns);
        $vals = $valuesSql !== [] ? implode(', ', $valuesSql) : implode(', ', array_fill(0, count($columns), '?'));
        if (self::driver($pdo) === self::MYSQL) {
            $sets = array_map(static fn (string $c): string => "{$c} = VALUES({$c})", $updateColumns);
            return "INSERT INTO {$table} ({$cols}) VALUES ({$vals}) ON DUPLICATE KEY UPDATE " . implode(', ', $sets);
        }
        $conflict = implode(', ', $conflictColumns);
        $sets = array_map(static fn (string $c): string => "{$c} = EXCLUDED.{$c}", $updateColumns);
        return "INSERT INTO {$table} ({$cols}) VALUES ({$vals}) ON CONFLICT ({$conflict}) DO UPDATE SET " . implode(', ', $sets);
    }

    /** Normalize a BLOB/BYTEA column returned by PDO (PostgreSQL returns a stream resource). */
    public static function blobToString(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_resource($value)) {
            $data = stream_get_contents($value);
            return is_string($data) ? $data : null;
        }
        return null;
    }
}
