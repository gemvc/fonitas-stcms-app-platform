<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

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
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
        );
        $stmt->execute([$ticketId, $recipientEmail, $language, $eventType]);
    }

    /** @return array<string, mixed>|null */
    public function claim(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM support_mail_jobs WHERE attempts >= 3 AND available_at <= UTC_TIMESTAMP() LIMIT 100');
            $row = $this->pdo->query(
                'SELECT id, ticket_id, recipient_email, language, event_type, attempts
                 FROM support_mail_jobs
                 WHERE available_at <= UTC_TIMESTAMP() AND attempts < 3
                 ORDER BY available_at, id LIMIT 1 FOR UPDATE SKIP LOCKED'
            )->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $this->pdo->commit();
                return null;
            }
            $update = $this->pdo->prepare(
                'UPDATE support_mail_jobs SET attempts = attempts + 1,
                 available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE id = ?'
            );
            $update->execute([$row['id']]);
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
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE support_mail_jobs SET available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)
                 WHERE id = ? AND attempts = ?'
            );
        }
        $stmt->execute([$job['id'], $job['attempts']]);
    }
}
