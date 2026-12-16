CREATE TABLE IF NOT EXISTS oem_purchase_grants (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id BIGINT UNSIGNED NOT NULL,
    application_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    license_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    grant_token CHAR(68) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attached_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY one_grant_per_customer (customer_id, application_id, license_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
