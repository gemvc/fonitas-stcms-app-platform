CREATE TABLE IF NOT EXISTS app_showcases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(80) NOT NULL,
    application_id CHAR(36) NULL DEFAULT NULL,
    name VARCHAR(120) NOT NULL,
    tagline_en VARCHAR(200) NOT NULL,
    tagline_de VARCHAR(200) NOT NULL DEFAULT '',
    description_en TEXT NOT NULL,
    description_de TEXT NOT NULL,
    platforms VARCHAR(255) NOT NULL DEFAULT '',
    requirements_en TEXT NOT NULL,
    requirements_de TEXT NOT NULL,
    install_guide_en TEXT NOT NULL,
    install_guide_de TEXT NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_app_showcases_slug (slug),
    KEY idx_app_showcases_pub (is_published, sort_order, id),
    KEY idx_app_showcases_app (application_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_releases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    showcase_id BIGINT UNSIGNED NOT NULL,
    version VARCHAR(40) NOT NULL,
    release_date DATE NOT NULL,
    platform VARCHAR(32) NOT NULL DEFAULT 'all',
    download_url VARCHAR(500) NULL DEFAULT NULL,
    sha256 CHAR(64) NULL DEFAULT NULL,
    notes_en TEXT NOT NULL,
    notes_de TEXT NOT NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_app_releases_showcase (showcase_id, is_published, release_date, id),
    CONSTRAINT fk_app_releases_showcase FOREIGN KEY (showcase_id) REFERENCES app_showcases(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
