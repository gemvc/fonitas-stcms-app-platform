<?php
declare(strict_types=1);

namespace Fonitas\Platform\CustomerDashboard;

use Fonitas\Platform\Installation\SqlDialect;
use Fonitas\Platform\Security\DataCipher;
use PDO;

final class PurchaseGrants
{
    private readonly DataCipher $cipher;

    public function __construct(private readonly PDO $pdo, ?DataCipher $cipher = null)
    {
        $this->cipher = $cipher ?? DataCipher::fromEnvironment();
    }

    public function get(int $customer, string $application, string $license): ?array
    {
        $q = $this->pdo->prepare('SELECT id,grant_token,attached_at FROM oem_purchase_grants WHERE customer_id=? AND application_id=? AND license_id=?');
        $q->execute([$customer, $application, $license]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['grant_token'] = $this->cipher->decrypt((string) $row['grant_token'], $this->aad($customer, $application, $license));
        return $row;
    }

    public function reserve(int $customer, string $application, string $license): array
    {
        $plainToken = 'fpg_' . bin2hex(random_bytes(32));
        $storedToken = $this->cipher->encrypt($plainToken, $this->aad($customer, $application, $license));
        $q = $this->pdo->prepare(SqlDialect::insertIgnoreSql(
            $this->pdo,
            'oem_purchase_grants',
            ['customer_id', 'application_id', 'license_id', 'grant_token'],
            ['customer_id', 'application_id', 'license_id'],
        ));
        $q->execute([$customer, $application, $license, $storedToken]);
        return $this->get($customer, $application, $license) ?? throw new \RuntimeException('Grant reservation failed.');
    }

    public function markAttached(int $customer, string $application, string $license, #[\SensitiveParameter] string $token): void
    {
        $row = $this->get($customer, $application, $license);
        if ($row === null || !hash_equals((string) $row['grant_token'], $token)) {
            return;
        }
        $q = $this->pdo->prepare('UPDATE oem_purchase_grants SET attached_at=COALESCE(attached_at,CURRENT_TIMESTAMP) WHERE id=?');
        $q->execute([(int) $row['id']]);
    }

    public function forget(int $customer, string $application, string $license, #[\SensitiveParameter] string $token): void
    {
        $row = $this->get($customer, $application, $license);
        if ($row === null || !hash_equals((string) $row['grant_token'], $token)) {
            return;
        }
        $q = $this->pdo->prepare('DELETE FROM oem_purchase_grants WHERE id=?');
        $q->execute([(int) $row['id']]);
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
        if (count($rows) !== 1) {
            return null;
        }
        $row = $rows[0];
        $row['grant_token'] = $this->cipher->decrypt((string) $row['grant_token'], $this->aad($customer, (string) $row['application_id'], $license));
        return $row;
    }

    private function aad(int $customer, string $application, string $license): string
    {
        return 'oem_purchase_grants:grant_token:' . $customer . ':' . $application . ':' . $license;
    }
}
