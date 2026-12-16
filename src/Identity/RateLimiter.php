<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

use PDO;

final class RateLimiter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    private function hit(string $key, int $seconds, int $limit): bool
    {
        $bucket = intdiv(time(), $seconds) * $seconds;
        $hash = hash('sha256', $key);
        $stmt = $this->pdo->prepare('INSERT INTO identity_rate_limits (scope_hash,window_start,hits)
            VALUES (?,?,1) ON DUPLICATE KEY UPDATE hits=LEAST(hits+1, 1000000)');
        $stmt->execute([$hash, $bucket]);
        $read = $this->pdo->prepare('SELECT hits FROM identity_rate_limits WHERE scope_hash=? AND window_start=?');
        $read->execute([$hash, $bucket]);
        if (random_int(1, 100) === 1) {
            $cleanup = $this->pdo->prepare('DELETE FROM identity_rate_limits WHERE window_start < ? LIMIT 1000');
            $cleanup->execute([time() - 172800]);
        }
        return (int) $read->fetchColumn() <= $limit;
    }

    /** Never trust browser-controlled X-Forwarded-For. */
    public function allow(string $action, ?string $email = null): bool
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $login = $action === 'login';
        $checkout = in_array($action, ['checkout','checkout_reconcile','purchase_grant'], true);
        $sensitive = $action === 'verify' || $action === 'reset';
        $seconds = $login || $checkout || $sensitive ? 900 : 3600;
        $ipAllowed = $this->hit($action . ':ip:' . $ip, $seconds, $login || $checkout ? 30 : 20);
        $emailAllowed = $email === null || $this->hit($action . ':email:' . $email, $seconds, $login ? 8 : ($checkout ? 10 : 3));
        return $ipAllowed && $emailAllowed;
    }
}
