<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/**
 * Host-owned application showcase page: description, platforms, requirements, and install guide.
 * Stored 100% on the developer's host so Fonitas central never carries per-app marketing/docs content.
 */
final readonly class AppShowcase
{
    public const PLATFORMS = ['windows', 'macos', 'linux', 'ios', 'android', 'web'];

    /** @param list<string> $platforms */
    public function __construct(
        public int $id,
        public string $slug,
        public ?string $applicationId,
        public string $name,
        public string $taglineEn,
        public string $taglineDe,
        public string $descriptionEn,
        public string $descriptionDe,
        public array $platforms,
        public string $requirementsEn,
        public string $requirementsDe,
        public string $installGuideEn,
        public string $installGuideDe,
        public int $sortOrder,
        public bool $isPublished,
        public ?string $updatedAt = null,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $rawPlatforms = is_string($row['platforms'] ?? null) ? $row['platforms'] : '';
        $platforms = [];
        foreach (explode(',', $rawPlatforms) as $p) {
            $p = strtolower(trim($p));
            if ($p !== '' && in_array($p, self::PLATFORMS, true) && !in_array($p, $platforms, true)) {
                $platforms[] = $p;
            }
        }
        return new self(
            (int) $row['id'],
            (string) $row['slug'],
            is_string($row['application_id'] ?? null) && $row['application_id'] !== '' ? $row['application_id'] : null,
            (string) $row['name'],
            (string) $row['tagline_en'],
            (string) ($row['tagline_de'] ?? ''),
            (string) $row['description_en'],
            (string) ($row['description_de'] ?? ''),
            $platforms,
            (string) ($row['requirements_en'] ?? ''),
            (string) ($row['requirements_de'] ?? ''),
            (string) ($row['install_guide_en'] ?? ''),
            (string) ($row['install_guide_de'] ?? ''),
            (int) ($row['sort_order'] ?? 0),
            ((int) ($row['is_published'] ?? 1)) === 1,
            is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        );
    }

    /**
     * Validate owner form input for creating or updating an app showcase.
     *
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $input, int $id = 0): ?self
    {
        $slug = self::validSlug($input['slug'] ?? null);
        $name = self::cleanSingleLine($input['name'] ?? null, 1, 120);
        $taglineEn = self::cleanSingleLine($input['tagline_en'] ?? null, 1, 200);
        $taglineDe = self::cleanSingleLine($input['tagline_de'] ?? '', 0, 200);
        $descEn = self::cleanMultiline($input['description_en'] ?? null, 1, 12000);
        $descDe = self::cleanMultiline($input['description_de'] ?? '', 0, 12000);
        $reqEn = self::cleanMultiline($input['requirements_en'] ?? '', 0, 4000);
        $reqDe = self::cleanMultiline($input['requirements_de'] ?? '', 0, 4000);
        $guideEn = self::cleanMultiline($input['install_guide_en'] ?? '', 0, 12000);
        $guideDe = self::cleanMultiline($input['install_guide_de'] ?? '', 0, 12000);

        if ($slug === null || $name === null || $taglineEn === null || $taglineDe === null
            || $descEn === null || $descDe === null || $reqEn === null || $reqDe === null
            || $guideEn === null || $guideDe === null) {
            return null;
        }

        $rawApp = trim((string) ($input['application_id'] ?? ''));
        $applicationId = null;
        if ($rawApp !== '') {
            if (!Identifiers::uuid($rawApp)) {
                return null;
            }
            $applicationId = strtolower($rawApp);
        }

        $rawPlatforms = $input['platforms'] ?? [];
        $platforms = [];
        if (is_array($rawPlatforms)) {
            foreach ($rawPlatforms as $p) {
                if (!is_string($p)) {
                    continue;
                }
                $p = strtolower(trim($p));
                if (in_array($p, self::PLATFORMS, true) && !in_array($p, $platforms, true)) {
                    $platforms[] = $p;
                }
            }
        } elseif (is_string($rawPlatforms)) {
            foreach (explode(',', $rawPlatforms) as $p) {
                $p = strtolower(trim($p));
                if (in_array($p, self::PLATFORMS, true) && !in_array($p, $platforms, true)) {
                    $platforms[] = $p;
                }
            }
        }

        $sortRaw = $input['sort_order'] ?? '0';
        $sortOrder = is_string($sortRaw) && preg_match('/^-?\d{1,5}$/', trim($sortRaw)) === 1
            ? (int) trim($sortRaw)
            : (is_int($sortRaw) ? $sortRaw : 0);
        $isPublished = ($input['is_published'] ?? '0') === '1' || ($input['is_published'] ?? false) === true;

        return new self(
            $id,
            $slug,
            $applicationId,
            $name,
            $taglineEn,
            $taglineDe,
            $descEn,
            $descDe,
            $platforms,
            $reqEn,
            $reqDe,
            $guideEn,
            $guideDe,
            $sortOrder,
            $isPublished,
        );
    }

    public static function validSlug(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $slug = strtolower(trim($raw));
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?$/D', $slug) !== 1) {
            return null;
        }
        return $slug;
    }

    public function platformsCsv(): string
    {
        return implode(',', $this->platforms);
    }

    /** @return array<string, mixed> */
    public function forView(string $lang): array
    {
        $de = $lang === 'de';
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'application_id' => $this->applicationId,
            'name' => $this->name,
            'tagline' => ($de && $this->taglineDe !== '') ? $this->taglineDe : $this->taglineEn,
            'description' => ($de && $this->descriptionDe !== '') ? $this->descriptionDe : $this->descriptionEn,
            'requirements' => ($de && $this->requirementsDe !== '') ? $this->requirementsDe : $this->requirementsEn,
            'install_guide' => ($de && $this->installGuideDe !== '') ? $this->installGuideDe : $this->installGuideEn,
            'tagline_en' => $this->taglineEn,
            'tagline_de' => $this->taglineDe,
            'description_en' => $this->descriptionEn,
            'description_de' => $this->descriptionDe,
            'requirements_en' => $this->requirementsEn,
            'requirements_de' => $this->requirementsDe,
            'install_guide_en' => $this->installGuideEn,
            'install_guide_de' => $this->installGuideDe,
            'platforms' => $this->platforms,
            'sort_order' => $this->sortOrder,
            'is_published' => $this->isPublished,
            'updated_at' => $this->updatedAt,
            'shop_url' => $this->applicationId !== null
                ? '/' . ($de ? 'de' : 'en') . '/shop/' . $this->applicationId
                : '/' . ($de ? 'de' : 'en') . '/shop',
        ];
    }

    private static function cleanSingleLine(mixed $raw, int $min, int $max): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $val = trim($raw);
        if (preg_match('/[\x00-\x1F\x7F]/u', $val) === 1) {
            return null;
        }
        $len = mb_strlen($val, 'UTF-8');
        if ($len < $min || $len > $max) {
            return null;
        }
        return $val;
    }

    private static function cleanMultiline(mixed $raw, int $min, int $max): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $val = trim(str_replace(["\r\n", "\r"], "\n", $raw));
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $val) === 1) {
            return null;
        }
        $len = mb_strlen($val, 'UTF-8');
        if ($len < $min || $len > $max) {
            return null;
        }
        return $val;
    }
}
