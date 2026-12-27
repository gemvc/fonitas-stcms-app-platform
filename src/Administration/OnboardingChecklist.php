<?php

declare(strict_types=1);

namespace Fonitas\Platform\Administration;

use PDO;
use Throwable;

/**
 * Evaluates post-install quick-start readiness for the Owner Dashboard.
 * Purely inspects existing local tables, bindings, and SMTP configuration.
 */
final class OnboardingChecklist
{
    private const DEFAULT_BRAND = 'Fonitas App Platform';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{
     *   completed: int,
     *   total: int,
     *   percent: int,
     *   all_done: bool,
     *   steps: list<array{key: string, done: bool, href: string, secondary_href: ?string}>
     * }
     */
    public function forOwner(SiteSettings $settings, int $boundAppCount, string $lang): array
    {
        $brandCustomized = $settings->brandName !== self::DEFAULT_BRAND
            || $settings->logoEtag !== null
            || ($settings->supportEmail !== null && $settings->supportEmail !== '');

        $smtpConfigured = self::envNonEmpty('MAIL_HOST') && self::envNonEmpty('MAIL_FROM_ADDRESS');
        $contentCount = $this->publishedContentCount();

        return self::evaluate($brandCustomized, $boundAppCount, $smtpConfigured, $contentCount, $lang);
    }

    /**
     * Pure evaluator (used by both runtime and unit tests).
     *
     * @return array{
     *   completed: int,
     *   total: int,
     *   percent: int,
     *   all_done: bool,
     *   steps: list<array{key: string, done: bool, href: string, secondary_href: ?string}>
     * }
     */
    public static function evaluate(
        bool $brandCustomized,
        int $boundAppCount,
        bool $smtpConfigured,
        int $publishedContentCount,
        string $lang,
    ): array {
        $safeLang = $lang === 'de' ? 'de' : 'en';
        $prefix = '/' . $safeLang;

        $step1 = $brandCustomized;
        $step2 = $boundAppCount > 0;
        $step3 = $smtpConfigured;
        $step4 = $publishedContentCount > 0;
        $step5 = $step1 && $step2 && $step3 && $step4;

        $steps = [
            [
                'key' => 'branding',
                'done' => $step1,
                'href' => $prefix . '/admin/settings',
                'secondary_href' => $prefix . '/account/owner/appearance',
            ],
            [
                'key' => 'applications',
                'done' => $step2,
                'href' => $prefix . '/admin/applications',
                'secondary_href' => null,
            ],
            [
                'key' => 'mail',
                'done' => $step3,
                'href' => $prefix . '/admin/settings',
                'secondary_href' => null,
            ],
            [
                'key' => 'content',
                'done' => $step4,
                'href' => $prefix . '/admin/gallery',
                'secondary_href' => $prefix . '/admin/pages',
            ],
            [
                'key' => 'launch',
                'done' => $step5,
                'href' => $prefix . '/shop',
                'secondary_href' => $prefix . '/',
            ],
        ];

        $completed = 0;
        foreach ($steps as $step) {
            if ($step['done']) {
                $completed++;
            }
        }
        $total = count($steps);

        return [
            'completed' => $completed,
            'total' => $total,
            'percent' => (int) round(($completed / $total) * 100),
            'all_done' => $completed === $total,
            'steps' => $steps,
        ];
    }

    private function publishedContentCount(): int
    {
        $total = 0;
        foreach ([
            'SELECT COUNT(*) FROM app_showcases WHERE is_published = 1',
            'SELECT COUNT(*) FROM gallery_items WHERE is_published = 1',
            'SELECT COUNT(*) FROM help_articles WHERE is_published = 1',
            'SELECT COUNT(*) FROM cms_pages WHERE is_published = 1',
        ] as $sql) {
            try {
                $total += (int) $this->pdo->query($sql)->fetchColumn();
            } catch (Throwable) {
                // Table may not exist in older schemas; fail safe to 0.
            }
        }
        return $total;
    }

    private static function envNonEmpty(string $key): bool
    {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($val) && trim($val) !== '';
    }
}
