<?php

declare(strict_types=1);

namespace Fonitas\Platform\Security;

use Fonitas\Platform\Configuration\Environment;
use PDO;
use RuntimeException;

/**
 * Idempotent zero-downtime key rotator for all DataCipher-protected database
 * columns and private server-side token files.
 *
 * Typical rotation runbook:
 *  1. Move current APP_ENCRYPTION_KEY to APP_ENCRYPTION_KEY_PREVIOUS.
 *  2. Set a fresh 32-byte base64 key in APP_ENCRYPTION_KEY.
 *  3. Run `php bin/rotate-encryption-key.php --dry-run` then without `--dry-run`.
 *  4. Remove APP_ENCRYPTION_KEY_PREVIOUS once all rows/files report 0 rotated.
 */
final class KeyRotator
{
    public function __construct(private readonly DataCipher $cipher)
    {
        if (!$cipher->isEnabled()) {
            throw new RuntimeException('APP_ENCRYPTION_KEY must be configured before rotating keys.');
        }
    }

    /**
     * Re-encrypt legacy plaintext or previous-key rows across all sensitive tables.
     *
     * @return array<string, array{rotated: int, skipped: int}>
     */
    public function rotateDatabase(PDO $pdo, bool $dryRun = false): array
    {
        return [
            'oem_purchase_grants' => $this->rotatePurchaseGrants($pdo, $dryRun),
            'contact_messages' => $this->rotateContactMessages($pdo, $dryRun),
            'support_tickets' => $this->rotateSupportTickets($pdo, $dryRun),
            'support_messages' => $this->rotateSupportMessages($pdo, $dryRun),
        ];
    }

    /**
     * Re-encrypt all private token JSON files (central sessions, panel staff
     * assertions, and application bindings) atomically with 0600 permissions.
     *
     * @return array<string, array{rotated: int, skipped: int}>
     */
    public function rotateFiles(string $root, bool $dryRun = false): array
    {
        $report = [];
        $varDir = rtrim($root, '/') . '/var';

        // 1. Central session files (owner + per-slot staff sessions)
        $centralFiles = [];
        $defaultCentral = Environment::value('FONITAS_DEVELOPER_SESSION_FILE', $varDir . '/developer-central-session.json');
        if (is_file($defaultCentral)) {
            $centralFiles[] = $defaultCentral;
        }
        $slotMatches = glob($varDir . '/panel-central-*.json');
        if (is_array($slotMatches)) {
            foreach ($slotMatches as $f) {
                if (is_file($f) && !in_array($f, $centralFiles, true)) {
                    $centralFiles[] = $f;
                }
            }
        }
        $centralRotated = 0;
        $centralSkipped = 0;
        foreach ($centralFiles as $path) {
            $res = $this->rotateCentralSessionFile($path, $dryRun);
            $centralRotated += $res['rotated'];
            $centralSkipped += $res['skipped'];
        }
        $report['central_sessions'] = ['rotated' => $centralRotated, 'skipped' => $centralSkipped];

        // 2. Panel staff assertion cache
        $panelPath = Environment::value('FONITAS_PANEL_STAFF_SESSION_FILE', $varDir . '/panel-staff-sessions.json');
        $report['panel_staff_sessions'] = is_file($panelPath)
            ? $this->rotatePanelStaffFile($panelPath, $dryRun)
            : ['rotated' => 0, 'skipped' => 0];

        // 3. Application binding store
        $bindingPath = Environment::value('FONITAS_BINDING_FILE', $varDir . '/fonitas-binding.json');
        $report['bindings'] = is_file($bindingPath)
            ? $this->rotateBindingFile($bindingPath, $dryRun)
            : ['rotated' => 0, 'skipped' => 0];

        return $report;
    }

