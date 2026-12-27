<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

use Fonitas\Platform\Identity\Role;
use Fonitas\Platform\Installation\SqlDialect;
use Fonitas\Platform\Security\DataCipher;
use PDO;
use Throwable;

/** Transactional MySQL storage for application-scoped support tickets, assignments, messages, and analytics. */
final class TicketRepository
{
    private const BASE_SELECT =
        'SELECT t.id, t.customer_id, u.email AS customer_email, t.assigned_to, a.email AS assigned_email,
                t.application_id, t.subject, t.priority, t.status, t.language,
                t.last_message_at, t.first_response_at, t.closed_at, t.created_at,
                (SELECT COUNT(*) FROM support_messages m WHERE m.ticket_id = t.id) AS message_count
         FROM support_tickets t
         INNER JOIN identity_users u ON u.id = t.customer_id
         LEFT JOIN identity_users a ON a.id = t.assigned_to';

    private readonly DataCipher $cipher;

    public function __construct(private readonly PDO $pdo, ?DataCipher $cipher = null)
    {
        $this->cipher = $cipher ?? DataCipher::fromEnvironment();
    }

    /**
     * Create a ticket and its initial customer message atomically.
     *
     * @param array{subject: string, priority: string, application_id: ?string, message: string} $data
     */
    public function create(int $customerId, string $language, array $data): int
    {
        SqlDialect::beginWrite($this->pdo);
        try {
            $now = SqlDialect::utcNow();
            $stmt = $this->pdo->prepare(
                "INSERT INTO support_tickets (customer_id, application_id, subject, priority, status, language, last_message_at)
                 VALUES (?, ?, ?, ?, 'open', ?, ?)"
            );
            $stmt->execute([
                $customerId,
                $data['application_id'],
                $this->cipher->encrypt($data['subject'], 'support_tickets:subject:' . $customerId),
                $data['priority'],
                $language,
                $now,
            ]);
            $ticketId = (int) $this->pdo->lastInsertId();

            $msg = $this->pdo->prepare(
                "INSERT INTO support_messages (ticket_id, author_id, author_role, body)
                 VALUES (?, ?, 'customer', ?)"
            );
            $msg->execute([$ticketId, $customerId, $this->cipher->encrypt($data['message'], 'support_messages:body:' . $ticketId)]);
            $this->pdo->commit();
            return $ticketId;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<Ticket> */
    public function listForCustomer(int $customerId, int $limit = 100): array
    {
        $bounded = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            self::BASE_SELECT . ' WHERE t.customer_id = ? ORDER BY t.last_message_at DESC, t.id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $customerId, PDO::PARAM_INT);
        $stmt->bindValue(2, $bounded, PDO::PARAM_INT);
        $stmt->execute();
        return array_map($this->hydrateTicket(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param list<string>|null $allowedApplicationIds Null = all apps; empty array = deny all; non-empty = restrict to listed UUIDs.
     * @return list<Ticket>
     */
    public function listForAdmin(
        ?string $status = null,
        ?string $assigneeFilter = null,
        ?int $viewerId = null,
        int $limit = 150,
        ?array $allowedApplicationIds = null,
    ): array {
        if ($allowedApplicationIds === []) {
            return [];
        }
        $bounded = max(1, min(200, $limit));
        $where = [];
        $params = [];
        if ($allowedApplicationIds !== null) {
            $placeholders = implode(',', array_fill(0, count($allowedApplicationIds), '?'));
            $where[] = "t.application_id IN ({$placeholders})";
            foreach ($allowedApplicationIds as $appId) {
                $params[] = $appId;
            }
        }
        if ($status !== null && in_array($status, Ticket::STATUSES, true)) {
            $where[] = 't.status = ?';
            $params[] = $status;
        }
        if ($assigneeFilter === 'unassigned') {
            $where[] = 't.assigned_to IS NULL';
        } elseif ($assigneeFilter === 'me' && $viewerId !== null) {
            $where[] = 't.assigned_to = ?';
            $params[] = $viewerId;
        } elseif ($assigneeFilter !== null && ctype_digit($assigneeFilter) && (int) $assigneeFilter > 0) {
            $where[] = 't.assigned_to = ?';
            $params[] = (int) $assigneeFilter;
        }

        $sql = self::BASE_SELECT;
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY CASE t.status WHEN 'open' THEN 1 WHEN 'answered' THEN 2 WHEN 'closed' THEN 3 ELSE 4 END, CASE t.priority WHEN 'high' THEN 1 WHEN 'normal' THEN 2 WHEN 'low' THEN 3 ELSE 4 END, t.last_message_at DESC, t.id DESC LIMIT ?";

        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p, is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue($idx, $bounded, PDO::PARAM_INT);
        $stmt->execute();
        return array_map($this->hydrateTicket(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findForCustomer(int $ticketId, int $customerId): ?Ticket
    {
        if ($ticketId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(self::BASE_SELECT . ' WHERE t.id = ? AND t.customer_id = ?');
        $stmt->execute([$ticketId, $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrateTicket($row) : null;
    }

    public function findById(int $ticketId): ?Ticket
    {
        if ($ticketId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(self::BASE_SELECT . ' WHERE t.id = ?');
        $stmt->execute([$ticketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrateTicket($row) : null;
    }

    /** @return list<TicketMessage> */
    public function messages(int $ticketId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT m.id, m.ticket_id, m.author_id, COALESCE(u.email, 'staff') AS author_email, m.author_role, m.body, m.created_at
             FROM support_messages m
             LEFT JOIN identity_users u ON u.id = m.author_id
             WHERE m.ticket_id = ?
             ORDER BY m.id ASC"
        );
        $stmt->execute([$ticketId]);
        $list = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tid = (int) $row['ticket_id'];
            $list[] = new TicketMessage(
                (int) $row['id'],
                $tid,
                (int) $row['author_id'],
                (string) $row['author_email'],
                (string) $row['author_role'],
                $this->cipher->decrypt((string) $row['body'], 'support_messages:body:' . $tid),
                (string) $row['created_at'],
            );
        }
        return $list;
    }

    /** Append a reply, transition status, record first staff response time, and auto-assign unassigned tickets. */
    public function addReply(int $ticketId, int $authorId, Role $authorRole, string $body): bool
    {
        SqlDialect::beginWrite($this->pdo);
        try {
            $check = $this->pdo->prepare('SELECT status, assigned_to FROM support_tickets WHERE id = ?' . SqlDialect::forUpdate($this->pdo));
            $check->execute([$ticketId]);
            $row = $check->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['status'] === 'closed') {
                $this->pdo->rollBack();
                return false;
            }
            $insert = $this->pdo->prepare(
                'INSERT INTO support_messages (ticket_id, author_id, author_role, body) VALUES (?, ?, ?, ?)'
            );
            $insert->execute([$ticketId, $authorId, $authorRole->value, $this->cipher->encrypt($body, 'support_messages:body:' . $ticketId)]);
            $now = SqlDialect::utcNow();
            $isStaff = $authorRole === Role::Owner || $authorRole === Role::Support;
            if ($isStaff) {
                $update = $this->pdo->prepare(
                    "UPDATE support_tickets
                     SET status = 'answered',
                         last_message_at = ?,
                         first_response_at = COALESCE(first_response_at, ?),
                         assigned_to = COALESCE(assigned_to, ?)
                     WHERE id = ?"
                );
                $update->execute([$now, $now, $authorId > 0 ? $authorId : null, $ticketId]);
            } else {
                $update = $this->pdo->prepare(
                    "UPDATE support_tickets SET status = 'open', last_message_at = ? WHERE id = ?"
                );
                $update->execute([$now, $ticketId]);
            }
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function updateStatus(int $ticketId, string $status): bool
    {
        if ($ticketId <= 0 || !in_array($status, Ticket::STATUSES, true)) {
            return false;
        }
        if ($status === 'closed') {
            $stmt = $this->pdo->prepare("UPDATE support_tickets SET status = 'closed', closed_at = COALESCE(closed_at, ?) WHERE id = ?");
            $stmt->execute([SqlDialect::utcNow(), $ticketId]);
        } else {
            $stmt = $this->pdo->prepare('UPDATE support_tickets SET status = ?, closed_at = NULL WHERE id = ?');
            $stmt->execute([$status, $ticketId]);
        }
        return $this->findById($ticketId) !== null;
    }

    public function assignTicket(int $ticketId, ?int $agentId): bool
    {
        if ($ticketId <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare('UPDATE support_tickets SET assigned_to = ? WHERE id = ?');
        $stmt->bindValue(1, $agentId, $agentId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(2, $ticketId, PDO::PARAM_INT);
        $stmt->execute();
        return $this->findById($ticketId) !== null;
    }

    /**
     * @param list<string>|null $allowedApplicationIds Null = all apps; empty array = deny all; non-empty = restrict to listed UUIDs.
     * @return array{all: int, open: int, answered: int, closed: int}
     */
    public function statusCounts(?array $allowedApplicationIds = null): array
    {
        $counts = ['all' => 0, 'open' => 0, 'answered' => 0, 'closed' => 0];
        if ($allowedApplicationIds === []) {
            return $counts;
        }

        if ($allowedApplicationIds === null) {
            $rows = $this->pdo->query('SELECT status, COUNT(*) AS cnt FROM support_tickets GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $placeholders = implode(',', array_fill(0, count($allowedApplicationIds), '?'));
            $stmt = $this->pdo->prepare("SELECT status, COUNT(*) AS cnt FROM support_tickets WHERE application_id IN ({$placeholders}) GROUP BY status");
            $stmt->execute($allowedApplicationIds);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($rows as $row) {
            $s = (string) $row['status'];
            $n = (int) $row['cnt'];
            if (isset($counts[$s])) {
                $counts[$s] = $n;
                $counts['all'] += $n;
            }
        }
        return $counts;
    }

    /**
     * Global ticket tracking KPIs for Owner & Support dashboard.
     *
     * @return array{total: int, open: int, answered: int, closed: int, unassigned_open: int, high_priority_open: int, avg_first_response_minutes: ?int, resolution_rate: int}
     */
    public function analytics(): array
    {
        $diffExpr = SqlDialect::minutesDiffExpr($this->pdo, 'created_at', 'first_response_at');
        $row = $this->pdo->query(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_cnt,
                SUM(CASE WHEN status = 'answered' THEN 1 ELSE 0 END) AS answered_cnt,
                SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_cnt,
                SUM(CASE WHEN status = 'open' AND assigned_to IS NULL THEN 1 ELSE 0 END) AS unassigned_open,
                SUM(CASE WHEN status IN ('open', 'answered') AND priority = 'high' THEN 1 ELSE 0 END) AS high_priority_open,
                ROUND(AVG(CASE WHEN first_response_at IS NOT NULL THEN {$diffExpr} END)) AS avg_resp
             FROM support_tickets"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $total = (int) ($row['total'] ?? 0);
        $closed = (int) ($row['closed_cnt'] ?? 0);
        $avgResp = $row['avg_resp'] ?? null;

        return [
            'total' => $total,
            'open' => (int) ($row['open_cnt'] ?? 0),
            'answered' => (int) ($row['answered_cnt'] ?? 0),
            'closed' => $closed,
            'unassigned_open' => (int) ($row['unassigned_open'] ?? 0),
            'high_priority_open' => (int) ($row['high_priority_open'] ?? 0),
            'avg_first_response_minutes' => $avgResp !== null ? (int) $avgResp : null,
            'resolution_rate' => $total > 0 ? (int) round(($closed / $total) * 100) : 0,
        ];
    }

    /** @return list<string> */
    public function staffNotificationEmails(): array
    {
        $stmt = $this->pdo->query(
            "SELECT email FROM identity_users
             WHERE role IN ('support', 'owner') AND verified_at IS NOT NULL
             ORDER BY CASE role WHEN 'support' THEN 1 WHEN 'owner' THEN 2 ELSE 3 END, id ASC LIMIT 10"
        );
        return $stmt !== false ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    /** @param array<string, mixed> $row */
    private function hydrateTicket(array $row): Ticket
    {
        $customerId = (int) $row['customer_id'];
        return new Ticket(
            (int) $row['id'],
            $customerId,
            (string) $row['customer_email'],
            $row['assigned_to'] !== null ? (int) $row['assigned_to'] : null,
            is_string($row['assigned_email']) && $row['assigned_email'] !== '' ? $row['assigned_email'] : null,
            is_string($row['application_id']) && $row['application_id'] !== '' ? $row['application_id'] : null,
            $this->cipher->decrypt((string) $row['subject'], 'support_tickets:subject:' . $customerId),
            (string) $row['priority'],
            (string) $row['status'],
            (string) $row['language'],
            (string) $row['last_message_at'],
            is_string($row['first_response_at']) && $row['first_response_at'] !== '' ? $row['first_response_at'] : null,
            is_string($row['closed_at']) && $row['closed_at'] !== '' ? $row['closed_at'] : null,
            (string) $row['created_at'],
            (int) ($row['message_count'] ?? 0),
        );
    }
}
