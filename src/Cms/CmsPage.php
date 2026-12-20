<?php

declare(strict_types=1);

namespace Fonitas\Platform\Cms;

/** Immutable bilingual custom CMS page (e.g. About, Terms, Privacy, Impressum). */
final readonly class CmsPage
{
    public function __construct(
        public int $id,
        public string $slug,
        public string $titleEn,
        public string $bodyEn,
        public string $titleDe,
        public string $bodyDe,
        public bool $showInFooter,
        public int $sortOrder,
        public bool $published,
        public string $updatedAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function forView(string $lang): array
    {
        $de = $lang === 'de';
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $de ? $this->titleDe : $this->titleEn,
            'body' => $de ? $this->bodyDe : $this->bodyEn,
            'title_en' => $this->titleEn,
            'body_en' => $this->bodyEn,
            'title_de' => $this->titleDe,
            'body_de' => $this->bodyDe,
            'show_in_footer' => $this->showInFooter,
            'sort_order' => $this->sortOrder,
            'published' => $this->published,
            'updated_at' => $this->updatedAt,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{slug: string, title_en: string, body_en: string, title_de: string, body_de: string, show_in_footer: bool, sort_order: int, is_published: bool}|null
     */
    public static function validateInput(array $input): ?array
    {
        $slug = is_string($input['slug'] ?? null) ? strtolower(trim($input['slug'])) : '';
        $titleEn = self::cleanLine($input['title_en'] ?? null, 2, 160);
        $bodyEn = self::cleanBody($input['body_en'] ?? null, 5, 30000);
        $titleDe = self::cleanLine($input['title_de'] ?? null, 2, 160);
        $bodyDe = self::cleanBody($input['body_de'] ?? null, 5, 30000);
        $rawOrder = $input['sort_order'] ?? '0';
        $sortOrder = is_string($rawOrder) && preg_match('/\A-?[0-9]{1,4}\z/', trim($rawOrder))
            ? (int) trim($rawOrder)
            : (is_int($rawOrder) && $rawOrder >= -9999 && $rawOrder <= 9999 ? $rawOrder : null);
        $showInFooter = ($input['show_in_footer'] ?? '0') === '1' || ($input['show_in_footer'] ?? false) === true;
        $published = ($input['is_published'] ?? '0') === '1' || ($input['is_published'] ?? false) === true;

        if (!self::validSlug($slug) || $titleEn === null || $bodyEn === null
            || $titleDe === null || $bodyDe === null || $sortOrder === null) {
            return null;
        }
        return [
            'slug' => $slug,
            'title_en' => $titleEn,
            'body_en' => $bodyEn,
            'title_de' => $titleDe,
            'body_de' => $bodyDe,
            'show_in_footer' => $showInFooter,
            'sort_order' => $sortOrder,
            'is_published' => $published,
        ];
    }

    public static function validSlug(string $slug): bool
    {
        return strlen($slug) >= 2 && strlen($slug) <= 80
            && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1;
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

    private static function cleanBody(mixed $value, int $min, int $max): ?string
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
