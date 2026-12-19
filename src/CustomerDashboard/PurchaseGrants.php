<?php
declare(strict_types=1);

namespace Fonitas\Platform\CustomerDashboard;

use PDO;

final class PurchaseGrants
{
    public function __construct(private readonly PDO $pdo) {}

    public function get(int $customer, string $application, string $license): ?array
    {
        $q = $this->pdo->prepare('SELECT id,grant_token,attached_at FROM oem_purchase_grants WHERE customer_id=? AND application_id=? AND license_id=?');
        $q->execute([$customer,$application,$license]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function reserve(int $customer, string $application, string $license): array
    {
        $q = $this->pdo->prepare('INSERT INTO oem_purchase_grants (customer_id,application_id,license_id,grant_token) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
        $q->execute([$customer,$application,$license,'fpg_'.bin2hex(random_bytes(32))]);
        return $this->get($customer,$application,$license) ?? throw new \RuntimeException('Grant reservation failed.');
    }

    public function markAttached(int $customer, string $application, string $license, #[\SensitiveParameter] string $token): void
    {
        $q = $this->pdo->prepare('UPDATE oem_purchase_grants SET attached_at=COALESCE(attached_at,CURRENT_TIMESTAMP) WHERE customer_id=? AND application_id=? AND license_id=? AND grant_token=?');
        $q->execute([$customer,$application,$license,$token]);
    }

    public function forget(int $customer, string $application, string $license, #[\SensitiveParameter] string $token): void
    {
        $q = $this->pdo->prepare('DELETE FROM oem_purchase_grants WHERE customer_id=? AND application_id=? AND license_id=? AND grant_token=?');
        $q->execute([$customer,$application,$license,$token]);
    }

    public function list(int $customer, string $application): array
    {
        return $this->listForApplications($customer, [$application]);
    }

    /** @param list<string> $applications */
    public function listForApplications(int $customer, array $applications): array
    {
        if ($applications === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($applications), '?'));
        $q = $this->pdo->prepare("SELECT application_id,license_id,attached_at,created_at FROM oem_purchase_grants
            WHERE customer_id=? AND application_id IN ({$placeholders}) ORDER BY id DESC LIMIT 50");
        $q->execute([$customer, ...$applications]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<string> $applications */
    public function findForApplications(int $customer, array $applications, string $license): ?array
    {
        if ($applications === []) {
            return null;
        }
        $placeholders = implode(',', array_fill(0, count($applications), '?'));
        $q = $this->pdo->prepare("SELECT id,application_id,grant_token,attached_at FROM oem_purchase_grants
            WHERE customer_id=? AND license_id=? AND application_id IN ({$placeholders}) LIMIT 2");
        $q->execute([$customer, $license, ...$applications]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : null;
    }
}
