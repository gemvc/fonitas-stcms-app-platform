CREATE TABLE IF NOT EXISTS commerce_checkout_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id BIGINT UNSIGNED NOT NULL,
    application_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    offer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    buyer_email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    idempotency_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    central_checkout_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    provider ENUM('STRIPE','FREE') NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at DATETIME NULL,
    UNIQUE KEY one_logical_checkout (customer_id, application_id, offer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
