<?php

declare(strict_types=1);

namespace Fonitas\Platform\Gallery;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/** Immutable gallery item metadata and strict input/image validators. */
final readonly class GalleryItem
{
    public const MAX_IMAGE_BYTES = 2097152; // 2 MiB
    public const ALLOWED_MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __construct(
        public int $id,
        public ?string $applicationId,
        public string $name,
        public string $title,
        public ?string $linkUrl,
        public string $description,
        public string $imageMime,
        public string $imageEtag,
        public int $sortOrder,
        public bool $published,
        public string $createdAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function forView(): array
    {
        return [
            'id' => $this->id,
            'application_id' => $this->applicationId,
            'name' => $this->name,
            'title' => $this->title,
            'link_url' => $this->linkUrl,
            'description' => $this->description,
            'image_url' => '/media/gallery/' . $this->id . '?v=' . substr($this->imageEtag, 0, 12),
            'image_mime' => $this->imageMime,
            'sort_order' => $this->sortOrder,
            'published' => $this->published,
            'created_at' => $this->createdAt,
        ];
    }

    /**
     * Validate and normalize owner-submitted gallery metadata.
     *
     * @param array<string, mixed> $input
     * @return array{application_id: ?string, name: string, title: string, link_url: ?string, description: string, sort_order: int, is_published: bool}|null
     */
    public static function validateInput(array $input): ?array
    {
        $name = self::cleanLine($input['name'] ?? null, 1, 100);
        $title = self::cleanLine($input['title'] ?? null, 1, 160);
        $description = self::cleanMultiline($input['description'] ?? null, 1, 1000);
        $rawLink = is_string($input['link_url'] ?? null) ? trim($input['link_url']) : '';
        $linkUrl = $rawLink === '' ? null : self::validateLink($rawLink);
        $rawApp = is_string($input['application_id'] ?? null) ? trim($input['application_id']) : '';
        $applicationId = $rawApp === '' ? null : (Identifiers::uuid($rawApp) ? $rawApp : false);
        $rawOrder = $input['sort_order'] ?? '0';
        $sortOrder = is_string($rawOrder) && preg_match('/\A-?[0-9]{1,4}\z/', trim($rawOrder))
            ? (int) trim($rawOrder)
            : (is_int($rawOrder) && $rawOrder >= -9999 && $rawOrder <= 9999 ? $rawOrder : null);
        $published = ($input['is_published'] ?? '0') === '1' || ($input['is_published'] ?? false) === true;

        if ($name === null || $title === null || $description === null
            || ($rawLink !== '' && $linkUrl === null)
            || $applicationId === false
            || $sortOrder === null) {
            return null;
        }

        return [
            'application_id' => $applicationId,
            'name' => $name,
            'title' => $title,
            'link_url' => $linkUrl,
            'description' => $description,
            'sort_order' => $sortOrder,
            'is_published' => $published,
        ];
    }

    /**
     * Validate raw image bytes by size and actual image header (never trust browser MIME/extension).
     *
     * @return array{mime: string, etag: string, data: string}|null
     */
    public static function validateImageBytes(string $bytes): ?array
    {
        $size = strlen($bytes);
        if ($size === 0 || $size > self::MAX_IMAGE_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            return null;
        }
        $mime = is_string($info['mime'] ?? null) ? $info['mime'] : '';
        if (!in_array($mime, self::ALLOWED_MIMES, true)) {
            return null;
        }
        return [
            'mime' => $mime,
            'etag' => hash('sha256', $bytes),
            'data' => $bytes,
        ];
    }

    /** Allow only explicit HTTPS URLs or same-origin relative paths (never javascript:, data:, or //). */
    public static function validateLink(string $url): ?string
    {
        if (strlen($url) > 512 || preg_match('/[\x00-\x1F\x7F\s]/', $url)) {
            return null;
        }
        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? null : $url;
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        return $url;
    }

    private static function cleanLine(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return null;
        }
        $len = strlen($trimmed);
        return ($len >= $min && $len <= $max) ? $trimmed : null;
    }

    private static function cleanMultiline(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($value));
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $normalized)) {
            return null;
        }
        $len = strlen($normalized);
        return ($len >= $min && $len <= $max) ? $normalized : null;
    }
}
