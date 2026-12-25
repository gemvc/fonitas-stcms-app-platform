<?php

declare(strict_types=1);

namespace Fonitas\Platform\Contact;

use Fonitas\Platform\Installation\SqlDialect;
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
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$messageId, $recipientEmail, $language, SqlDialect::utcNow()]);
    }

    /** @return array<string, mixed>|null */
    public function claim(): ?array
    {
        SqlDialect::beginWrite($this->pdo);
        try {
            $now = SqlDialect::utcNow();
            $prune = $this->pdo->prepare('DELETE FROM contact_mail_jobs WHERE id IN (SELECT id FROM (SELECT id FROM contact_mail_jobs WHERE attempts >= 3 AND available_at <= ? LIMIT 100) AS expired_jobs)');
            $prune->execute([$now]);
            $select = $this->pdo->prepare(
                'SELECT id, message_id, recipient_email, language, attempts
                 FROM contact_mail_jobs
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
                'UPDATE contact_mail_jobs SET attempts = attempts + 1,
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
            $stmt = $this->pdo->prepare('DELETE FROM contact_mail_jobs WHERE id = ? AND attempts = ?');
            $stmt->execute([$job['id'], $job['attempts']]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE contact_mail_jobs SET available_at = ?
                 WHERE id = ? AND attempts = ?'
            );
            $stmt->execute([SqlDialect::utcAfter(60), $job['id'], $job['attempts']]);
        }
    }
}
