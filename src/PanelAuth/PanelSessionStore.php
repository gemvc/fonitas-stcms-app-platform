<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Security\DataCipher;
use RuntimeException;

/**
 * Private 0600, flock+fsync, DataCipher-encrypted server-side cache for verified
 * Ed25519 panel staff assertions and the central public JWK (supporting 5m
 * online recheck and up to 24h offline outage grace).
 */
final class PanelSessionStore
{
    private const MAX_BYTES = 65536;
    private readonly string $path;
    private readonly DataCipher $cipher;

    public function __construct(string $root, ?string $overridePath = null, ?DataCipher $cipher = null)
    {
        $path = $overridePath ?? Environment::value('FONITAS_PANEL_STAFF_SESSION_FILE', $root . '/var/panel-staff-sessions.json');
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw new RuntimeException('Panel staff session path must be an absolute private path.');
        }
        $parent = realpath(dirname($path));
        $public = realpath($root . '/public');
        $name = basename($path);
        if ($parent === false || in_array($name, ['.', '..', ''], true)
            || ($public !== false && ($parent === $public || str_starts_with($parent, $public . '/')))) {
            throw new RuntimeException('Panel staff session directory must exist outside public root.');
        }
        $this->path = $parent . '/' . $name;
        if (is_link($this->path) || is_link($this->path . '.lock')) {
            throw new RuntimeException('Panel staff session file cannot be a symbolic link.');
        }
        $this->cipher = $cipher ?? DataCipher::fromEnvironment();
    }

    /**
     * Save an authenticated staff assertion (keyed by opaque session slot ID).
     *
     * @param array<string, mixed> $jwk
     */
    public function save(string $slotId, #[\SensitiveParameter] string $assertionJwt, array $jwk, int $expiresAt): void
    {
        self::assertSlotId($slotId);
        $this->locked(function () use ($slotId, $assertionJwt, $jwk, $expiresAt): void {
            $all = $this->readRaw();
            $now = time();
            // Prune expired slots on write to keep file bounded.
            foreach ($all as $k => $entry) {
                if (!is_array($entry) || !is_int($entry['expires_at'] ?? null) || $entry['expires_at'] <= $now) {
                    unset($all[$k]);
                }
            }
            $all[$slotId] = [
                'assertion' => $this->cipher->encrypt($assertionJwt, 'panel_staff:assertion:' . $slotId),
                'jwk' => $jwk,
                'expires_at' => $expiresAt,
            ];
            $this->writeRaw($all);
        });
    }

    /**
     * Load a cached staff assertion and JWK for $slotId (lock-free atomic read).
     *
     * @return array{assertion: string, jwk: array<string, mixed>, expires_at: int}|null
     */
    public function load(string $slotId): ?array
    {
        if (!self::isValidSlotId($slotId)) {
            return null;
        }
        $all = $this->readRaw();
        $entry = $all[$slotId] ?? null;
        if (!is_array($entry) || !is_string($entry['assertion'] ?? null)
            || !is_array($entry['jwk'] ?? null) || !is_int($entry['expires_at'] ?? null)) {
            return null;
        }
        try {
            $jwt = $this->cipher->decrypt($entry['assertion'], 'panel_staff:assertion:' . $slotId);
        } catch (RuntimeException) {
            return null;
        }
        return [
            'assertion' => $jwt,
            'jwk' => $entry['jwk'],
            'expires_at' => $entry['expires_at'],
        ];
    }

    public function forget(string $slotId): void
    {
        if (!self::isValidSlotId($slotId)) {
            return;
        }
        $this->locked(function () use ($slotId): void {
            $all = $this->readRaw();
            if (!array_key_exists($slotId, $all)) {
                return;
            }
            unset($all[$slotId]);
            $this->writeRaw($all);
        });
    }

    private static function isValidSlotId(string $slotId): bool
    {
        return preg_match('/\A[0-9a-f]{32,64}\z/', $slotId) === 1;
    }

    private static function assertSlotId(string $slotId): void
    {
        if (!self::isValidSlotId($slotId)) {
            throw new RuntimeException('Invalid panel session slot identifier.');
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function locked(callable $operation): mixed
    {
        $lockPath = $this->path . '.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Panel staff session lock cannot be a symbolic link.');
        }
        $old = umask(0077);
        try {
            $handle = @fopen($lockPath, 'c+b');
        } finally {
            umask($old);
        }
        if ($handle === false) {
            throw new RuntimeException('Unable to open panel staff session lock.');
        }
        try {
            $stat = fstat($handle);
            if (!is_array($stat) || ($stat['mode'] & 0170077) !== 0100000 || !flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to acquire panel staff session lock.');
            }
            return $operation();
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array<string, mixed> */
    private function readRaw(): array
    {
        clearstatcache(true, $this->path);
        if (!file_exists($this->path)) {
            return [];
        }
        $mode = fileperms($this->path);
        if (is_link($this->path) || !is_file($this->path) || $mode === false
            || ($mode & 0077) !== 0 || !is_readable($this->path)
            || filesize($this->path) > self::MAX_BYTES) {
            throw new RuntimeException('Unsafe panel staff session file permissions.');
        }
        $raw = file_get_contents($this->path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $payload */
    private function writeRaw(array $payload): void
    {
        $dir = dirname($this->path);
        if (!is_writable($dir) || is_link($this->path)) {
            throw new RuntimeException('Panel staff session directory is not writable.');
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = tempnam($dir, '.pstaff_');
        if ($tmp === false || dirname($tmp) !== $dir) {
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to allocate temporary panel staff session file.');
        }
        try {
            if (@chmod($tmp, 0600) === false) {
                throw new RuntimeException('Unable to secure temporary panel staff session file.');
            }
            $fh = @fopen($tmp, 'wb');
            if ($fh === false) {
                throw new RuntimeException('Unable to open temporary panel staff session file.');
            }
            try {
                if (fwrite($fh, $json) !== strlen($json) || !fflush($fh) || !fsync($fh)) {
                    throw new RuntimeException('Unable to flush panel staff session file.');
                }
            } finally {
                fclose($fh);
            }
            if (!@rename($tmp, $this->path)) {
                throw new RuntimeException('Unable to persist panel staff session file.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
