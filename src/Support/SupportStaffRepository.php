<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

use Fonitas\Platform\Identity\Role;
use Fonitas\Platform\Installation\SqlDialect;
use PDO;
use Throwable;

/** Owner-managed support staff lifecycle and per-agent ticket performance metrics. */
final class SupportStaffRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * All verified support agents and owners eligible to be assigned tickets.
     *
     * @return list<array{id: int, email: string, role: string}>
     */
    public function listAssignableAgents(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, email, role FROM identity_users
             WHERE role IN ('support', 'owner') AND verified_at IS NOT NULL
             ORDER BY CASE role WHEN 'support' THEN 1 WHEN 'owner' THEN 2 ELSE 3 END, email ASC"
        );
        $list = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $list[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'role' => (string) $row['role'],
            ];
        }
        return $list;
    }

    /**
     * Verified support staff and owners with ticket tracking performance metrics.
     *
     * @return list<array{id: int, email: string, role: string, assigned_open: int, assigned_answered: int, assigned_closed: int, total_replies: int, avg_first_response_minutes: ?int}>
     */
    public function listStaffWithStats(): array
    {
        $diffExpr = SqlDialect::minutesDiffExpr($this->pdo, 't.created_at', 't.first_response_at');
        $stmt = $this->pdo->query(
            "SELECT u.id, u.email, u.role,
                    (SELECT COUNT(*) FROM support_tickets t WHERE t.assigned_to = u.id AND t.status = 'open') AS assigned_open,
                    (SELECT COUNT(*) FROM support_tickets t WHERE t.assigned_to = u.id AND t.status = 'answered') AS assigned_answered,
                    (SELECT COUNT(*) FROM support_tickets t WHERE t.assigned_to = u.id AND t.status = 'closed') AS assigned_closed,
                    (SELECT COUNT(*) FROM support_messages m WHERE m.author_id = u.id AND m.author_role IN ('support', 'owner')) AS total_replies,
                    (SELECT ROUND(AVG({$diffExpr}))
                     FROM support_tickets t
                     WHERE t.assigned_to = u.id AND t.first_response_at IS NOT NULL) AS avg_first_response_minutes
             FROM identity_users u
             WHERE u.role IN ('support', 'owner') AND u.verified_at IS NOT NULL
             ORDER BY CASE u.role WHEN 'support' THEN 1 WHEN 'owner' THEN 2 ELSE 3 END, u.id ASC"
        );
        $list = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $avg = $row['avg_first_response_minutes'];
            $list[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'role' => (string) $row['role'],
                'assigned_open' => (int) $row['assigned_open'],
                'assigned_answered' => (int) $row['assigned_answered'],
                'assigned_closed' => (int) $row['assigned_closed'],
                'total_replies' => (int) $row['total_replies'],
                'avg_first_response_minutes' => $avg !== null ? (int) $avg : null,
            ];
        }
        return $list;
    }

    /**
     * Verified customer accounts that can be promoted to support staff by the owner.
     *
     * @return list<array{id: int, email: string}>
     */
    public function listEligibleCustomers(int $limit = 100): array
    {
        $bounded = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, email FROM identity_users
             WHERE role = 'customer' AND verified_at IS NOT NULL AND password_hash IS NOT NULL
             ORDER BY email ASC LIMIT ?"
        );
        $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        $stmt->execute();
        $list = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $list[] = ['id' => (int) $row['id'], 'email' => (string) $row['email']];
        }
        return $list;
    }

    /** Promote a verified customer to support staff and rotate their session version. Never touches owners. */
    public function addSupportStaff(string $email): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE identity_users
             SET role = ?, auth_version = auth_version + 1
             WHERE email = ? AND role = ? AND verified_at IS NOT NULL AND password_hash IS NOT NULL'
        );
        $stmt->execute([Role::Support->value, $email, Role::Customer->value]);
        return $stmt->rowCount() === 1;
    }

    /** Demote a support staff member back to customer, revoke sessions, and unassign open/answered tickets. */
    public function removeSupportStaff(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE identity_users
                 SET role = ?, auth_version = auth_version + 1
                 WHERE id = ? AND role = ?'
            );
            $stmt->execute([Role::Customer->value, $userId, Role::Support->value]);
            if ($stmt->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }
            $unassign = $this->pdo->prepare(
                "UPDATE support_tickets SET assigned_to = NULL
                 WHERE assigned_to = ? AND status IN ('open', 'answered')"
            );
            $unassign->execute([$userId]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function isAssignableAgent(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM identity_users WHERE id = ? AND role IN ('support', 'owner') AND verified_at IS NOT NULL"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }
}
