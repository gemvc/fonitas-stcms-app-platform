CREATE TABLE IF NOT EXISTS admin_site_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    brand_name VARCHAR(80) NOT NULL,
    theme VARCHAR(24) NOT NULL,
    support_email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NULL,
    hero_title_en VARCHAR(160) NOT NULL,
    hero_subtitle_en VARCHAR(400) NOT NULL,
    hero_title_de VARCHAR(160) NOT NULL,
    hero_subtitle_de VARCHAR(400) NOT NULL,
    footer_text_en VARCHAR(240) NOT NULL,
    footer_text_de VARCHAR(240) NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT admin_site_settings_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
