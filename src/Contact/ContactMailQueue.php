<?php

declare(strict_types=1);

namespace Fonitas\Platform\Contact;

use PDO;
use Throwable;

/** Asynchronous SMTP queue for public contact form notifications. */
final class ContactMailQueue
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function enqueue(int $messageId, string $recipientEmail, string $language): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO contact_mail_jobs (message_id, recipient_email, language, available_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP())'
        );
        $stmt->execute([$messageId, $recipientEmail, $language]);
    }

    /** @return array<string, mixed>|null */
    public function claim(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM contact_mail_jobs WHERE attempts >= 3 AND available_at <= UTC_TIMESTAMP() LIMIT 100');
            $row = $this->pdo->query(
                'SELECT id, message_id, recipient_email, language, attempts
                 FROM contact_mail_jobs
                 WHERE available_at <= UTC_TIMESTAMP() AND attempts < 3
                 ORDER BY available_at, id LIMIT 1 FOR UPDATE SKIP LOCKED'
            )->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $this->pdo->commit();
                return null;
            }
            $update = $this->pdo->prepare(
                'UPDATE contact_mail_jobs SET attempts = attempts + 1,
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
            $stmt = $this->pdo->prepare('DELETE FROM contact_mail_jobs WHERE id = ? AND attempts = ?');
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE contact_mail_jobs SET available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)
                 WHERE id = ? AND attempts = ?'
            );
        }
        $stmt->execute([$job['id'], $job['attempts']]);
    }
}
