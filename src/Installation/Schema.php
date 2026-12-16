<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Phase 2 owns only installation state. MySQL DDL is not transactional;
 * repeatable DDL and a transactional journal entry allow recovery on retry.
 */
final class Schema
{
    public const VERSION = '001_foundation';

    public function __construct(private readonly PDO $pdo, private readonly string $root)
    {
    }

    private function migration(): string
    {
        $sql = file_get_contents($this->root . '/database/migrations/' . self::VERSION . '.sql');
        if ($sql === false || $sql === '') {
            throw new RuntimeException('Migration missing.');
        }
        return $sql;
    }

    public function isReady(): bool
    {
        $entries = $this->pdo->query('SELECT version, checksum FROM platform_schema_migrations')->fetchAll(PDO::FETCH_ASSOC);
        return count($entries) === 1
            && $entries[0]['version'] === self::VERSION
            && hash_equals(hash('sha256', $this->migration()), $entries[0]['checksum'])
            && (int) $this->pdo->query('SELECT COUNT(*) FROM platform_installation WHERE id = 1')->fetchColumn() === 1;
    }

    public function install(): void
    {
        $lockName = 'fonitas:' . substr(hash('sha256', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 48);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Could not acquire installation lock.');
        }

        try {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS platform_schema_migrations (
                version VARCHAR(100) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
            $entries = $this->pdo->query('SELECT version, checksum FROM platform_schema_migrations')->fetchAll(PDO::FETCH_ASSOC);
            if ($entries !== []) {
                if (!$this->isReady()) {
                    throw new RuntimeException('Incompatible or incomplete recorded migration.');
                }
                return;
            }

            $sql = $this->migration();
            $this->pdo->exec($sql);
            $this->pdo->beginTransaction();
            $this->pdo->exec('INSERT INTO platform_installation (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 1');
            $statement = $this->pdo->prepare('INSERT INTO platform_schema_migrations (version, checksum) VALUES (?, ?)');
            $statement->execute([self::VERSION, hash('sha256', $sql)]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }
}
