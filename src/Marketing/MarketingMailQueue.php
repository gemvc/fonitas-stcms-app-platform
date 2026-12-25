<?php

declare(strict_types=1);

namespace Fonitas\Platform\Marketing;

use Fonitas\Platform\Installation\SqlDialect;
use PDO;

/** Claims and finalizes queued marketing email jobs for bin/mail-worker.php. */
final class MarketingMailQueue
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string, mixed>|null */
    public function claim(): ?array
    {
        SqlDialect::beginWrite($this->pdo);
        try {
            $now = SqlDialect::utcNow();
            $select = $this->pdo->prepare(
                'SELECT id, campaign_id, recipient_email, unsubscribe_token, attempts
                 FROM marketing_mail_jobs
                 WHERE sent_at IS NULL AND available_at <= ? AND attempts < ' . self::MAX_ATTEMPTS . '
                 ORDER BY id ASC LIMIT 1' . SqlDialect::forUpdate($this->pdo, true)
            );
            $select->execute([$now]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $this->pdo->commit();
                return null;
            }
            $upd = $this->pdo->prepare(
                'UPDATE marketing_mail_jobs SET attempts = attempts + 1, available_at = ? WHERE id = ?'
            );
            $upd->execute([SqlDialect::utcAfter(300), (int) $row['id']]);
            $this->pdo->commit();
            return $row;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $job */
    public function finish(array $job, bool $sent, ?string $errorClass = null): void
    {
        $jobId = (int) $job['id'];
        $campaignId = (int) $job['campaign_id'];
        $attempts = (int) ($job['attempts'] ?? 0) + 1;

        $this->pdo->beginTransaction();
        try {
            if ($sent) {
                $stmt = $this->pdo->prepare(
                    'UPDATE marketing_mail_jobs SET sent_at = CURRENT_TIMESTAMP, last_error = NULL WHERE id = ? AND sent_at IS NULL'
                );
                $stmt->execute([$jobId]);
                if ($stmt->rowCount() === 1) {
                    $this->pdo->prepare('UPDATE marketing_campaigns SET sent_count = sent_count + 1 WHERE id = ?')->execute([$campaignId]);
                }
            } else {
                $isTerminal = $attempts >= self::MAX_ATTEMPTS;
                $stmt = $this->pdo->prepare(
                    $isTerminal
                        ? 'UPDATE marketing_mail_jobs SET last_error = ?, attempts = ' . (self::MAX_ATTEMPTS + 1) . ' WHERE id = ? AND sent_at IS NULL AND attempts = ?'
                        : 'UPDATE marketing_mail_jobs SET last_error = ? WHERE id = ? AND sent_at IS NULL AND attempts = ?'
                );
                $stmt->execute([
                    $errorClass !== null ? substr($errorClass, 0, 250) : 'Send failed',
                    $jobId,
                    $attempts,
                ]);
                if ($stmt->rowCount() === 1 && $isTerminal) {
                    $this->pdo->prepare('UPDATE marketing_campaigns SET failed_count = failed_count + 1 WHERE id = ?')->execute([$campaignId]);
                }
            }

            // Mark campaign completed if no pending retryable jobs remain.
            $pending = $this->pdo->prepare(
                'SELECT COUNT(*) FROM marketing_mail_jobs WHERE campaign_id = ? AND sent_at IS NULL AND attempts < ' . self::MAX_ATTEMPTS
            );
            $pending->execute([$campaignId]);
            if ((int) $pending->fetchColumn() === 0) {
                $this->pdo->prepare("UPDATE marketing_campaigns SET status = 'completed' WHERE id = ? AND status <> 'completed'")->execute([$campaignId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
