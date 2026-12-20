<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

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
        $stmt = $this->pdo->prepare(
            'INSERT INTO site_appearance (id, template_slug, color_palette, font_palette, brand_name, tagline)
             VALUES (1, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               template_slug = VALUES(template_slug),
               color_palette = VALUES(color_palette),
               font_palette = VALUES(font_palette),
               brand_name = VALUES(brand_name),
               tagline = VALUES(tagline)'
        );
        $stmt->execute([
            $settings->template,
            $settings->colorPalette,
            $settings->fontPalette,
            $settings->brandName,
            $settings->tagline,
        ]);
    }
}
