<?php

declare(strict_types=1);

namespace Fonitas\Platform\Administration;

use Fonitas\Platform\Cms\CmsPageRepository;
use Fonitas\Platform\Installation\MySqlConnection;
use PDO;
use Throwable;

/** Persists and reads the singleton owner branding configuration, brand logo, and footer CMS links. */
final class SiteSettingsRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function load(): SiteSettings
    {
        $stmt = $this->pdo->query(
            'SELECT brand_name, theme, support_email, logo_etag, hero_title_en, hero_subtitle_en,
                    hero_title_de, hero_subtitle_de, footer_text_en, footer_text_de
             FROM admin_site_settings WHERE id = 1'
        );
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($row)) {
            return SiteSettings::defaults();
        }
        $theme = in_array($row['theme'], SiteSettings::THEMES, true) ? $row['theme'] : SiteSettings::DEFAULT_THEME;
        return new SiteSettings(
            (string) $row['brand_name'],
            $theme,
            is_string($row['support_email']) && $row['support_email'] !== '' ? $row['support_email'] : null,
            (string) $row['hero_title_en'],
            (string) $row['hero_subtitle_en'],
            (string) $row['hero_title_de'],
            (string) $row['hero_subtitle_de'],
            (string) $row['footer_text_en'],
            (string) $row['footer_text_de'],
            is_string($row['logo_etag']) && $row['logo_etag'] !== '' ? $row['logo_etag'] : null,
        );
    }

    /**
     * Lightweight brand logo metadata lookup (0 bytes of logo_data BLOB) for conditional 304 checks.
     *
     * @return array{mime: string, etag: string}|null
     */
    public function loadLogoMeta(): ?array
    {
        $stmt = $this->pdo->query('SELECT logo_mime, logo_etag FROM admin_site_settings WHERE id = 1');
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($row) || !is_string($row['logo_mime']) || !is_string($row['logo_etag']) || $row['logo_etag'] === '') {
            return null;
        }
        return [
            'mime' => $row['logo_mime'],
            'etag' => $row['logo_etag'],
        ];
    }

    /** @return array{mime: string, etag: string, data: string}|null */
    public function loadLogo(): ?array
    {
        $stmt = $this->pdo->query('SELECT logo_mime, logo_etag, logo_data FROM admin_site_settings WHERE id = 1');
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($row) || !is_string($row['logo_mime']) || !is_string($row['logo_etag']) || !is_string($row['logo_data'])) {
            return null;
        }
        return [
            'mime' => $row['logo_mime'],
            'etag' => $row['logo_etag'],
            'data' => $row['logo_data'],
        ];
    }

    /** @param array{mime: string, etag: string, data: string}|null $logo */
    public function save(SiteSettings $settings, int $ownerId, ?array $logo = null, bool $removeLogo = false): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO admin_site_settings
                (id, brand_name, theme, support_email, hero_title_en, hero_subtitle_en,
                 hero_title_de, hero_subtitle_de, footer_text_en, footer_text_de, updated_by)
             VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                brand_name = VALUES(brand_name),
                theme = VALUES(theme),
                support_email = VALUES(support_email),
                hero_title_en = VALUES(hero_title_en),
                hero_subtitle_en = VALUES(hero_subtitle_en),
                hero_title_de = VALUES(hero_title_de),
                hero_subtitle_de = VALUES(hero_subtitle_de),
                footer_text_en = VALUES(footer_text_en),
                footer_text_de = VALUES(footer_text_de),
                updated_by = VALUES(updated_by)'
        );
        $stmt->execute([
            $settings->brandName,
            $settings->theme,
            $settings->supportEmail,
            $settings->heroTitleEn,
            $settings->heroSubtitleEn,
            $settings->heroTitleDe,
            $settings->heroSubtitleDe,
            $settings->footerTextEn,
            $settings->footerTextDe,
            $ownerId,
        ]);

        if ($removeLogo) {
            $this->pdo->exec('UPDATE admin_site_settings SET logo_mime = NULL, logo_etag = NULL, logo_data = NULL WHERE id = 1');
        } elseif ($logo !== null) {
            $logoStmt = $this->pdo->prepare(
                'UPDATE admin_site_settings SET logo_mime = ?, logo_etag = ?, logo_data = ? WHERE id = 1'
            );
            $logoStmt->bindValue(1, $logo['mime']);
            $logoStmt->bindValue(2, $logo['etag']);
            $logoStmt->bindValue(3, $logo['data'], PDO::PARAM_LOB);
            $logoStmt->execute();
        }
    }

    /** Public rendering helper: falls back to starter defaults if schema is not yet initialized. */
    public static function loadForView(string $lang, ?PDO $pdo = null): array
    {
        try {
            $connection = $pdo ?? MySqlConnection::open();
            $view = (new self($connection))->load()->forView($lang);
            $view['footer_pages'] = (new CmsPageRepository($connection))->footerLinks($lang);
            return $view;
        } catch (Throwable) {
            return self::defaultsForView($lang);
        }
    }

    /** Return starter site settings without attempting a database connection. */
    public static function defaultsForView(string $lang): array
    {
        $view = SiteSettings::defaults()->forView($lang);
        $view['footer_pages'] = [];
        return $view;
    }
}
