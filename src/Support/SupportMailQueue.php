<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

use Fonitas\Platform\Installation\SqlDialect;
use PDO;
use Throwable;

/** Asynchronous SMTP notification queue for support ticket events. */
final class SupportMailQueue
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function enqueue(int $ticketId, string $recipientEmail, string $language, string $eventType): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO support_mail_jobs (ticket_id, recipient_email, language, event_type, available_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$ticketId, $recipientEmail, $language, $eventType, SqlDialect::utcNow()]);
    }

    /** @return array<string, mixed>|null */
    public function claim(): ?array
    {
        SqlDialect::beginWrite($this->pdo);
        try {
            $now = SqlDialect::utcNow();
            $prune = $this->pdo->prepare('DELETE FROM support_mail_jobs WHERE id IN (SELECT id FROM (SELECT id FROM support_mail_jobs WHERE attempts >= 3 AND available_at <= ? LIMIT 100) AS expired_jobs)');
            $prune->execute([$now]);
            $select = $this->pdo->prepare(
                'SELECT id, ticket_id, recipient_email, language, event_type, attempts
                 FROM support_mail_jobs
                 WHERE available_at <= ? AND attempts < 3
                 ORDER BY available_at, id LIMIT 1' . SqlDialect::forUpdate($this->pdo, true)
            );
            $select->execute([$now]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $this->pdo->commit();
                return null;
            }
            $update = $this->pdo->prepare(
                'UPDATE support_mail_jobs SET attempts = attempts + 1,
                 available_at = ? WHERE id = ?'
            );
            $update->execute([SqlDialect::utcAfter(300), $row['id']]);
            $this->pdo->commit();
            $row['attempts'] = (int) $row['attempts'] + 1;
            return $row;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $job */
    public function finish(array $job, bool $delivered): void
    {
        if ($delivered || (int) $job['attempts'] >= self::MAX_ATTEMPTS) {
            $stmt = $this->pdo->prepare('DELETE FROM support_mail_jobs WHERE id = ? AND attempts = ?');
            $stmt->execute([$job['id'], $job['attempts']]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE support_mail_jobs SET available_at = ?
                 WHERE id = ? AND attempts = ?'
            );
            $stmt->execute([SqlDialect::utcAfter(60), $job['id'], $job['attempts']]);
        }
    }
}
