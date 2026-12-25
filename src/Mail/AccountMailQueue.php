<?php

declare(strict_types=1);

namespace Fonitas\Platform\Mail;

use Fonitas\Platform\Installation\SqlDialect;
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
            VALUES (?,?,?,?)');
        $statement->execute([$email, $language, $purpose, SqlDialect::utcNow()]);
    }

    public function claim(): ?array
    {
        SqlDialect::beginWrite($this->pdo);
        try {
            $now = SqlDialect::utcNow();
            // Recover abandoned final attempts; no indefinitely retained failed requests.
            $prune = $this->pdo->prepare('DELETE FROM identity_mail_jobs WHERE id IN (SELECT id FROM (SELECT id FROM identity_mail_jobs WHERE attempts >= 3 AND available_at <= ? LIMIT 100) AS expired_jobs)');
            $prune->execute([$now]);
            $select = $this->pdo->prepare('SELECT id,email,language,purpose,attempts FROM identity_mail_jobs
                WHERE available_at <= ? AND attempts < 3 ORDER BY available_at,id LIMIT 1' . SqlDialect::forUpdate($this->pdo, true));
            $select->execute([$now]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $this->pdo->commit();
                return null;
            }
            $statement = $this->pdo->prepare('UPDATE identity_mail_jobs SET attempts=attempts+1,
                available_at=? WHERE id=?');
            $statement->execute([SqlDialect::utcAfter(300), $row['id']]);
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
            $stmt->execute([$job['id'], $job['attempts']]);
        } else {
            $stmt = $this->pdo->prepare('UPDATE identity_mail_jobs SET available_at=?
                WHERE id=? AND attempts=?');
            $stmt->execute([SqlDialect::utcAfter(60), $job['id'], $job['attempts']]);
        }
    }
}
