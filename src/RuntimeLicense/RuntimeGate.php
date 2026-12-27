<?php
declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Configuration\SiteOrigin;
use Fonitas\Platform\FonitasIntegration\Identifiers;
use Fonitas\Platform\FonitasIntegration\RemoteConfig;
use Throwable;

final class RuntimeGate
{
    public static function fixture(): bool
    {
        // Existing isolated localhost Docker smoke fixture only; HTTPS production never bypasses licensing.
        return Environment::value('FONITAS_ENV', 'production') === 'development'
            && Environment::value('FONITAS_SELFHOSTED_FIXTURE') === 'true'
            && str_starts_with(SiteOrigin::load(), 'http://');
    }

    public static function manager(string $root): RuntimeLicense
    {
        if (!extension_loaded('sodium')) {
            throw new LicenseFailure();
        }
        $config = RemoteConfig::load();
        $rawDir = Environment::value('FONITAS_RUNTIME_LICENSE_DIR', 'var/runtime-license');
        $directory = Environment::resolvePath($root, $rawDir !== '' ? $rawDir : 'var/runtime-license');
        $installationId = Environment::value('FONITAS_INSTALLATION_ID', '');
        $protocol = Environment::value('FONITAS_LICENSE_PROTOCOL', $installationId !== '' ? RuntimeLicense::PROTOCOL_WEB_V1 : RuntimeLicense::PROTOCOL_LEGACY);

        if ($protocol === RuntimeLicense::PROTOCOL_WEB_V1) {
            $webIssuer = Environment::value('FONITAS_WEB_ISSUER', '');
            $authority = new WebLicenseAuthority($config, $installationId, $webIssuer !== '' ? $webIssuer : null);
            return new RuntimeLicense(
                new StateStore($root, $directory),
                $authority,
                $authority->issuer(),
                $config->origin,
                static fn (): int => time(),
                RuntimeLicense::PROTOCOL_WEB_V1,
                $installationId,
            );
        }
        if ($protocol !== RuntimeLicense::PROTOCOL_LEGACY) {
            throw new LicenseFailure();
        }
        $authority = new CentralAuthority($config);
        return new RuntimeLicense(new StateStore($root, $directory), $authority, $authority->issuer(), $config->origin, static fn (): int => time());
    }

    public static function assertHttpOrigin(): void
    {
        $origin = SiteOrigin::load();
        $expected = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);
        if ($port !== null) {
            $expected .= ':' . $port;
        }
        // Never derive the certificate origin from a browser header.
        if (strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')) !== $expected) {
            throw new LicenseFailure();
        }
    }

    public static function assertAllowed(string $root): void
    {
        if (!self::fixture() && !self::manager($root)->check(time())) {
            throw new LicenseFailure();
        }
    }

    /**
     * Non-secret panel license status for the staff overview.
     *
     * @return array{mode: string, days_remaining: ?int, valid_until: ?int, active: bool, renews_on: ?string}
     */
    public static function panelStatus(string $root, ?int $now = null): array
    {
        $ts = $now ?? time();
        try {
            $claims = self::manager($root)->snapshot($ts);
        } catch (Throwable) {
            $claims = null;
        }
        if ($claims === null || !is_int($claims['valid_until'] ?? null)) {
            if (self::fixture()) {
                return [
                    'mode' => 'fixture',
                    'days_remaining' => null,
                    'valid_until' => null,
                    'active' => true,
                    'renews_on' => null,
                ];
            }
            return [
                'mode' => 'unavailable',
                'days_remaining' => null,
                'valid_until' => null,
                'active' => false,
                'renews_on' => null,
            ];
        }

        $validUntil = $claims['valid_until'];
        $remaining = $validUntil > $ts ? (int) ceil(($validUntil - $ts) / 86400) : 0;

        return [
            'mode' => 'licensed',
            'days_remaining' => $remaining,
            'valid_until' => $validUntil,
            'active' => $validUntil > $ts,
            'renews_on' => gmdate('Y-m-d', $validUntil),
        ];
    }

    /** Organization that owns this licensed installation, or null when no certificate is readable. */
    public static function installationOrganizationId(string $root, ?int $now = null): ?string
    {
        try {
            $claims = self::manager($root)->snapshot($now ?? time());
        } catch (Throwable) {
            return null;
        }
        $organizationId = $claims['organization_id'] ?? null;
        return Identifiers::uuid($organizationId) ? $organizationId : null;
    }
}
