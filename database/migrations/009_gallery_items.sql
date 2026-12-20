CREATE TABLE IF NOT EXISTS gallery_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    name VARCHAR(100) NOT NULL,
    title VARCHAR(160) NOT NULL,
    link_url VARCHAR(512) NULL,
    description TEXT NOT NULL,
    image_mime VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    image_etag CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    image_data MEDIUMBLOB NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_gallery_published_order (is_published, sort_order, id),
    INDEX idx_gallery_app (application_id, is_published, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
