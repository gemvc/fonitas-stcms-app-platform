<?php

declare(strict_types=1);

namespace Fonitas\Platform\Installation;

use PDO;
use RuntimeException;
use Throwable;

/** Immutable ordered, checksummed, repeatable MySQL migrations. */
final class Schema
{
    private const VERSIONS = [
        '001_foundation',
        '002_identity_users',
        '003_identity_tokens',
        '004_identity_rate_limits',
        '005_identity_mail_jobs',
        '006_commerce_checkout_attempts',
        '007_oem_purchase_grants',
        '008_admin_site_settings',
        '009_gallery_items',
        '010_support_tickets',
        '011_support_messages',
        '012_support_mail_jobs',
        '013_identity_support_role',
        '014_support_ticket_tracking',
        '015_support_message_support_role',
        '016_help_articles',
        '017_contact_messages',
        '018_contact_mail_jobs',
        '019_admin_site_logo',
        '020_cms_pages',
        '021_site_appearance',
        '022_app_showcase_and_releases',
        '023_email_templates_and_campaigns',
    ];

    public function __construct(private readonly PDO $pdo, private readonly string $root)
    {
    }

    private function migration(string $version): string
    {
        $sql = file_get_contents($this->root . '/database/migrations/' . $version . '.sql');
        if ($sql === false || $sql === '') {
            throw new RuntimeException('Migration missing.');
        }
        return $sql;
    }

    /** Return the size of the validated prefix; refuse drift or unknown versions. */
    private function appliedCount(): int
    {
        $entries = $this->pdo->query('SELECT version, checksum FROM platform_schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($entries as $i => $entry) {
            $version = self::VERSIONS[$i] ?? null;
            if ($version === null || $entry['version'] !== $version
                || !hash_equals(hash('sha256', $this->migration($version)), $entry['checksum'])) {
                throw new RuntimeException('Incompatible migration history.');
            }
        }
        if ($entries !== [] && (int) $this->pdo->query('SELECT COUNT(*) FROM platform_installation WHERE id = 1')->fetchColumn() !== 1) {
            throw new RuntimeException('Foundation installation marker missing.');
        }
        return count($entries);
    }

    public function isReady(): bool
    {
        if ($this->appliedCount() !== count(self::VERSIONS)) {
            return false;
        }
        // Verify required tables and columns exist even if someone manually dropped a table.
        $this->pdo->query('SELECT id,email,password_hash,verified_at,role,auth_version FROM identity_users LIMIT 0');
        $this->pdo->query('SELECT user_id,purpose,token_hash,expires_at FROM identity_tokens LIMIT 0');
        $this->pdo->query('SELECT scope_hash,window_start,hits FROM identity_rate_limits LIMIT 0');
        $this->pdo->query('SELECT id,email,language,purpose,attempts,available_at FROM identity_mail_jobs LIMIT 0');
        $this->pdo->query('SELECT id,customer_id,application_id,offer_id,buyer_email,idempotency_key,central_checkout_id,provider,created_at,accepted_at FROM commerce_checkout_attempts LIMIT 0');
        $this->pdo->query('SELECT id,customer_id,application_id,license_id,grant_token,attached_at,created_at FROM oem_purchase_grants LIMIT 0');
        $this->pdo->query('SELECT id,brand_name,theme,support_email,logo_mime,logo_etag,hero_title_en,hero_subtitle_en,hero_title_de,hero_subtitle_de,footer_text_en,footer_text_de,updated_by,updated_at FROM admin_site_settings LIMIT 0');
        $this->pdo->query('SELECT id,application_id,name,title,link_url,description,image_mime,image_etag,sort_order,is_published,created_by,created_at,updated_at FROM gallery_items LIMIT 0');
        $this->pdo->query('SELECT id,customer_id,assigned_to,application_id,subject,priority,status,language,last_message_at,first_response_at,closed_at,created_at,updated_at FROM support_tickets LIMIT 0');
        $this->pdo->query('SELECT id,ticket_id,author_id,author_role,body,created_at FROM support_messages LIMIT 0');
        $this->pdo->query('SELECT id,ticket_id,recipient_email,language,event_type,attempts,available_at FROM support_mail_jobs LIMIT 0');
        $this->pdo->query('SELECT id,application_id,slug,category,title_en,body_en,title_de,body_de,sort_order,is_published,created_by,created_at,updated_at FROM help_articles LIMIT 0');
        $this->pdo->query('SELECT id,sender_name,sender_email,subject,message,language,status,created_at FROM contact_messages LIMIT 0');
        $this->pdo->query('SELECT id,message_id,recipient_email,language,attempts,available_at FROM contact_mail_jobs LIMIT 0');
        $this->pdo->query('SELECT id,slug,title_en,body_en,title_de,body_de,show_in_footer,sort_order,is_published,updated_by,created_at,updated_at FROM cms_pages LIMIT 0');
        $this->pdo->query('SELECT id,template_slug,color_palette,font_palette,brand_name,tagline FROM site_appearance LIMIT 0');
        $this->pdo->query('SELECT id,slug,application_id,name,tagline_en,tagline_de,description_en,description_de,platforms,requirements_en,requirements_de,install_guide_en,install_guide_de,sort_order,is_published,created_by,created_at,updated_at FROM app_showcases LIMIT 0');
        $this->pdo->query('SELECT id,showcase_id,version,release_date,platform,download_url,sha256,notes_en,notes_de,is_published,created_at FROM app_releases LIMIT 0');
        $this->pdo->query('SELECT id,slug,name,category,subject_en,subject_de,headline_en,headline_de,body_en,body_de,cta_label_en,cta_label_de,cta_url,accent_color,updated_by,created_at,updated_at FROM marketing_email_templates LIMIT 0');
        $this->pdo->query('SELECT id,template_id,title,language,subject,headline,body,cta_label,cta_url,accent_color,status,total_recipients,sent_count,failed_count,created_by,created_at FROM marketing_campaigns LIMIT 0');
        $this->pdo->query('SELECT id,campaign_id,recipient_email,unsubscribe_token,attempts,available_at,sent_at,last_error FROM marketing_mail_jobs LIMIT 0');
        $this->pdo->query('SELECT id,email,unsubscribed_at FROM marketing_unsubscribes LIMIT 0');
        return true;
    }

    public function install(): void
    {
        $lockName = 'fonitas:' . substr(hash('sha256', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 48);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Could not acquire installation lock.');
        }

        try {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS platform_schema_migrations (
                version VARCHAR(100) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
            $applied = $this->appliedCount();
            foreach (array_slice(self::VERSIONS, $applied) as $version) {
                $sql = $this->migration($version);
                // MySQL DDL commits implicitly. Each file contains one idempotent DDL statement.
                $this->pdo->exec($sql);
                $this->pdo->beginTransaction();
                if ($version === '001_foundation') {
                    $this->pdo->exec('INSERT INTO platform_installation (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 1');
                }
                $statement = $this->pdo->prepare('INSERT INTO platform_schema_migrations (version, checksum) VALUES (?, ?)');
                $statement->execute([$version, hash('sha256', $sql)]);
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }
}
