<?php

declare(strict_types=1);

namespace Fonitas\Platform\Administration;

use Fonitas\Platform\Identity\Role;
use PDO;

/** Owner-scoped read and session-revocation operations for local accounts and per-app metrics. */
final class CustomerDirectory
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{total_users: int, verified_users: int, pending_users: int, support_users: int, owner_users: int, checkout_attempts: int, purchase_grants: int, open_tickets: int} */
    public function summary(): array
    {
        $users = $this->pdo->query(
            "SELECT
                COUNT(*) AS total_users,
                SUM(CASE WHEN verified_at IS NOT NULL THEN 1 ELSE 0 END) AS verified_users,
                SUM(CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END) AS pending_users,
                SUM(CASE WHEN role = 'support' THEN 1 ELSE 0 END) AS support_users,
                SUM(CASE WHEN role = 'owner' THEN 1 ELSE 0 END) AS owner_users
             FROM identity_users"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $checkouts = (int) $this->pdo->query('SELECT COUNT(*) FROM commerce_checkout_attempts')->fetchColumn();
        $grants = (int) $this->pdo->query('SELECT COUNT(*) FROM oem_purchase_grants')->fetchColumn();
        $openTickets = (int) $this->pdo->query("SELECT COUNT(*) FROM support_tickets WHERE status = 'open'")->fetchColumn();

        return [
            'total_users' => (int) ($users['total_users'] ?? 0),
            'verified_users' => (int) ($users['verified_users'] ?? 0),
            'pending_users' => (int) ($users['pending_users'] ?? 0),
            'support_users' => (int) ($users['support_users'] ?? 0),
            'owner_users' => (int) ($users['owner_users'] ?? 0),
            'checkout_attempts' => $checkouts,
            'purchase_grants' => $grants,
            'open_tickets' => $openTickets,
        ];
    }

    /**
     * Bounded list of local accounts with checkout and license grant counts.
     *
     * @return list<array{id: int, email: string, role: string, verified: bool, created_at: string, checkouts: int, grants: int}>
     */
    public function listAccounts(int $limit = 100): array
    {
        $bounded = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.email, u.role, u.verified_at, u.created_at,
                    (SELECT COUNT(*) FROM commerce_checkout_attempts c WHERE c.customer_id = u.id) AS checkouts,
                    (SELECT COUNT(*) FROM oem_purchase_grants g WHERE g.customer_id = u.id) AS grants
             FROM identity_users u
             ORDER BY u.id DESC
             LIMIT ?'
        );
        $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'role' => (string) $row['role'],
                'verified' => $row['verified_at'] !== null,
                'created_at' => (string) $row['created_at'],
                'checkouts' => (int) $row['checkouts'],
                'grants' => (int) $row['grants'],
            ];
        }
        return $rows;
    }

    /**
     * Recent customer member accounts for the owner overview.
     *
     * @return list<array{id: int, email: string, role: string, verified: bool, created_at: string}>
     */
    public function listMembers(int $limit = 8): array
    {
        $bounded = max(1, min(50, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, email, role, verified_at, created_at
             FROM identity_users
             WHERE role = 'customer'
             ORDER BY id DESC
             LIMIT ?"
        );
        $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'role' => (string) $row['role'],
                'verified' => $row['verified_at'] !== null,
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $rows;
    }

    /**
     * Invalidate all active sessions for a non-owner local account (customer or support).
     * Never mutates owner accounts or promotes roles over HTTP.
     */
    public function revokeCustomerSessions(int $customerId): bool
    {
        if ($customerId <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE identity_users SET auth_version = auth_version + 1 WHERE id = ? AND role <> ?'
        );
        $stmt->execute([$customerId, Role::Owner->value]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Per-application local commerce counts keyed by application UUID.
     *
     * @return array<string, array{checkouts: int, grants: int}>
     */
    public function applicationStats(): array
    {
        $stats = [];
        foreach ($this->pdo->query('SELECT application_id, COUNT(*) AS cnt FROM commerce_checkout_attempts GROUP BY application_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $appId = (string) $row['application_id'];
            $stats[$appId] = ['checkouts' => (int) $row['cnt'], 'grants' => 0];
        }
        foreach ($this->pdo->query('SELECT application_id, COUNT(*) AS cnt FROM oem_purchase_grants GROUP BY application_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $appId = (string) $row['application_id'];
            $stats[$appId]['checkouts'] ??= 0;
            $stats[$appId]['grants'] = (int) $row['cnt'];
        }
        return $stats;
    }
}
