<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

use RuntimeException;

/** Private on-disk store for locally hosted installer files. */
final class AppReleaseStore
{
    private readonly string $directory;

    public function __construct(string $root)
    {
        $this->directory = \Fonitas\Platform\Configuration\SitePaths::booted()
            ? \Fonitas\Platform\Configuration\SitePaths::applicationsDir()
            : $root . '/var/app-releases';
    }

    public function save(string $tmpPath, string $storageKey): void
    {
        $this->ensureDirectory();
        $target = $this->path($storageKey);
        if ($target === null) {
            throw new RuntimeException('Invalid release storage key.');
        }
        if (!move_uploaded_file($tmpPath, $target) && !rename($tmpPath, $target) && !copy($tmpPath, $target)) {
            throw new RuntimeException('Could not store release file.');
        }
        chmod($target, 0600);
    }

    public function path(string $storageKey): ?string
    {
        if (preg_match('/^[a-f0-9]{32}\.[a-z0-9]{2,8}$/D', $storageKey) !== 1) {
            return null;
        }
        return $this->directory . '/' . $storageKey;
    }

    public function delete(?string $storageKey): void
    {
        if ($storageKey === null || $storageKey === '') {
            return;
        }
        $path = $this->path($storageKey);
        if ($path !== null && is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }

    public static function newKey(string $fileName): string
    {
        $ext = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
        return bin2hex(random_bytes(16)) . '.' . $ext;
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }
        if (!mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Could not create release storage.');
        }
        chmod($this->directory, 0700);
    }
}
