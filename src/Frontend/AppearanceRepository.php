<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

use Fonitas\Platform\Installation\SqlDialect;
use PDO;

final class AppearanceRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function load(): AppearanceSettings
    {
        $stmt = $this->pdo->query('SELECT template_slug, color_palette, font_palette, brand_name, tagline FROM site_appearance WHERE id = 1');
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return AppearanceSettings::defaults();
        }
        return new AppearanceSettings(
            (string) $row['template_slug'],
            (string) $row['color_palette'],
            (string) $row['font_palette'],
            (string) $row['brand_name'],
            (string) $row['tagline'],
        );
    }

    public function save(AppearanceSettings $settings): void
    {
        $stmt = $this->pdo->prepare(SqlDialect::upsertSql(
            $this->pdo,
            'site_appearance',
            ['id', 'template_slug', 'color_palette', 'font_palette', 'brand_name', 'tagline'],
            ['id'],
            ['template_slug', 'color_palette', 'font_palette', 'brand_name', 'tagline'],
            ['1', '?', '?', '?', '?', '?'],
        ));
        $stmt->execute([
            $settings->template,
            $settings->colorPalette,
            $settings->fontPalette,
            $settings->brandName,
            $settings->tagline,
        ]);
    }
}
