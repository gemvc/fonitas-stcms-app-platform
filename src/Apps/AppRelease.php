<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

/**
 * Host-owned application release / changelog entry with optional download link and SHA-256 checksum.
 */
final readonly class AppRelease
{
    public const PLATFORMS = ['all', 'windows', 'macos', 'linux', 'ios', 'android', 'web'];

    public function __construct(
        public int $id,
        public int $showcaseId,
        public string $version,
        public string $releaseDate,
        public string $platform,
        public ?string $downloadUrl,
        public ?string $sha256,
        public string $notesEn,
        public string $notesDe,
        public bool $isPublished,
        public ?string $createdAt = null,
        public ?string $fileName = null,
        public ?int $fileSize = null,
        public ?string $fileMime = null,
        public ?string $storageKey = null,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $platform = strtolower((string) ($row['platform'] ?? 'all'));
        if (!in_array($platform, self::PLATFORMS, true)) {
            $platform = 'all';
        }
        return new self(
            (int) $row['id'],
            (int) $row['showcase_id'],
            (string) $row['version'],
            (string) $row['release_date'],
            $platform,
            is_string($row['download_url'] ?? null) && $row['download_url'] !== '' ? $row['download_url'] : null,
            is_string($row['sha256'] ?? null) && $row['sha256'] !== '' ? $row['sha256'] : null,
            (string) $row['notes_en'],
            (string) ($row['notes_de'] ?? ''),
            ((int) ($row['is_published'] ?? 1)) === 1,
            is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            is_string($row['file_name'] ?? null) && $row['file_name'] !== '' ? $row['file_name'] : null,
            isset($row['file_size']) && is_numeric($row['file_size']) ? (int) $row['file_size'] : null,
            is_string($row['file_mime'] ?? null) && $row['file_mime'] !== '' ? $row['file_mime'] : null,
            is_string($row['storage_key'] ?? null) && $row['storage_key'] !== '' ? $row['storage_key'] : null,
        );
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input, int $showcaseId): ?self
    {
        if ($showcaseId <= 0) {
            return null;
        }
        $version = is_string($input['version'] ?? null) ? trim($input['version']) : '';
        if ($version === '' || strlen($version) > 40 || preg_match('/^[a-zA-Z0-9._+-]{1,40}$/D', $version) !== 1) {
            return null;
        }

        $date = is_string($input['release_date'] ?? null) ? trim($input['release_date']) : '';
        if ($date === '') {
            $date = gmdate('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        if (!checkdate($m, $d, $y)) {
            return null;
        }

        $platform = is_string($input['platform'] ?? null) ? strtolower(trim($input['platform'])) : 'all';
        if (!in_array($platform, self::PLATFORMS, true)) {
            return null;
        }

        $downloadUrl = null;
        $rawUrl = is_string($input['download_url'] ?? null) ? trim($input['download_url']) : '';
        if ($rawUrl !== '') {
            $validated = self::validUrl($rawUrl);
            if ($validated === null) {
                return null;
            }
            $downloadUrl = $validated;
        }

        $sha256 = null;
        $rawSha = is_string($input['sha256'] ?? null) ? strtolower(trim($input['sha256'])) : '';
        if ($rawSha !== '') {
            if (preg_match('/^[0-9a-f]{64}$/D', $rawSha) !== 1) {
                return null;
            }
            $sha256 = $rawSha;
        }

        $notesEn = is_string($input['notes_en'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input['notes_en'])) : '';
        $notesDe = is_string($input['notes_de'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input['notes_de'])) : '';
        if ($notesEn === '' || mb_strlen($notesEn, 'UTF-8') > 8000 || mb_strlen($notesDe, 'UTF-8') > 8000
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $notesEn) === 1
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $notesDe) === 1) {
            return null;
        }

        $isPublished = ($input['is_published'] ?? '1') === '1' || ($input['is_published'] ?? true) === true;

        return new self(0, $showcaseId, $version, $date, $platform, $downloadUrl, $sha256, $notesEn, $notesDe, $isPublished);
    }

    public static function validUrl(string $url): ?string
    {
        if (strlen($url) > 500 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['https', 'http'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        return $url;
    }

    public function withStoredFile(string $fileName, int $fileSize, string $fileMime, string $storageKey, string $sha256): self
    {
        return new self(
            $this->id,
            $this->showcaseId,
            $this->version,
            $this->releaseDate,
            $this->platform,
            $this->downloadUrl,
            $sha256,
            $this->notesEn,
            $this->notesDe,
            $this->isPublished,
            $this->createdAt,
            $fileName,
            $fileSize,
            $fileMime,
            $storageKey,
        );
    }

    public function hostedDownloadPath(string $lang, string $slug): ?string
    {
        if ($this->id <= 0 || $this->storageKey === null) {
            return null;
        }
        return '/' . ($lang === 'de' ? 'de' : 'en') . '/apps/' . $slug . '/releases/' . $this->id . '/download';
    }

    /** @return array<string, mixed> */
    public function forView(string $lang, ?string $slug = null): array
    {
        $de = $lang === 'de';
        $hosted = $slug !== null ? $this->hostedDownloadPath($lang, $slug) : null;
        return [
            'id' => $this->id,
            'showcase_id' => $this->showcaseId,
            'version' => $this->version,
            'release_date' => $this->releaseDate,
            'platform' => $this->platform,
            'download_url' => $hosted ?? $this->downloadUrl,
            'sha256' => $this->sha256,
            'notes' => ($de && $this->notesDe !== '') ? $this->notesDe : $this->notesEn,
            'is_published' => $this->isPublished,
            'created_at' => $this->createdAt,
            'file_name' => $this->fileName,
            'file_size' => $this->fileSize,
            'has_file' => $this->storageKey !== null,
        ];
    }
}
