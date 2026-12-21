CREATE TABLE IF NOT EXISTS marketing_email_templates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL,
    category VARCHAR(32) NOT NULL DEFAULT 'offer',
    subject_en VARCHAR(180) NOT NULL,
    subject_de VARCHAR(180) NOT NULL DEFAULT '',
    headline_en VARCHAR(180) NOT NULL,
    headline_de VARCHAR(180) NOT NULL DEFAULT '',
    body_en TEXT NOT NULL,
    body_de TEXT NOT NULL,
    cta_label_en VARCHAR(80) NOT NULL DEFAULT '',
    cta_label_de VARCHAR(80) NOT NULL DEFAULT '',
    cta_url VARCHAR(500) NULL DEFAULT NULL,
    accent_color CHAR(7) NOT NULL DEFAULT '#14526b',
    updated_by BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_marketing_templates_slug (slug),
    KEY idx_marketing_templates_cat (category, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS marketing_campaigns (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    template_id BIGINT UNSIGNED NULL DEFAULT NULL,
    title VARCHAR(160) NOT NULL,
    language CHAR(2) NOT NULL DEFAULT 'en',
    subject VARCHAR(180) NOT NULL,
    headline VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    cta_label VARCHAR(80) NOT NULL DEFAULT '',
    cta_url VARCHAR(500) NULL DEFAULT NULL,
    accent_color CHAR(7) NOT NULL DEFAULT '#14526b',
    status VARCHAR(24) NOT NULL DEFAULT 'queued',
    total_recipients INT UNSIGNED NOT NULL DEFAULT 0,
    sent_count INT UNSIGNED NOT NULL DEFAULT 0,
    failed_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_marketing_campaigns_status (status, id),
    CONSTRAINT fk_marketing_campaigns_template FOREIGN KEY (template_id) REFERENCES marketing_email_templates(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS marketing_mail_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    campaign_id BIGINT UNSIGNED NOT NULL,
    recipient_email VARCHAR(254) NOT NULL,
    unsubscribe_token CHAR(64) NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at TIMESTAMP NULL DEFAULT NULL,
    last_error VARCHAR(255) NULL DEFAULT NULL,
    KEY idx_marketing_mail_jobs_due (sent_at, available_at, attempts),
    KEY idx_marketing_mail_jobs_token (unsubscribe_token),
    CONSTRAINT fk_marketing_mail_jobs_campaign FOREIGN KEY (campaign_id) REFERENCES marketing_campaigns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS marketing_unsubscribes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) NOT NULL,
    unsubscribed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_marketing_unsub_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
