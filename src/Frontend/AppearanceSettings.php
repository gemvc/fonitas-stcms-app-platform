<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

final readonly class AppearanceSettings
{
    public const DEFAULT_TEMPLATE = 'default';
    public const DEFAULT_COLOR_PALETTE = 'ocean';
    public const DEFAULT_FONT_PALETTE = 'modern-sans';
    public const DEFAULT_BRAND_NAME = 'Fonitas App Platform';

    public function __construct(
        public string $template,
        public string $colorPalette,
        public string $fontPalette,
        public string $brandName,
        public string $tagline,
    ) {
    }

    public static function defaults(): self
    {
        return new self(
            self::DEFAULT_TEMPLATE,
            self::DEFAULT_COLOR_PALETTE,
            self::DEFAULT_FONT_PALETTE,
            self::DEFAULT_BRAND_NAME,
            '',
        );
    }

    public static function validText(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return null;
        }
        $trimmed = trim($value);
        $len = mb_strlen($trimmed, 'UTF-8');
        if ($len < $min || $len > $max) {
            return null;
        }
        return $trimmed;
    }

    /** Safe ViewModel exposed to Twig templates; never includes secrets or raw paths. */
    public function forView(ThemeRegistry $registry): array
    {
        $template = $registry->hasTemplate($this->template) ? $this->template : self::DEFAULT_TEMPLATE;
        $color = $registry->hasColorPalette($this->colorPalette) ? $this->colorPalette : self::DEFAULT_COLOR_PALETTE;
        $font = $registry->hasFontPalette($this->fontPalette) ? $this->fontPalette : self::DEFAULT_FONT_PALETTE;

        $meta = $registry->templates()[$template] ?? null;
        $hasCustomCss = is_array($meta) && ($meta['has_custom_css'] ?? false) === true;

        return [
            'template' => $template,
            'layout' => $registry->layoutFor($template),
            'custom_css_url' => $hasCustomCss ? '/media/theme/' . $template . '.css' : null,
            'color_palette' => $color,
            'font_palette' => $font,
            'brand_name' => $this->brandName !== '' ? $this->brandName : self::DEFAULT_BRAND_NAME,
            'tagline' => $this->tagline,
        ];
    }
}
