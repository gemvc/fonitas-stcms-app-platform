<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

/** Validates a locally hosted installer and derives its SHA-256 from the uploaded bytes. */
final class AppReleaseFile
{
    public const MAX_BYTES = 209715200;

    /** @var list<string> */
    public const EXTENSIONS = ['zip', 'dmg', 'pkg', 'exe', 'msi', 'apk', 'appimage', 'deb'];

    /**
     * @return array{file_name: string, file_size: int, file_mime: string, sha256: string}|null
     */
    public static function inspect(string $originalName, int $size, string $tmpPath): ?array
    {
        $name = self::safeName($originalName);
        if ($name === null || $size < 1 || $size > self::MAX_BYTES || !is_file($tmpPath) || !is_readable($tmpPath)) {
            return null;
        }
        $actual = filesize($tmpPath);
        if ($actual === false || $actual !== $size) {
            return null;
        }
        $sha = hash_file('sha256', $tmpPath);
        if (!is_string($sha) || preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1) {
            return null;
        }

        return [
            'file_name' => $name,
            'file_size' => $size,
            'file_mime' => self::mimeFor($name),
            'sha256' => $sha,
        ];
    }

    public static function safeName(string $originalName): ?string
    {
        $base = basename(str_replace('\\', '/', $originalName));
        if ($base === '' || strlen($base) > 180 || preg_match('/[\x00-\x1F\x7F]/', $base) === 1) {
            return null;
        }
        $ext = strtolower((string) pathinfo($base, PATHINFO_EXTENSION));
        if (!in_array($ext, self::EXTENSIONS, true)) {
            return null;
        }
        return $base;
    }

    public static function mimeFor(string $fileName): string
    {
        return match (strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION))) {
            'zip' => 'application/zip',
            'dmg' => 'application/x-apple-diskimage',
            'pkg' => 'application/octet-stream',
            'exe' => 'application/vnd.microsoft.portable-executable',
            'msi' => 'application/x-msi',
            'apk' => 'application/vnd.android.package-archive',
            'deb' => 'application/vnd.debian.binary-package',
            default => 'application/octet-stream',
        };
    }
}
