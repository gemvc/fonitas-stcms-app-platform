<?php

declare(strict_types=1);

namespace Fonitas\Platform\Marketing;

/**
 * Host-owned bilingual email template (welcome, thank-you, hot offer, release announcement, custom).
 * Stored and rendered entirely on the developer's host — zero central Fonitas load.
 */
final readonly class EmailTemplate
{
    public const CATEGORIES = ['welcome', 'thank_you', 'offer', 'announcement', 'custom'];

    public function __construct(
        public int $id,
        public string $slug,
        public string $name,
        public string $category,
        public string $subjectEn,
        public string $subjectDe,
        public string $headlineEn,
        public string $headlineDe,
        public string $bodyEn,
        public string $bodyDe,
        public string $ctaLabelEn,
        public string $ctaLabelDe,
        public ?string $ctaUrl,
        public string $accentColor,
        public ?string $updatedAt = null,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $category = (string) ($row['category'] ?? 'offer');
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = 'custom';
        }
        $accent = (string) ($row['accent_color'] ?? '#14526b');
        if (preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) !== 1) {
            $accent = '#14526b';
        }
        return new self(
            (int) $row['id'],
            (string) $row['slug'],
            (string) $row['name'],
            $category,
            (string) $row['subject_en'],
            (string) ($row['subject_de'] ?? ''),
            (string) $row['headline_en'],
            (string) ($row['headline_de'] ?? ''),
            (string) $row['body_en'],
            (string) ($row['body_de'] ?? ''),
            (string) ($row['cta_label_en'] ?? ''),
            (string) ($row['cta_label_de'] ?? ''),
            is_string($row['cta_url'] ?? null) && $row['cta_url'] !== '' ? $row['cta_url'] : null,
            strtolower($accent),
            is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        );
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input, int $id = 0): ?self
    {
        $slug = self::validSlug($input['slug'] ?? null);
        $name = self::cleanSingle($input['name'] ?? null, 1, 120);
        $category = is_string($input['category'] ?? null) ? strtolower(trim($input['category'])) : 'offer';
        $subjectEn = self::cleanSingle($input['subject_en'] ?? null, 1, 180);
        $subjectDe = self::cleanSingle($input['subject_de'] ?? '', 0, 180);
        $headlineEn = self::cleanSingle($input['headline_en'] ?? null, 1, 180);
        $headlineDe = self::cleanSingle($input['headline_de'] ?? '', 0, 180);
        $bodyEn = self::cleanMulti($input['body_en'] ?? null, 1, 10000);
        $bodyDe = self::cleanMulti($input['body_de'] ?? '', 0, 10000);
        $ctaLabelEn = self::cleanSingle($input['cta_label_en'] ?? '', 0, 80);
        $ctaLabelDe = self::cleanSingle($input['cta_label_de'] ?? '', 0, 80);
        $accent = is_string($input['accent_color'] ?? null) ? strtolower(trim($input['accent_color'])) : '#14526b';

        if ($slug === null || $name === null || !in_array($category, self::CATEGORIES, true)
            || $subjectEn === null || $subjectDe === null || $headlineEn === null || $headlineDe === null
            || $bodyEn === null || $bodyDe === null || $ctaLabelEn === null || $ctaLabelDe === null
            || preg_match('/^#[0-9a-f]{6}$/D', $accent) !== 1) {
            return null;
        }

        $ctaUrl = null;
        $rawUrl = is_string($input['cta_url'] ?? null) ? trim($input['cta_url']) : '';
        if ($rawUrl !== '') {
            $ctaUrl = self::validUrl($rawUrl);
            if ($ctaUrl === null) {
                return null;
            }
        }

        return new self(
            $id,
            $slug,
            $name,
            $category,
            $subjectEn,
            $subjectDe,
            $headlineEn,
            $headlineDe,
            $bodyEn,
            $bodyDe,
            $ctaLabelEn,
            $ctaLabelDe,
            $ctaUrl,
            $accent,
        );
    }

    public static function validSlug(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $slug = strtolower(trim($raw));
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?$/D', $slug) === 1 ? $slug : null;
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

    /**
     * Built-in starter presets so developers can launch branded thank-you & hot-offer emails in one click.
     *
     * @return list<self>
     */
    public static function starterPresets(string $origin): array
    {
        $shop = rtrim($origin, '/') . '/en/shop';
        $apps = rtrim($origin, '/') . '/en/apps';
        return [
            new self(
                0,
                'thank-you',
                'Thank You & Welcome',
                'thank_you',
                'Thank you for choosing our software!',
                'Vielen Dank für Ihr Vertrauen in unsere Software!',
                'Welcome aboard — we are glad you are here.',
                'Willkommen an Bord — schön, dass Sie da sind.',
                "Thank you for joining our community.\n\nYou can manage your licenses, explore guides, and reach our support team anytime directly from your account dashboard.",
                "Vielen Dank, dass Sie Teil unserer Community sind.\n\nIn Ihrem Kundenkonto können Sie jederzeit Ihre Lizenzen verwalten, Anleitungen lesen und unseren Support erreichen.",
                'Explore apps',
                'Apps entdecken',
                $apps,
                '#14526b',
            ),
            new self(
                0,
                'hot-offer',
                'Hot Offer & Seasonal Discount',
                'offer',
                'Special offer: Save on our Pro license this week',
                'Sonderangebot: Jetzt auf unsere Pro-Lizenz sparen',
                'Limited-time offer for our valued customers',
                'Zeitlich begrenztes Angebot für unsere Kunden',
                "Upgrade today and unlock all Pro features across your devices.\n\nVisit our store to view the current promotional plans and instant licensing.",
                "Wechseln Sie jetzt auf Pro und schalten Sie alle Funktionen frei.\n\nBesuchen Sie unseren Shop für die aktuellen Aktionspreise und sofortige Lizenzierung.",
                'View hot offer',
                'Angebot ansehen',
                $shop,
                '#b45309',
            ),
            new self(
                0,
                'release-update',
                'New Release Announcement',
                'announcement',
                'A new version is now available to download',
                'Eine neue Version steht jetzt zum Download bereit',
                'Fresh release with new features & improvements',
                'Neues Release mit neuen Funktionen & Verbesserungen',
                "We have just published a new release with performance improvements and bug fixes.\n\nCheck the full changelog and download the latest build from our app showcase page.",
                "Wir haben soeben eine neue Version mit Leistungsverbesserungen veröffentlicht.\n\nLesen Sie das vollständige Changelog und laden Sie das Update auf unserer App-Seite herunter.",
                'View changelog',
                'Changelog ansehen',
                $apps,
                '#1b5e3c',
            ),
        ];
    }

    /** @return array<string, mixed> */
    public function forView(string $lang): array
    {
        $de = $lang === 'de';
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'category' => $this->category,
            'subject' => ($de && $this->subjectDe !== '') ? $this->subjectDe : $this->subjectEn,
            'headline' => ($de && $this->headlineDe !== '') ? $this->headlineDe : $this->headlineEn,
            'body' => ($de && $this->bodyDe !== '') ? $this->bodyDe : $this->bodyEn,
            'cta_label' => ($de && $this->ctaLabelDe !== '') ? $this->ctaLabelDe : $this->ctaLabelEn,
            'subject_en' => $this->subjectEn,
            'subject_de' => $this->subjectDe,
            'headline_en' => $this->headlineEn,
            'headline_de' => $this->headlineDe,
            'body_en' => $this->bodyEn,
            'body_de' => $this->bodyDe,
            'cta_label_en' => $this->ctaLabelEn,
            'cta_label_de' => $this->ctaLabelDe,
            'cta_url' => $this->ctaUrl,
            'accent_color' => $this->accentColor,
            'updated_at' => $this->updatedAt,
        ];
    }

    private static function cleanSingle(mixed $raw, int $min, int $max): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $val = trim($raw);
        if (preg_match('/[\x00-\x1F\x7F]/u', $val) === 1) {
            return null;
        }
        $len = mb_strlen($val, 'UTF-8');
        return ($len >= $min && $len <= $max) ? $val : null;
    }

    private static function cleanMulti(mixed $raw, int $min, int $max): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $val = trim(str_replace(["\r\n", "\r"], "\n", $raw));
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $val) === 1) {
            return null;
        }
        $len = mb_strlen($val, 'UTF-8');
        return ($len >= $min && $len <= $max) ? $val : null;
    }
}
