<?php

declare(strict_types=1);

namespace Fonitas\WebLicense\Storage;

use Fonitas\WebLicense\Config;
use Fonitas\WebLicense\Exception\LicenseException;

/**
 * Private filesystem state store using flock() serialization and atomic 0600 writes.
 * Partitions state filename by issuer, profile, origin, installation_id, and application_id.
 */
final class FileStateStore implements StateStoreInterface
{
    private const int MAX_BYTES = 65536;
    private readonly string $stateFile;
    private readonly string $lockFile;

    public function __construct(string $directory, Config $config)
    {
        if ($directory === '' || !str_starts_with($directory, '/') || str_contains($directory, "\0")) {
            throw new LicenseException('State directory must be an absolute path.');
        }
        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || is_link($directory) || !is_writable($resolved)) {
            throw new LicenseException('State directory must exist, not be a symlink, and be writable.');
        }

        $partition = hash('sha256', implode('|', [
            $config->issuer,
            $config->profile->value,
            $config->origin,
            $config->installationId,
            $config->applicationId ?? '',
        ]));
        $prefix = substr($partition, 0, 24);
        $this->stateFile = $resolved . '/state-' . $prefix . '.json';
        $this->lockFile = $resolved . '/state-' . $prefix . '.lock';
    }

    public function locked(callable $callback): mixed
    {
        if (is_link($this->lockFile)) {
            throw new LicenseException('State lock file must not be a symlink.');
        }
        $handle = @fopen($this->lockFile, 'c+b');
        if ($handle === false) {
            throw new LicenseException('Unable to open license state lock file.');
        }
        @chmod($this->lockFile, 0600);
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new LicenseException('Unable to acquire license state lock.');
            }
            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    public function read(): ?array
    {
        clearstatcache(true, $this->stateFile);
        if (!file_exists($this->stateFile)) {
            return null;
        }
        if (is_link($this->stateFile) || !is_file($this->stateFile)) {
            throw new LicenseException('License state path must be a regular file.');
        }
        $mode = fileperms($this->stateFile);
        if ($mode === false || ($mode & 0077) !== 0 || filesize($this->stateFile) > self::MAX_BYTES) {
            throw new LicenseException('Unsafe license state file permissions or size.');
        }
        $raw = file_get_contents($this->stateFile);
        if ($raw === false) {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }

    public function write(array $state): void
    {
        if (is_link($this->stateFile)) {
            throw new LicenseException('License state path must not be a symlink.');
        }
        $dir = dirname($this->stateFile);
        $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $tmp = tempnam($dir, '.fnlic-');
        if ($tmp === false) {
            throw new LicenseException('Unable to allocate temporary license state file.');
        }
        if (@chmod($tmp, 0600) === false
            || file_put_contents($tmp, $json, LOCK_EX) !== strlen($json)
            || !@rename($tmp, $this->stateFile)) {
            @unlink($tmp);
            throw new LicenseException('Unable to persist license state atomically.');
        }
        @chmod($this->stateFile, 0600);
    }
}
