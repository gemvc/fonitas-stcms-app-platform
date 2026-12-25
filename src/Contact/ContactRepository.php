<?php

declare(strict_types=1);

namespace Fonitas\Platform\Contact;

use Fonitas\Platform\Security\DataCipher;
use PDO;

/** MySQL persistence for public contact form submissions. */
final class ContactRepository
{
    private const COLUMNS = 'id, sender_name, sender_email, subject, message, language, status, created_at';

    private readonly DataCipher $cipher;

    public function __construct(private readonly PDO $pdo, ?DataCipher $cipher = null)
    {
        $this->cipher = $cipher ?? DataCipher::fromEnvironment();
    }

    /** @param array{sender_name: string, sender_email: string, subject: string, message: string} $data */
    public function create(array $data, string $language): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO contact_messages (sender_name, sender_email, subject, message, language, status)
             VALUES (?, ?, ?, ?, ?, 'new')"
        );
        $stmt->execute([
            $this->cipher->encrypt($data['sender_name'], 'contact_messages:sender_name'),
            $this->cipher->encrypt($data['sender_email'], 'contact_messages:sender_email'),
            $this->cipher->encrypt($data['subject'], 'contact_messages:subject'),
            $this->cipher->encrypt($data['message'], 'contact_messages:message'),
            $language,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<ContactMessage> */
    public function listAll(?string $status = null, int $limit = 150): array
    {
        $bounded = max(1, min(200, $limit));
        if ($status !== null && in_array($status, ContactMessage::STATUSES, true)) {
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::COLUMNS . ' FROM contact_messages WHERE status = ? ORDER BY id DESC LIMIT ?'
            );
            $stmt->bindValue(1, $status);
            $stmt->bindValue(2, $bounded, PDO::PARAM_INT);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::COLUMNS . " FROM contact_messages ORDER BY CASE status WHEN 'new' THEN 1 WHEN 'read' THEN 2 WHEN 'archived' THEN 3 ELSE 4 END, id DESC LIMIT ?"
            );
            $stmt->bindValue(1, $bounded, PDO::PARAM_INT);
        }
        $stmt->execute();
        return array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function find(int $id): ?ContactMessage
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM contact_messages WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function updateStatus(int $id, string $status): bool
    {
        if ($id <= 0 || !in_array($status, ContactMessage::STATUSES, true)) {
            return false;
        }
        $stmt = $this->pdo->prepare('UPDATE contact_messages SET status = ? WHERE id = ?');
        $stmt->execute([$status, $id]);
        return $this->find($id) !== null;
    }

    public function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare('DELETE FROM contact_messages WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }

    /** @return array{all: int, new: int, read: int, archived: int} */
    public function statusCounts(): array
    {
        $counts = ['all' => 0, 'new' => 0, 'read' => 0, 'archived' => 0];
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS cnt FROM contact_messages GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $s = (string) $row['status'];
            $n = (int) $row['cnt'];
            if (isset($counts[$s])) {
                $counts[$s] = $n;
                $counts['all'] += $n;
            }
        }
        return $counts;
    }

    /** @return list<string> */
    public function ownerEmails(): array
    {
        $stmt = $this->pdo->query("SELECT email FROM identity_users WHERE role = 'owner' AND verified_at IS NOT NULL ORDER BY id ASC LIMIT 5");
        return $stmt !== false ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): ContactMessage
    {
        return new ContactMessage(
            (int) $row['id'],
            $this->cipher->decrypt((string) $row['sender_name'], 'contact_messages:sender_name'),
            $this->cipher->decrypt((string) $row['sender_email'], 'contact_messages:sender_email'),
            $this->cipher->decrypt((string) $row['subject'], 'contact_messages:subject'),
            $this->cipher->decrypt((string) $row['message'], 'contact_messages:message'),
            (string) $row['language'],
            (string) $row['status'],
            (string) $row['created_at'],
        );
    }
}