    /** @return array{rotated: int, skipped: int} */
    private function rotatePurchaseGrants(PDO $pdo, bool $dryRun): array
    {
        if (!$this->tableExists($pdo, 'oem_purchase_grants')) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $rotated = 0;
        $skipped = 0;
        $rows = $pdo->query('SELECT id, customer_id, application_id, license_id, grant_token FROM oem_purchase_grants ORDER BY id ASC');
        if ($rows === false) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $update = $pdo->prepare('UPDATE oem_purchase_grants SET grant_token = ? WHERE id = ?');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $aad = 'oem_purchase_grants:grant_token:' . (int) $row['customer_id'] . ':' . (string) $row['application_id'] . ':' . (string) $row['license_id'];
            $next = $this->cipher->reencrypt((string) $row['grant_token'], $aad);
            if ($next === null) {
                $skipped++;
                continue;
            }
            if (!$dryRun) {
                $update->execute([$next, (int) $row['id']]);
            }
            $rotated++;
        }
        return ['rotated' => $rotated, 'skipped' => $skipped];
    }

    /** @return array{rotated: int, skipped: int} */
    private function rotateContactMessages(PDO $pdo, bool $dryRun): array
    {
        if (!$this->tableExists($pdo, 'contact_messages')) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $rotated = 0;
        $skipped = 0;
        $rows = $pdo->query('SELECT id, sender_name, sender_email, subject, message FROM contact_messages ORDER BY id ASC');
        if ($rows === false) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $update = $pdo->prepare(
            'UPDATE contact_messages SET sender_name = ?, sender_email = ?, subject = ?, message = ? WHERE id = ?'
        );
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols = ['sender_name', 'sender_email', 'subject', 'message'];
            $changed = false;
            $values = [];
            foreach ($cols as $col) {
                $cur = (string) $row[$col];
                $next = $this->cipher->reencrypt($cur, 'contact_messages:' . $col);
                if ($next !== null) {
                    $changed = true;
                    $values[] = $next;
                } else {
                    $values[] = $cur;
                }
            }
            if (!$changed) {
                $skipped++;
                continue;
            }
            if (!$dryRun) {
                $values[] = (int) $row['id'];
                $update->execute($values);
            }
            $rotated++;
        }
        return ['rotated' => $rotated, 'skipped' => $skipped];
    }

    /** @return array{rotated: int, skipped: int} */
    private function rotateSupportTickets(PDO $pdo, bool $dryRun): array
    {
        if (!$this->tableExists($pdo, 'support_tickets')) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $rotated = 0;
        $skipped = 0;
        $rows = $pdo->query('SELECT id, customer_id, subject FROM support_tickets ORDER BY id ASC');
        if ($rows === false) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $update = $pdo->prepare('UPDATE support_tickets SET subject = ? WHERE id = ?');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $aad = 'support_tickets:subject:' . (int) $row['customer_id'];
            $next = $this->cipher->reencrypt((string) $row['subject'], $aad);
            if ($next === null) {
                $skipped++;
                continue;
            }
            if (!$dryRun) {
                $update->execute([$next, (int) $row['id']]);
            }
            $rotated++;
        }
        return ['rotated' => $rotated, 'skipped' => $skipped];
    }

    /** @return array{rotated: int, skipped: int} */
    private function rotateSupportMessages(PDO $pdo, bool $dryRun): array
    {
        if (!$this->tableExists($pdo, 'support_messages')) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $rotated = 0;
        $skipped = 0;
        $rows = $pdo->query('SELECT id, ticket_id, body FROM support_messages ORDER BY id ASC');
        if ($rows === false) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $update = $pdo->prepare('UPDATE support_messages SET body = ? WHERE id = ?');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $aad = 'support_messages:body:' . (int) $row['ticket_id'];
            $next = $this->cipher->reencrypt((string) $row['body'], $aad);
            if ($next === null) {
                $skipped++;
                continue;
            }
            if (!$dryRun) {
                $update->execute([$next, (int) $row['id']]);
            }
            $rotated++;
        }
        return ['rotated' => $rotated, 'skipped' => $skipped];
    }

    /** @return array{rotated: int, skipped: int} */
    private function rotateCentralSessionFile(string $path, bool $dryRun): array
    {
        $data = $this->readJsonFile($path);
        if ($data === null) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $rotated = 0;
        $skipped = 0;
        if (is_array($data['session'] ?? null) && is_int($data['session']['owner_account_id'] ?? null)) {
            $ownerId = $data['session']['owner_account_id'];
            foreach (['access_token', 'refresh_token'] as $field) {
                if (is_string($data['session'][$field] ?? null)) {
                    $next = $this->cipher->reencrypt($data['session'][$field], 'central_session:' . $field . ':' . $ownerId);
                    if ($next !== null) {
                        $data['session'][$field] = $next;
                        $rotated++;
                    } else {
                        $skipped++;
                    }
                }
            }
        }
        if (is_array($data['pending_mfa'] ?? null)
            && is_int($data['pending_mfa']['owner_account_id'] ?? null)
            && is_string($data['pending_mfa']['challenge_token'] ?? null)) {
            $ownerId = $data['pending_mfa']['owner_account_id'];
            $next = $this->cipher->reencrypt($data['pending_mfa']['challenge_token'], 'central_session:challenge_token:' . $ownerId);
            if ($next !== null) {
                $data['pending_mfa']['challenge_token'] = $next;
                $rotated++;
            } else {
                $skipped++;
            }
        }
        if ($rotated > 0 && !$dryRun) {
            $this->writeJsonFileAtomic($path, $data);
        }
        return ['rotated' => $rotated, 'skipped' => $skipped];
    }

    /** @return array{rotated: int, skipped: int} */
    private function rotatePanelStaffFile(string $path, bool $dryRun): array
    {
        $data = $this->readJsonFile($path);
        if ($data === null) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $rotated = 0;
        $skipped = 0;
        foreach ($data as $slotId => $entry) {
            if (!is_string($slotId) || !is_array($entry) || !is_string($entry['assertion'] ?? null)) {
                continue;
            }
            $next = $this->cipher->reencrypt($entry['assertion'], 'panel_staff:assertion:' . $slotId);
            if ($next !== null) {
                $data[$slotId]['assertion'] = $next;
                $rotated++;
            } else {
                $skipped++;
            }
        }
        if ($rotated > 0 && !$dryRun) {
            $this->writeJsonFileAtomic($path, $data);
        }
        return ['rotated' => $rotated, 'skipped' => $skipped];
    }

    /** @return array{rotated: int, skipped: int} */
    private function rotateBindingFile(string $path, bool $dryRun): array
    {
        $data = $this->readJsonFile($path);
        if ($data === null || !is_string($data['origin'] ?? null)) {
            return ['rotated' => 0, 'skipped' => 0];
        }
        $origin = $data['origin'];
        $rotated = 0;
        $skipped = 0;
        if (is_array($data['applications'] ?? null)) {
            foreach ($data['applications'] as $idx => $item) {
                if (!is_array($item) || !is_string($item['application_id'] ?? null) || !is_string($item['token'] ?? null)) {
                    continue;
                }
                $aad = 'binding:' . $item['application_id'] . ':' . $origin;
                $next = $this->cipher->reencrypt($item['token'], $aad);
                if ($next !== null) {
                    $data['applications'][$idx]['token'] = $next;
                    $rotated++;
                } else {
                    $skipped++;
                }
            }
        }
        if ($rotated > 0 && !$dryRun) {
            $this->writeJsonFileAtomic($path, $data);
        }
        return ['rotated' => $rotated, 'skipped' => $skipped];
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare('SELECT 1 FROM sqlite_master WHERE type = "table" AND name = ?');
            $stmt->execute([$table]);
            return $stmt->fetchColumn() !== false;
        }
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return array<string, mixed>|null */
    private function readJsonFile(string $path): ?array
    {
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $payload */
    private function writeJsonFileAtomic(string $path, array $payload): void
    {
        $dir = dirname($path);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = tempnam($dir, '.rot_');
        if ($tmp === false || dirname($tmp) !== $dir) {
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to allocate temporary rotation file.');
        }
        try {
            if (@chmod($tmp, 0600) === false) {
                throw new RuntimeException('Unable to secure temporary rotation file.');
            }
            $fh = @fopen($tmp, 'wb');
            if ($fh === false) {
                throw new RuntimeException('Unable to open temporary rotation file.');
            }
            try {
                if (fwrite($fh, $json) !== strlen($json) || !fflush($fh)) {
                    throw new RuntimeException('Unable to write rotated file.');
                }
                if (function_exists('fsync')) {
                    @fsync($fh);
                }
            } finally {
                fclose($fh);
            }
            if (!@rename($tmp, $path)) {
                throw new RuntimeException('Unable to replace rotated file atomically.');
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }
}
