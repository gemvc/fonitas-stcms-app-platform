<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

/**
 * Readiness checklist for a local My Apps version before a Fonitas test request.
 * This build only evaluates the manifest; it does not submit QA.
 */
final class TestManifest
{
    public const TYPE_DESKTOP = 'desktop';
    public const TYPE_WEB = 'web';
    public const TYPE_STORE = 'store';

    private const DESKTOP = ['windows', 'macos', 'linux'];
    private const STORE = ['ios', 'android'];

    /**
     * @param list<string> $platforms
     * @return list<string>
     */
    public static function types(array $platforms): array
    {
        $normalized = [];
        foreach ($platforms as $platform) {
            $platform = strtolower(trim($platform));
            if ($platform !== '' && !in_array($platform, $normalized, true)) {
                $normalized[] = $platform;
            }
        }

        $types = [];
        foreach ($normalized as $platform) {
            if (in_array($platform, self::DESKTOP, true) && !in_array(self::TYPE_DESKTOP, $types, true)) {
                $types[] = self::TYPE_DESKTOP;
            }
        }
        if (in_array('web', $normalized, true)) {
            $types[] = self::TYPE_WEB;
        }
        foreach ($normalized as $platform) {
            if (in_array($platform, self::STORE, true) && !in_array(self::TYPE_STORE, $types, true)) {
                $types[] = self::TYPE_STORE;
            }
        }

        return $types;
    }

    /**
     * @param array<string, mixed>|null $centralApplication
     * @return array{
     *   types: list<string>,
     *   items: list<array{key: string, ok: bool, href: ?string}>,
     *   ready: bool,
     *   test_types: list<string>
     * }
     */
    public static function evaluate(
        ?AppShowcase $app,
        ?AppRelease $release,
        int $screenshotCount,
        bool $hasSsoSession,
        ?array $centralApplication,
        ?string $publicOrigin,
        string $lang,
    ): array {
        $lang = $lang === 'de' ? 'de' : 'en';
        $types = $app !== null ? self::types($app->platforms) : [];
        $appHref = $app !== null ? '/' . $lang . '/admin/apps/' . $app->id : '/' . $lang . '/admin/apps';
        $editHref = $app !== null ? '/' . $lang . '/admin/apps?edit=' . $app->id : '/' . $lang . '/admin/apps';
        $centralHref = $app?->applicationId !== null
            ? '/' . $lang . '/admin/fonitas/apps/' . $app->applicationId
            : '/' . $lang . '/admin/fonitas';

        $hasBuild = $release !== null && ($release->storageKey !== null || $release->downloadUrl !== null);
        $items = [
            self::item('app_selected', $app !== null, '/' . $lang . '/admin/apps'),
            self::item('version_selected', $release !== null, $appHref),
            self::item('installer_or_url', $hasBuild, $appHref),
            self::item('sha256', $release !== null && is_string($release->sha256) && preg_match('/^[0-9a-f]{64}$/D', $release->sha256) === 1, $appHref),
            self::item('application_id', $app !== null && $app->applicationId !== null, $editHref),
            self::item('platforms', $app !== null && $app->platforms !== [], $editHref),
            self::item('screenshot', $screenshotCount > 0, '/' . $lang . '/admin/gallery'),
            self::item('sso_session', $hasSsoSession, '/' . $lang . '/admin/fonitas'),
            self::item('central_application', $hasSsoSession && is_array($centralApplication), $hasSsoSession ? $centralHref : '/' . $lang . '/admin/fonitas'),
            self::item('data_practices', self::hasDataPractices($centralApplication), $hasSsoSession ? $centralHref : '/' . $lang . '/admin/fonitas'),
        ];

        if (in_array(self::TYPE_DESKTOP, $types, true)) {
            $items[] = self::item('hosted_installer', $release !== null && $release->storageKey !== null, $appHref);
            $items[] = self::item('install_guide', $app !== null && trim($app->installGuideEn) !== '', $editHref);
        }
        if (in_array(self::TYPE_WEB, $types, true)) {
            $items[] = self::item('web_platform', $app !== null && in_array('web', $app->platforms, true), $editHref);
            $items[] = self::item('public_origin', is_string($publicOrigin) && $publicOrigin !== '', '/' . $lang . '/admin/settings');
        }
        if (in_array(self::TYPE_STORE, $types, true)) {
            $items[] = self::item('store_build', $hasBuild, $appHref);
        }

        $ready = $items !== [];
        foreach ($items as $item) {
            if ($item['ok'] !== true) {
                $ready = false;
                break;
            }
        }

        $testTypes = [];
        if ($ready) {
            $testTypes[] = 'staff_qa';
            $testTypes[] = 'org_tester';
            if (in_array(self::TYPE_DESKTOP, $types, true) || in_array(self::TYPE_WEB, $types, true)) {
                $testTypes[] = 'license_self_check';
            }
        }

        return [
            'types' => $types,
            'items' => $items,
            'ready' => $ready,
            'test_types' => $testTypes,
        ];
    }

    /** @param array<string, mixed>|null $centralApplication */
    private static function hasDataPractices(?array $centralApplication): bool
    {
        if ($centralApplication === null) {
            return false;
        }
        if (isset($centralApplication['data_practices']) && is_array($centralApplication['data_practices'])) {
            return true;
        }

        return array_key_exists('collects_personal_data', $centralApplication)
            && array_key_exists('targets_children', $centralApplication)
            && array_key_exists('medical', $centralApplication)
            && array_key_exists('financial', $centralApplication);
    }

    /** @return array{key: string, ok: bool, href: ?string} */
    private static function item(string $key, bool $ok, ?string $href): array
    {
        return ['key' => $key, 'ok' => $ok, 'href' => $ok ? null : $href];
    }
}
