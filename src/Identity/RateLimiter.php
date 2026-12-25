<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

use Fonitas\Platform\Installation\SqlDialect;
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
        $driver = SqlDialect::driver($this->pdo);
        if ($driver === SqlDialect::MYSQL) {
            $sql = 'INSERT INTO identity_rate_limits (scope_hash,window_start,hits)
                VALUES (?,?,1) ON DUPLICATE KEY UPDATE hits=LEAST(hits+1, 1000000)';
        } else {
            $minExpr = $driver === SqlDialect::SQLITE
                ? 'MIN(identity_rate_limits.hits + 1, 1000000)'
                : 'LEAST(identity_rate_limits.hits + 1, 1000000)';
            $sql = "INSERT INTO identity_rate_limits (scope_hash,window_start,hits)
                VALUES (?,?,1) ON CONFLICT (scope_hash, window_start) DO UPDATE SET hits={$minExpr}";
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$hash, $bucket]);
        $read = $this->pdo->prepare('SELECT hits FROM identity_rate_limits WHERE scope_hash=? AND window_start=?');
        $read->execute([$hash, $bucket]);
        if (random_int(1, 100) === 1) {
            $cutoff = time() - 172800;
            if ($driver === SqlDialect::MYSQL) {
                $cleanup = $this->pdo->prepare('DELETE FROM identity_rate_limits WHERE window_start < ? LIMIT 1000');
                $cleanup->execute([$cutoff]);
            } else {
                $cleanup = $this->pdo->prepare('DELETE FROM identity_rate_limits WHERE window_start < ?');
                $cleanup->execute([$cutoff]);
            }
        }
        return (int) $read->fetchColumn() <= $limit;
    }

    /** Never trust browser-controlled X-Forwarded-For. */
    public function allow(string $action, ?string $email = null): bool
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $login = $action === 'login';
        $centralLogin = $action === 'central_login';
        $centralMfa = $action === 'central_mfa';
        $checkout = in_array($action, ['checkout', 'checkout_reconcile', 'purchase_grant'], true);
        $sensitive = $action === 'verify' || $action === 'reset';
        $seconds = ($login || $centralLogin || $centralMfa || $checkout || $sensitive) ? 900 : 3600;
        $ipLimit = match (true) {
            $login || $checkout => 30,
            $centralLogin || $centralMfa => 15,
            default => 20,
        };
        $emailLimit = match (true) {
            $centralMfa => 6,
            $login || $centralLogin => 8,
            $checkout => 10,
            default => 3,
        };
        $ipAllowed = $this->hit($action . ':ip:' . $ip, $seconds, $ipLimit);
        $emailAllowed = $email === null || $this->hit($action . ':email:' . $email, $seconds, $emailLimit);
        return $ipAllowed && $emailAllowed;
    }
}
