<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use RuntimeException;

/**
 * Immutable, deterministic DDL for SQLite and PostgreSQL matching the 25
 * MySQL migrations (001–025) 1-to-1. MySQL/MariaDB continue to execute
 * database/migrations/*.sql directly so existing SHA-256 checksums never drift.
 */
final class PortableSchemaSql
{
    public static function migrationsTableSql(string $driver): string
    {
        if ($driver === SqlDialect::SQLITE) {
            return 'CREATE TABLE IF NOT EXISTS platform_schema_migrations (
                version TEXT NOT NULL PRIMARY KEY,
                checksum TEXT NOT NULL,
                installed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )';
        }
        if ($driver === SqlDialect::PGSQL) {
            return 'CREATE TABLE IF NOT EXISTS platform_schema_migrations (
                version VARCHAR(100) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )';
        }
        return 'CREATE TABLE IF NOT EXISTS platform_schema_migrations (
            version VARCHAR(100) NOT NULL PRIMARY KEY,
            checksum CHAR(64) NOT NULL,
            installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';
    }

    /**
     * Return immutable DDL SQL for a given driver (sqlite|pgsql) and migration version.
     * Multiple statements are separated by semicolons and executed sequentially.
     */
    public static function forVersion(string $driver, string $version): string
    {
        return match ($driver) {
            SqlDialect::SQLITE => self::sqlite($version),
            SqlDialect::PGSQL => self::pgsql($version),
            default => throw new RuntimeException('Unsupported portable schema driver: ' . $driver),
        };
    }

    private static function sqlite(string $version): string
    {
        return match ($version) {
            '001_foundation' => 'CREATE TABLE IF NOT EXISTS platform_installation (
                id INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
                installed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',

            '002_identity_users' => "CREATE TABLE IF NOT EXISTS identity_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NULL,
                verified_at TEXT NULL,
                role TEXT NOT NULL DEFAULT 'customer',
                auth_version INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",

            '003_identity_tokens' => 'CREATE TABLE IF NOT EXISTS identity_tokens (
                user_id INTEGER NOT NULL,
                purpose TEXT NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                expires_at TEXT NOT NULL,
                PRIMARY KEY (user_id, purpose),
                FOREIGN KEY (user_id) REFERENCES identity_users(id) ON DELETE CASCADE
            )',

            '004_identity_rate_limits' => 'CREATE TABLE IF NOT EXISTS identity_rate_limits (
                scope_hash TEXT NOT NULL,
                window_start INTEGER NOT NULL,
                hits INTEGER NOT NULL,
                PRIMARY KEY (scope_hash, window_start)
            );
            CREATE INDEX IF NOT EXISTS idx_identity_rate_limits_window ON identity_rate_limits (window_start)',

            '005_identity_mail_jobs' => 'CREATE TABLE IF NOT EXISTS identity_mail_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL,
                language TEXT NOT NULL,
                purpose TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                available_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_identity_mail_jobs_available ON identity_mail_jobs (available_at, id)',

            '006_commerce_checkout_attempts' => 'CREATE TABLE IF NOT EXISTS commerce_checkout_attempts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                customer_id INTEGER NOT NULL,
                application_id TEXT NOT NULL,
                offer_id TEXT NOT NULL,
                buyer_email TEXT NOT NULL,
                idempotency_key TEXT NOT NULL UNIQUE,
                central_checkout_id TEXT NULL,
                provider TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                accepted_at TEXT NULL,
                UNIQUE (customer_id, application_id, offer_id)
            )',

            '007_oem_purchase_grants' => 'CREATE TABLE IF NOT EXISTS oem_purchase_grants (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                customer_id INTEGER NOT NULL,
                application_id TEXT NOT NULL,
                license_id TEXT NOT NULL,
                grant_token TEXT NOT NULL,
                attached_at TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (customer_id, application_id, license_id)
            )',

            '008_admin_site_settings' => 'CREATE TABLE IF NOT EXISTS admin_site_settings (
                id INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
                brand_name TEXT NOT NULL,
                theme TEXT NOT NULL,
                support_email TEXT NULL,
                hero_title_en TEXT NOT NULL,
                hero_subtitle_en TEXT NOT NULL,
                hero_title_de TEXT NOT NULL,
                hero_subtitle_de TEXT NOT NULL,
                footer_text_en TEXT NOT NULL,
                footer_text_de TEXT NOT NULL,
                updated_by INTEGER NULL,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',

            '009_gallery_items' => 'CREATE TABLE IF NOT EXISTS gallery_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                application_id TEXT NULL,
                name TEXT NOT NULL,
                title TEXT NOT NULL,
                link_url TEXT NULL,
                description TEXT NOT NULL,
                image_mime TEXT NOT NULL,
                image_etag TEXT NOT NULL,
                image_data BLOB NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published INTEGER NOT NULL DEFAULT 1,
                created_by INTEGER NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_gallery_published_order ON gallery_items (is_published, sort_order, id);
            CREATE INDEX IF NOT EXISTS idx_gallery_app ON gallery_items (application_id, is_published, sort_order)',

            '010_support_tickets' => "CREATE TABLE IF NOT EXISTS support_tickets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                customer_id INTEGER NOT NULL,
                application_id TEXT NULL,
                subject TEXT NOT NULL,
                priority TEXT NOT NULL DEFAULT 'normal',
                status TEXT NOT NULL DEFAULT 'open',
                language TEXT NOT NULL DEFAULT 'en',
                last_message_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_support_tickets_customer ON support_tickets (customer_id, status, last_message_at);
            CREATE INDEX IF NOT EXISTS idx_support_tickets_status ON support_tickets (status, last_message_at);
            CREATE INDEX IF NOT EXISTS idx_support_tickets_app ON support_tickets (application_id, status)",

            '011_support_messages' => 'CREATE TABLE IF NOT EXISTS support_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_id INTEGER NOT NULL,
                author_id INTEGER NOT NULL,
                author_role TEXT NOT NULL,
                body TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_support_messages_ticket ON support_messages (ticket_id, id)',

            '012_support_mail_jobs' => 'CREATE TABLE IF NOT EXISTS support_mail_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_id INTEGER NOT NULL,
                recipient_email TEXT NOT NULL,
                language TEXT NOT NULL,
                event_type TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                available_at TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_support_mail_available ON support_mail_jobs (available_at, attempts)',

            '013_identity_support_role' => 'SELECT 1',

            '014_support_ticket_tracking' => 'ALTER TABLE support_tickets ADD COLUMN assigned_to INTEGER NULL;
            ALTER TABLE support_tickets ADD COLUMN first_response_at TEXT NULL;
            ALTER TABLE support_tickets ADD COLUMN closed_at TEXT NULL;
            CREATE INDEX IF NOT EXISTS idx_support_tickets_assigned ON support_tickets (assigned_to, status)',

            '015_support_message_support_role' => 'SELECT 1',

            '016_help_articles' => 'CREATE TABLE IF NOT EXISTS help_articles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                application_id TEXT NULL,
                slug TEXT NOT NULL UNIQUE,
                category TEXT NOT NULL,
                title_en TEXT NOT NULL,
                body_en TEXT NOT NULL,
                title_de TEXT NOT NULL,
                body_de TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published INTEGER NOT NULL DEFAULT 1,
                created_by INTEGER NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_help_pub_cat ON help_articles (is_published, category, sort_order, id);
            CREATE INDEX IF NOT EXISTS idx_help_app ON help_articles (application_id, is_published, sort_order)',

            '017_contact_messages' => "CREATE TABLE IF NOT EXISTS contact_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sender_name TEXT NOT NULL,
                sender_email TEXT NOT NULL,
                subject TEXT NOT NULL,
                message TEXT NOT NULL,
                language TEXT NOT NULL DEFAULT 'en',
                status TEXT NOT NULL DEFAULT 'new',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_contact_status_created ON contact_messages (status, created_at)",

            '018_contact_mail_jobs' => 'CREATE TABLE IF NOT EXISTS contact_mail_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id INTEGER NOT NULL,
                recipient_email TEXT NOT NULL,
                language TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                available_at TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_contact_mail_available ON contact_mail_jobs (available_at, attempts)',

            '019_admin_site_logo' => 'ALTER TABLE admin_site_settings ADD COLUMN logo_mime TEXT NULL;
            ALTER TABLE admin_site_settings ADD COLUMN logo_etag TEXT NULL;
            ALTER TABLE admin_site_settings ADD COLUMN logo_data BLOB NULL',

            '020_cms_pages' => 'CREATE TABLE IF NOT EXISTS cms_pages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                title_en TEXT NOT NULL,
                body_en TEXT NOT NULL,
                title_de TEXT NOT NULL,
                body_de TEXT NOT NULL,
                show_in_footer INTEGER NOT NULL DEFAULT 1,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published INTEGER NOT NULL DEFAULT 1,
                updated_by INTEGER NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_cms_pub_footer ON cms_pages (is_published, show_in_footer, sort_order, id)',

            '021_site_appearance' => "CREATE TABLE IF NOT EXISTS site_appearance (
                id INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
                template_slug TEXT NOT NULL DEFAULT 'default',
                color_palette TEXT NOT NULL DEFAULT 'ocean',
                font_palette TEXT NOT NULL DEFAULT 'modern-sans',
                brand_name TEXT NOT NULL DEFAULT 'Fonitas App Platform',
                tagline TEXT NOT NULL DEFAULT '',
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",

            '022_app_showcase_and_releases' => "CREATE TABLE IF NOT EXISTS app_showcases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                application_id TEXT NULL DEFAULT NULL,
                name TEXT NOT NULL,
                tagline_en TEXT NOT NULL,
                tagline_de TEXT NOT NULL DEFAULT '',
                description_en TEXT NOT NULL,
                description_de TEXT NOT NULL,
                platforms TEXT NOT NULL DEFAULT '',
                requirements_en TEXT NOT NULL,
                requirements_de TEXT NOT NULL,
                install_guide_en TEXT NOT NULL,
                install_guide_de TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published INTEGER NOT NULL DEFAULT 1,
                created_by INTEGER NULL DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_app_showcases_pub ON app_showcases (is_published, sort_order, id);
            CREATE INDEX IF NOT EXISTS idx_app_showcases_app ON app_showcases (application_id);
            CREATE TABLE IF NOT EXISTS app_releases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                showcase_id INTEGER NOT NULL,
                version TEXT NOT NULL,
                release_date TEXT NOT NULL,
                platform TEXT NOT NULL DEFAULT 'all',
                download_url TEXT NULL DEFAULT NULL,
                sha256 TEXT NULL DEFAULT NULL,
                notes_en TEXT NOT NULL,
                notes_de TEXT NOT NULL,
                is_published INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (showcase_id) REFERENCES app_showcases(id) ON DELETE CASCADE
            );
            CREATE INDEX IF NOT EXISTS idx_app_releases_showcase ON app_releases (showcase_id, is_published, release_date, id)",

            '023_email_templates_and_campaigns' => "CREATE TABLE IF NOT EXISTS marketing_email_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                category TEXT NOT NULL DEFAULT 'offer',
                subject_en TEXT NOT NULL,
                subject_de TEXT NOT NULL DEFAULT '',
                headline_en TEXT NOT NULL,
                headline_de TEXT NOT NULL DEFAULT '',
                body_en TEXT NOT NULL,
                body_de TEXT NOT NULL,
                cta_label_en TEXT NOT NULL DEFAULT '',
                cta_label_de TEXT NOT NULL DEFAULT '',
                cta_url TEXT NULL DEFAULT NULL,
                accent_color TEXT NOT NULL DEFAULT '#14526b',
                updated_by INTEGER NULL DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_marketing_templates_cat ON marketing_email_templates (category, id);
            CREATE TABLE IF NOT EXISTS marketing_campaigns (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                template_id INTEGER NULL DEFAULT NULL,
                title TEXT NOT NULL,
                language TEXT NOT NULL DEFAULT 'en',
                subject TEXT NOT NULL,
                headline TEXT NOT NULL,
                body TEXT NOT NULL,
                cta_label TEXT NOT NULL DEFAULT '',
                cta_url TEXT NULL DEFAULT NULL,
                accent_color TEXT NOT NULL DEFAULT '#14526b',
                status TEXT NOT NULL DEFAULT 'queued',
                total_recipients INTEGER NOT NULL DEFAULT 0,
                sent_count INTEGER NOT NULL DEFAULT 0,
                failed_count INTEGER NOT NULL DEFAULT 0,
                created_by INTEGER NULL DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (template_id) REFERENCES marketing_email_templates(id) ON DELETE SET NULL
            );
            CREATE INDEX IF NOT EXISTS idx_marketing_campaigns_status ON marketing_campaigns (status, id);
            CREATE TABLE IF NOT EXISTS marketing_mail_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                campaign_id INTEGER NOT NULL,
                recipient_email TEXT NOT NULL,
                unsubscribe_token TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                available_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                sent_at TEXT NULL DEFAULT NULL,
                last_error TEXT NULL DEFAULT NULL,
                FOREIGN KEY (campaign_id) REFERENCES marketing_campaigns(id) ON DELETE CASCADE
            );
            CREATE INDEX IF NOT EXISTS idx_marketing_mail_jobs_due ON marketing_mail_jobs (sent_at, available_at, attempts);
            CREATE INDEX IF NOT EXISTS idx_marketing_mail_jobs_token ON marketing_mail_jobs (unsubscribe_token);
            CREATE TABLE IF NOT EXISTS marketing_unsubscribes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                unsubscribed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",

            '024_encrypt_sensitive_columns' => 'SELECT 1',

            '025_app_release_files' => 'ALTER TABLE app_releases ADD COLUMN file_name TEXT NULL DEFAULT NULL;
            ALTER TABLE app_releases ADD COLUMN file_size INTEGER NULL DEFAULT NULL;
            ALTER TABLE app_releases ADD COLUMN file_mime TEXT NULL DEFAULT NULL;
            ALTER TABLE app_releases ADD COLUMN storage_key TEXT NULL DEFAULT NULL',

            default => throw new RuntimeException('Unknown migration version: ' . $version),
        };
    }

    private static function pgsql(string $version): string
    {
        return match ($version) {
            '001_foundation' => 'CREATE TABLE IF NOT EXISTS platform_installation (
                id SMALLINT NOT NULL PRIMARY KEY,
                installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT platform_installation_singleton CHECK (id = 1)
            )',

            '002_identity_users' => "CREATE TABLE IF NOT EXISTS identity_users (
                id BIGSERIAL PRIMARY KEY,
                email VARCHAR(254) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NULL,
                verified_at TIMESTAMP NULL,
                role VARCHAR(16) NOT NULL DEFAULT 'customer',
                auth_version INTEGER NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",

            '003_identity_tokens' => 'CREATE TABLE IF NOT EXISTS identity_tokens (
                user_id BIGINT NOT NULL REFERENCES identity_users(id) ON DELETE CASCADE,
                purpose VARCHAR(16) NOT NULL,
                token_hash CHAR(64) NOT NULL UNIQUE,
                expires_at TIMESTAMP NOT NULL,
                PRIMARY KEY (user_id, purpose)
            )',

            '004_identity_rate_limits' => 'CREATE TABLE IF NOT EXISTS identity_rate_limits (
                scope_hash CHAR(64) NOT NULL,
                window_start BIGINT NOT NULL,
                hits INTEGER NOT NULL,
                PRIMARY KEY (scope_hash, window_start)
            );
            CREATE INDEX IF NOT EXISTS idx_identity_rate_limits_window ON identity_rate_limits (window_start)',

            '005_identity_mail_jobs' => 'CREATE TABLE IF NOT EXISTS identity_mail_jobs (
                id BIGSERIAL PRIMARY KEY,
                email VARCHAR(254) NOT NULL,
                language VARCHAR(8) NOT NULL,
                purpose VARCHAR(16) NOT NULL,
                attempts SMALLINT NOT NULL DEFAULT 0,
                available_at TIMESTAMP NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_identity_mail_jobs_available ON identity_mail_jobs (available_at, id)',

            '006_commerce_checkout_attempts' => 'CREATE TABLE IF NOT EXISTS commerce_checkout_attempts (
                id BIGSERIAL PRIMARY KEY,
                customer_id BIGINT NOT NULL,
                application_id CHAR(36) NOT NULL,
                offer_id CHAR(36) NOT NULL,
                buyer_email VARCHAR(254) NOT NULL,
                idempotency_key CHAR(64) NOT NULL UNIQUE,
                central_checkout_id CHAR(36) NULL,
                provider VARCHAR(16) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                accepted_at TIMESTAMP NULL,
                CONSTRAINT one_logical_checkout UNIQUE (customer_id, application_id, offer_id)
            )',

            '007_oem_purchase_grants' => 'CREATE TABLE IF NOT EXISTS oem_purchase_grants (
                id BIGSERIAL PRIMARY KEY,
                customer_id BIGINT NOT NULL,
                application_id CHAR(36) NOT NULL,
                license_id CHAR(36) NOT NULL,
                grant_token VARCHAR(512) NOT NULL,
                attached_at TIMESTAMP NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT one_grant_per_customer UNIQUE (customer_id, application_id, license_id)
            )',

            '008_admin_site_settings' => 'CREATE TABLE IF NOT EXISTS admin_site_settings (
                id SMALLINT NOT NULL PRIMARY KEY,
                brand_name VARCHAR(80) NOT NULL,
                theme VARCHAR(24) NOT NULL,
                support_email VARCHAR(254) NULL,
                hero_title_en VARCHAR(160) NOT NULL,
                hero_subtitle_en VARCHAR(400) NOT NULL,
                hero_title_de VARCHAR(160) NOT NULL,
                hero_subtitle_de VARCHAR(400) NOT NULL,
                footer_text_en VARCHAR(240) NOT NULL,
                footer_text_de VARCHAR(240) NOT NULL,
                updated_by BIGINT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT admin_site_settings_singleton CHECK (id = 1)
            )',

            '009_gallery_items' => 'CREATE TABLE IF NOT EXISTS gallery_items (
                id BIGSERIAL PRIMARY KEY,
                application_id CHAR(36) NULL,
                name VARCHAR(100) NOT NULL,
                title VARCHAR(160) NOT NULL,
                link_url VARCHAR(512) NULL,
                description TEXT NOT NULL,
                image_mime VARCHAR(32) NOT NULL,
                image_etag CHAR(64) NOT NULL,
                image_data BYTEA NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published SMALLINT NOT NULL DEFAULT 1,
                created_by BIGINT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_gallery_published_order ON gallery_items (is_published, sort_order, id);
            CREATE INDEX IF NOT EXISTS idx_gallery_app ON gallery_items (application_id, is_published, sort_order)',

            '010_support_tickets' => "CREATE TABLE IF NOT EXISTS support_tickets (
                id BIGSERIAL PRIMARY KEY,
                customer_id BIGINT NOT NULL,
                application_id CHAR(36) NULL,
                subject TEXT NOT NULL,
                priority VARCHAR(16) NOT NULL DEFAULT 'normal',
                status VARCHAR(16) NOT NULL DEFAULT 'open',
                language VARCHAR(8) NOT NULL DEFAULT 'en',
                last_message_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_support_tickets_customer ON support_tickets (customer_id, status, last_message_at);
            CREATE INDEX IF NOT EXISTS idx_support_tickets_status ON support_tickets (status, last_message_at);
            CREATE INDEX IF NOT EXISTS idx_support_tickets_app ON support_tickets (application_id, status)",

            '011_support_messages' => 'CREATE TABLE IF NOT EXISTS support_messages (
                id BIGSERIAL PRIMARY KEY,
                ticket_id BIGINT NOT NULL,
                author_id BIGINT NOT NULL,
                author_role VARCHAR(16) NOT NULL,
                body TEXT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_support_messages_ticket ON support_messages (ticket_id, id)',

            '012_support_mail_jobs' => 'CREATE TABLE IF NOT EXISTS support_mail_jobs (
                id BIGSERIAL PRIMARY KEY,
                ticket_id BIGINT NOT NULL,
                recipient_email VARCHAR(254) NOT NULL,
                language VARCHAR(8) NOT NULL,
                event_type VARCHAR(32) NOT NULL,
                attempts SMALLINT NOT NULL DEFAULT 0,
                available_at TIMESTAMP NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_support_mail_available ON support_mail_jobs (available_at, attempts)',

            '013_identity_support_role' => 'SELECT 1',

            '014_support_ticket_tracking' => 'ALTER TABLE support_tickets ADD COLUMN IF NOT EXISTS assigned_to BIGINT NULL;
            ALTER TABLE support_tickets ADD COLUMN IF NOT EXISTS first_response_at TIMESTAMP NULL;
            ALTER TABLE support_tickets ADD COLUMN IF NOT EXISTS closed_at TIMESTAMP NULL;
            CREATE INDEX IF NOT EXISTS idx_support_tickets_assigned ON support_tickets (assigned_to, status)',

            '015_support_message_support_role' => 'SELECT 1',

            '016_help_articles' => 'CREATE TABLE IF NOT EXISTS help_articles (
                id BIGSERIAL PRIMARY KEY,
                application_id CHAR(36) NULL,
                slug VARCHAR(100) NOT NULL UNIQUE,
                category VARCHAR(60) NOT NULL,
                title_en VARCHAR(160) NOT NULL,
                body_en TEXT NOT NULL,
                title_de VARCHAR(160) NOT NULL,
                body_de TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published SMALLINT NOT NULL DEFAULT 1,
                created_by BIGINT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_help_pub_cat ON help_articles (is_published, category, sort_order, id);
            CREATE INDEX IF NOT EXISTS idx_help_app ON help_articles (application_id, is_published, sort_order)',

            '017_contact_messages' => "CREATE TABLE IF NOT EXISTS contact_messages (
                id BIGSERIAL PRIMARY KEY,
                sender_name TEXT NOT NULL,
                sender_email TEXT NOT NULL,
                subject TEXT NOT NULL,
                message TEXT NOT NULL,
                language VARCHAR(8) NOT NULL DEFAULT 'en',
                status VARCHAR(16) NOT NULL DEFAULT 'new',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_contact_status_created ON contact_messages (status, created_at)",

            '018_contact_mail_jobs' => 'CREATE TABLE IF NOT EXISTS contact_mail_jobs (
                id BIGSERIAL PRIMARY KEY,
                message_id BIGINT NOT NULL,
                recipient_email VARCHAR(254) NOT NULL,
                language VARCHAR(8) NOT NULL,
                attempts SMALLINT NOT NULL DEFAULT 0,
                available_at TIMESTAMP NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_contact_mail_available ON contact_mail_jobs (available_at, attempts)',

            '019_admin_site_logo' => 'ALTER TABLE admin_site_settings ADD COLUMN IF NOT EXISTS logo_mime VARCHAR(32) NULL;
            ALTER TABLE admin_site_settings ADD COLUMN IF NOT EXISTS logo_etag CHAR(64) NULL;
            ALTER TABLE admin_site_settings ADD COLUMN IF NOT EXISTS logo_data BYTEA NULL',

            '020_cms_pages' => 'CREATE TABLE IF NOT EXISTS cms_pages (
                id BIGSERIAL PRIMARY KEY,
                slug VARCHAR(80) NOT NULL UNIQUE,
                title_en VARCHAR(160) NOT NULL,
                body_en TEXT NOT NULL,
                title_de VARCHAR(160) NOT NULL,
                body_de TEXT NOT NULL,
                show_in_footer SMALLINT NOT NULL DEFAULT 1,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published SMALLINT NOT NULL DEFAULT 1,
                updated_by BIGINT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_cms_pub_footer ON cms_pages (is_published, show_in_footer, sort_order, id)',

            '021_site_appearance' => "CREATE TABLE IF NOT EXISTS site_appearance (
                id SMALLINT NOT NULL PRIMARY KEY,
                template_slug VARCHAR(64) NOT NULL DEFAULT 'default',
                color_palette VARCHAR(64) NOT NULL DEFAULT 'ocean',
                font_palette VARCHAR(64) NOT NULL DEFAULT 'modern-sans',
                brand_name VARCHAR(120) NOT NULL DEFAULT 'Fonitas App Platform',
                tagline VARCHAR(255) NOT NULL DEFAULT '',
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT site_appearance_singleton CHECK (id = 1)
            )",

            '022_app_showcase_and_releases' => "CREATE TABLE IF NOT EXISTS app_showcases (
                id BIGSERIAL PRIMARY KEY,
                slug VARCHAR(80) NOT NULL UNIQUE,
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
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_published SMALLINT NOT NULL DEFAULT 1,
                created_by BIGINT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_app_showcases_pub ON app_showcases (is_published, sort_order, id);
            CREATE INDEX IF NOT EXISTS idx_app_showcases_app ON app_showcases (application_id);
            CREATE TABLE IF NOT EXISTS app_releases (
                id BIGSERIAL PRIMARY KEY,
                showcase_id BIGINT NOT NULL REFERENCES app_showcases(id) ON DELETE CASCADE,
                version VARCHAR(40) NOT NULL,
                release_date DATE NOT NULL,
                platform VARCHAR(32) NOT NULL DEFAULT 'all',
                download_url VARCHAR(500) NULL DEFAULT NULL,
                sha256 CHAR(64) NULL DEFAULT NULL,
                notes_en TEXT NOT NULL,
                notes_de TEXT NOT NULL,
                is_published SMALLINT NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_app_releases_showcase ON app_releases (showcase_id, is_published, release_date, id)",

            '023_email_templates_and_campaigns' => "CREATE TABLE IF NOT EXISTS marketing_email_templates (
                id BIGSERIAL PRIMARY KEY,
                slug VARCHAR(64) NOT NULL UNIQUE,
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
                updated_by BIGINT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_marketing_templates_cat ON marketing_email_templates (category, id);
            CREATE TABLE IF NOT EXISTS marketing_campaigns (
                id BIGSERIAL PRIMARY KEY,
                template_id BIGINT NULL DEFAULT NULL REFERENCES marketing_email_templates(id) ON DELETE SET NULL,
                title VARCHAR(160) NOT NULL,
                language CHAR(2) NOT NULL DEFAULT 'en',
                subject VARCHAR(180) NOT NULL,
                headline VARCHAR(180) NOT NULL,
                body TEXT NOT NULL,
                cta_label VARCHAR(80) NOT NULL DEFAULT '',
                cta_url VARCHAR(500) NULL DEFAULT NULL,
                accent_color CHAR(7) NOT NULL DEFAULT '#14526b',
                status VARCHAR(24) NOT NULL DEFAULT 'queued',
                total_recipients INTEGER NOT NULL DEFAULT 0,
                sent_count INTEGER NOT NULL DEFAULT 0,
                failed_count INTEGER NOT NULL DEFAULT 0,
                created_by BIGINT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_marketing_campaigns_status ON marketing_campaigns (status, id);
            CREATE TABLE IF NOT EXISTS marketing_mail_jobs (
                id BIGSERIAL PRIMARY KEY,
                campaign_id BIGINT NOT NULL REFERENCES marketing_campaigns(id) ON DELETE CASCADE,
                recipient_email VARCHAR(254) NOT NULL,
                unsubscribe_token CHAR(64) NOT NULL,
                attempts SMALLINT NOT NULL DEFAULT 0,
                available_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                sent_at TIMESTAMP NULL DEFAULT NULL,
                last_error VARCHAR(255) NULL DEFAULT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_marketing_mail_jobs_due ON marketing_mail_jobs (sent_at, available_at, attempts);
            CREATE INDEX IF NOT EXISTS idx_marketing_mail_jobs_token ON marketing_mail_jobs (unsubscribe_token);
            CREATE TABLE IF NOT EXISTS marketing_unsubscribes (
                id BIGSERIAL PRIMARY KEY,
                email VARCHAR(254) NOT NULL UNIQUE,
                unsubscribed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",

            '024_encrypt_sensitive_columns' => 'SELECT 1',

            '025_app_release_files' => 'ALTER TABLE app_releases ADD COLUMN IF NOT EXISTS file_name VARCHAR(180) NULL DEFAULT NULL;
            ALTER TABLE app_releases ADD COLUMN IF NOT EXISTS file_size BIGINT NULL DEFAULT NULL;
            ALTER TABLE app_releases ADD COLUMN IF NOT EXISTS file_mime VARCHAR(120) NULL DEFAULT NULL;
            ALTER TABLE app_releases ADD COLUMN IF NOT EXISTS storage_key VARCHAR(80) NULL DEFAULT NULL',

            default => throw new RuntimeException('Unknown migration version: ' . $version),
        };
    }
}
