<?php

declare(strict_types=1);

namespace Fonitas\Platform\Mail;

use PDO;
use Throwable;

/**
 * Local asynchronous delivery. Queue contains request metadata, not passwords
 * or plaintext tokens. The worker decides eligibility and issues the token.
 */
final class AccountMailQueue
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function enqueue(string $email, string $language, string $purpose): void
    {
        $statement = $this->pdo->prepare('INSERT INTO identity_mail_jobs (email,language,purpose,available_at)
            VALUES (?,?,?,UTC_TIMESTAMP())');
        $statement->execute([$email, $language, $purpose]);
    }

    public function claim(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            // Recover abandoned final attempts; no indefinitely retained failed requests.
            $this->pdo->exec('DELETE FROM identity_mail_jobs WHERE attempts >= 3 AND available_at <= UTC_TIMESTAMP() LIMIT 100');
            $row = $this->pdo->query('SELECT id,email,language,purpose,attempts FROM identity_mail_jobs
                WHERE available_at <= UTC_TIMESTAMP() AND attempts < 3 ORDER BY available_at,id LIMIT 1 FOR UPDATE SKIP LOCKED')->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $this->pdo->commit();
                return null;
            }
            $statement = $this->pdo->prepare('UPDATE identity_mail_jobs SET attempts=attempts+1,
                available_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE id=?');
            $statement->execute([$row['id']]);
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

    public function finish(array $job, bool $delivered): void
    {
        if ($delivered || $job['attempts'] >= self::MAX_ATTEMPTS) {
            $stmt = $this->pdo->prepare('DELETE FROM identity_mail_jobs WHERE id=? AND attempts=?');
        } else {
            $stmt = $this->pdo->prepare('UPDATE identity_mail_jobs SET available_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)
                WHERE id=? AND attempts=?');
        }
        $stmt->execute([$job['id'], $job['attempts']]);
    }
}
