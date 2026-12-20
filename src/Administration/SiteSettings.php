<?php

declare(strict_types=1);

namespace Fonitas\Platform\Administration;

use Fonitas\Platform\Identity\Credentials;

/** Immutable owner-configured site branding and public copy with CSP-safe theme presets. */
final readonly class SiteSettings
{
    public const THEMES = ['ocean', 'slate', 'forest', 'indigo', 'amber', 'rose'];

    public const DEFAULT_BRAND_NAME = 'Fonitas App Platform';
    public const DEFAULT_THEME = 'ocean';
    public const DEFAULT_HERO_TITLE_EN = 'Welcome to your application website.';
    public const DEFAULT_HERO_SUBTITLE_EN = 'This starter website is served from your own installation. Customize the theme and content for your application.';
    public const DEFAULT_HERO_TITLE_DE = 'Willkommen auf Ihrer Anwendungswebsite.';
    public const DEFAULT_HERO_SUBTITLE_DE = 'Diese Startseite wird aus Ihrer eigenen Installation ausgeliefert. Passen Sie Design und Inhalte für Ihre Anwendung an.';
    public const DEFAULT_FOOTER_EN = '';
    public const DEFAULT_FOOTER_DE = '';

    public function __construct(
        public string $brandName,
        public string $theme,
        public ?string $supportEmail,
        public string $heroTitleEn,
        public string $heroSubtitleEn,
        public string $heroTitleDe,
        public string $heroSubtitleDe,
        public string $footerTextEn,
        public string $footerTextDe,
        public ?string $logoEtag = null,
    ) {
    }

    public static function defaults(): self
    {
        return new self(
            self::DEFAULT_BRAND_NAME,
            self::DEFAULT_THEME,
            null,
            self::DEFAULT_HERO_TITLE_EN,
            self::DEFAULT_HERO_SUBTITLE_EN,
            self::DEFAULT_HERO_TITLE_DE,
            self::DEFAULT_HERO_SUBTITLE_DE,
            self::DEFAULT_FOOTER_EN,
            self::DEFAULT_FOOTER_DE,
            null,
        );
    }

    /**
     * Validate and normalize owner-submitted settings form input.
     *
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $input): ?self
    {
        $brandName = self::cleanText($input['brand_name'] ?? null, 1, 80);
        $theme = is_string($input['theme'] ?? null) ? trim($input['theme']) : '';
        $rawEmail = is_string($input['support_email'] ?? null) ? trim($input['support_email']) : '';
        $supportEmail = $rawEmail === '' ? null : Credentials::email($rawEmail);
        $heroTitleEn = self::cleanText($input['hero_title_en'] ?? null, 1, 160);
        $heroSubtitleEn = self::cleanText($input['hero_subtitle_en'] ?? null, 1, 400);
        $heroTitleDe = self::cleanText($input['hero_title_de'] ?? null, 1, 160);
        $heroSubtitleDe = self::cleanText($input['hero_subtitle_de'] ?? null, 1, 400);
        $footerTextEn = self::cleanText($input['footer_text_en'] ?? '', 0, 240);
        $footerTextDe = self::cleanText($input['footer_text_de'] ?? '', 0, 240);

        if ($brandName === null || !in_array($theme, self::THEMES, true)
            || ($rawEmail !== '' && $supportEmail === null)
            || $heroTitleEn === null || $heroSubtitleEn === null
            || $heroTitleDe === null || $heroSubtitleDe === null
            || $footerTextEn === null || $footerTextDe === null) {
            return null;
        }

        return new self(
            $brandName,
            $theme,
            $supportEmail,
            $heroTitleEn,
            $heroSubtitleEn,
            $heroTitleDe,
            $heroSubtitleDe,
            $footerTextEn,
            $footerTextDe,
            null,
        );
    }

    /** @return array<string, mixed> */
    public function forView(string $lang): array
    {
        $de = $lang === 'de';
        return [
            'brand_name' => $this->brandName,
            'theme' => in_array($this->theme, self::THEMES, true) ? $this->theme : self::DEFAULT_THEME,
            'support_email' => $this->supportEmail,
            'logo_url' => $this->logoEtag !== null ? '/media/brand/logo?v=' . substr($this->logoEtag, 0, 12) : null,
            'hero_title' => $de ? $this->heroTitleDe : $this->heroTitleEn,
            'hero_subtitle' => $de ? $this->heroSubtitleDe : $this->heroSubtitleEn,
            'footer_text' => $de ? $this->footerTextDe : $this->footerTextEn,
            'hero_title_en' => $this->heroTitleEn,
            'hero_subtitle_en' => $this->heroSubtitleEn,
            'hero_title_de' => $this->heroTitleDe,
            'hero_subtitle_de' => $this->heroSubtitleDe,
            'footer_text_en' => $this->footerTextEn,
            'footer_text_de' => $this->footerTextDe,
        ];
    }

    private static function cleanText(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return null;
        }
        $length = strlen($trimmed);
        if ($length < $min || $length > $max) {
            return null;
        }
        return $trimmed;
    }
}
