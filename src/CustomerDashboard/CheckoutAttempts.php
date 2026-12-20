<?php
declare(strict_types=1);

namespace Fonitas\Platform\CustomerDashboard;

use Fonitas\Platform\FonitasIntegration\CheckoutReceipt;
use Fonitas\Platform\Identity\Account;
use PDO;

/** A local retry journal, never a ledger, purchase record or license store. */
final class CheckoutAttempts
{
    public function __construct(private readonly PDO $pdo) {}

    public function reserve(Account $account, string $application, string $offer): array
    {
        $insert = $this->pdo->prepare('INSERT INTO commerce_checkout_attempts (customer_id,application_id,offer_id,buyer_email,idempotency_key)
            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
        $insert->execute([$account->id,$application,$offer,$account->email,bin2hex(random_bytes(32))]);
        return $this->find($account,$application,$offer) ?? throw new \RuntimeException('Checkout reservation failed.');
    }

    public function find(Account $account, string $application, string $offer): ?array
    {
        $select = $this->pdo->prepare('SELECT id,buyer_email,idempotency_key FROM commerce_checkout_attempts
            WHERE customer_id=? AND application_id=? AND offer_id=?');
        $select->execute([$account->id,$application,$offer]);
        $attempt = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($attempt)) {
            return null;
        }
        if ($attempt['buyer_email'] !== $account->email) {
            throw new \RuntimeException('Checkout identity changed.');
        }
        return $attempt;
    }

    public function record(int $id, CheckoutReceipt $receipt): void
    {
        $stmt = $this->pdo->prepare('UPDATE commerce_checkout_attempts SET central_checkout_id=?,provider=?,accepted_at=COALESCE(accepted_at,CURRENT_TIMESTAMP)
            WHERE id=? AND (central_checkout_id IS NULL OR central_checkout_id=?) AND (provider IS NULL OR provider=?)');
        $stmt->execute([$receipt->id,$receipt->provider,$id,$receipt->id,$receipt->provider]);
        $read = $this->pdo->prepare('SELECT central_checkout_id,provider FROM commerce_checkout_attempts WHERE id=?');
        $read->execute([$id]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['central_checkout_id'] !== $receipt->id || $row['provider'] !== $receipt->provider) {
            throw new \RuntimeException('Conflicting central reference.');
        }
    }

    public function replaceAttempt(int $id, #[\SensitiveParameter] string $newKey, CheckoutReceipt $receipt): void
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $newKey) !== 1) {
            throw new \InvalidArgumentException('Invalid replacement idempotency key.');
        }
        $stmt = $this->pdo->prepare('UPDATE commerce_checkout_attempts SET idempotency_key=?,central_checkout_id=?,provider=?,accepted_at=CURRENT_TIMESTAMP WHERE id=?');
        $stmt->execute([$newKey, $receipt->id, $receipt->provider, $id]);
    }

    public function history(int $customer, string $application): array
    {
        return $this->historyForApplications($customer, [$application]);
    }

    /** @param list<string> $applications */
    public function historyForApplications(int $customer, array $applications): array
    {
        if ($applications === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($applications), '?'));
        $stmt = $this->pdo->prepare("SELECT application_id,offer_id,central_checkout_id,provider,created_at,accepted_at FROM commerce_checkout_attempts
            WHERE customer_id=? AND application_id IN ({$placeholders}) ORDER BY id DESC LIMIT 50");
        $stmt->execute([$customer, ...$applications]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
