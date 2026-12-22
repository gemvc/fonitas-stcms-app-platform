<?php
declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

/** Private, atomic state file. All reads and writes occur under one non-replaced lock. */
final class StateStore
{
    private readonly string $path;

    public function __construct(string $root, string $directory)
    {
        $real = realpath($directory);
        $public = realpath($root . '/public');
        $mode = $real === false ? false : fileperms($real);
        if (!str_starts_with($directory, '/') || is_link($directory) || $real === false || $public === false
            || $real === $public || str_starts_with($real, $public . '/') || !is_dir($real)
            || $mode === false || ($mode & 0077) !== 0 || !is_writable($real)) {
            throw new LicenseFailure();
        }
        $this->path = $real . '/runtime.json';
    }

    public function locked(callable $operation): mixed
    {
        return $this->withLock($operation, false);
    }

    /**
     * Execute $operation under an exclusive non-blocking lock (LOCK_EX | LOCK_NB).
     * Returns null immediately without blocking if another worker holds the lock.
     */
    public function tryLocked(callable $operation): mixed
    {
        return $this->withLock($operation, true);
    }

    private function withLock(callable $operation, bool $nonBlocking): mixed
    {
        $path = $this->path . '.lock';
        if (is_link($path)) {
            throw new LicenseFailure();
        }
        $old = umask(0077);
        try {
            $file = fopen($path, 'c+b');
        } finally {
            umask($old);
        }
        if ($file === false) {
            throw new LicenseFailure();
        }
        try {
            $stat = fstat($file);
            if (!is_array($stat) || ($stat['mode'] & 0170077) !== 0100000) {
                throw new LicenseFailure();
            }
            $flags = $nonBlocking ? (LOCK_EX | LOCK_NB) : LOCK_EX;
            if (!flock($file, $flags)) {
                if ($nonBlocking) {
                    return null;
                }
                throw new LicenseFailure();
            }
            return $operation();
        } finally {
            fclose($file);
        }
    }

    public function read(): ?array
    {
        clearstatcache(true, $this->path);
        if (is_link($this->path)) {
            throw new LicenseFailure();
        }
        if (!file_exists($this->path)) {
            return null;
        }
        $mode = fileperms($this->path);
        if (!is_file($this->path) || $mode === false || ($mode & 0077) !== 0 || filesize($this->path) > 32768) {
            throw new LicenseFailure();
        }
        $raw = file_get_contents($this->path);
        try {
            $s = is_string($raw) ? json_decode($raw, true, 24, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            throw new LicenseFailure();
        }
        if (!is_array($s) || !in_array($s['version'] ?? null, [1, 2], true)
            || !is_string($s['origin'] ?? null) || !is_string($s['issuer'] ?? null)
            || !is_bool($s['denied'] ?? null) || !is_bool($s['pending'] ?? null)
            || !is_int($s['last_seen'] ?? null) || $s['last_seen'] < 0
            || !is_int($s['next_attempt'] ?? null) || $s['next_attempt'] < 0
            || !is_int($s['last_iat'] ?? null) || $s['last_iat'] < 0
            || !is_int($s['generation'] ?? null) || $s['generation'] < 0
            || !array_key_exists('subject', $s) || ($s['subject'] !== null && !is_array($s['subject']))
            || !array_key_exists('certificate', $s) || ($s['certificate'] !== null && !is_string($s['certificate']))
            || !array_key_exists('jwk', $s) || ($s['jwk'] !== null && !is_array($s['jwk']))) {
            throw new LicenseFailure();
        }
        if ($s['version'] === 1) {
            if (!is_string($s['credential'] ?? null) || !preg_match('/\Afsh_r_[0-9a-f]{64}\z/', $s['credential'])) {
                throw new LicenseFailure();
            }
        } else {
            // Version 2: fonitas-web-license v1 (43-char unpadded base64url 32-byte runtime secret, or null after deactivation).
            $cred = $s['credential'] ?? null;
            $validCred = $cred === null || (is_string($cred) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $cred) === 1);
            if (($s['protocol'] ?? null) !== 'web_v1'
                || !$validCred
                || !is_string($s['installation_id'] ?? null)
                || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $s['installation_id'])
                || !is_bool($s['deactivating'] ?? false)) {
                throw new LicenseFailure();
            }
        }
        return $s;
    }

    public function write(#[\SensitiveParameter] array $state): void
    {
        if (is_link($this->path)) {
            throw new LicenseFailure();
        }
        $temp = tempnam(dirname($this->path), '.runtime-');
        if ($temp === false || dirname($temp) !== dirname($this->path)) {
            if (is_string($temp)) {
                @unlink($temp);
            }
            throw new LicenseFailure();
        }
        try {
            $data = json_encode($state, JSON_THROW_ON_ERROR) . "\n";
            if (!chmod($temp, 0600)) {
                throw new LicenseFailure();
            }
            $file = fopen($temp, 'wb');
            if ($file === false) {
                throw new LicenseFailure();
            }
            try {
                if (fwrite($file, $data) !== strlen($data) || !fflush($file) || !fsync($file)) {
                    throw new LicenseFailure();
                }
            } finally {
                fclose($file);
            }
            if (!rename($temp, $this->path)) {
                throw new LicenseFailure();
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
