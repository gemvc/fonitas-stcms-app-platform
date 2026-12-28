<?php

declare(strict_types=1);

namespace Fonitas\Platform\Configuration;

use RuntimeException;
use Symfony\Component\Dotenv\Dotenv;

final class Environment
{
    /** Load trusted deployment configuration; the process environment takes precedence. */
    public static function load(string $root): void
    {
        // Mirror real process values before Dotenv runs, so .env cannot replace them.
        $stcmsKeys = ['APP_ENV', 'STCMS_AUTH_ENABLED', 'STCMS_SESSION_COOKIE_SECURE',
            'DEFAULT_LANGUAGE', 'API_BASE_URL', 'VITE_BASE_URL'];
        foreach ($stcmsKeys as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }

        if (!\Fonitas\Platform\Configuration\SitePaths::booted()) {
            \Fonitas\Platform\Configuration\SitePaths::boot($root);
        }

        if (is_file($root . '/.env')) {
            (new Dotenv())->loadEnv($root . '/.env');
        }

        // Do not enable STCMS's upstream login bridge or development error pages.
        $isLocalDevHttp = self::value('FONITAS_ENV', 'production') === 'development'
            && preg_match('#\Ahttp://(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z#', rtrim(self::value('APP_PUBLIC_URL', ''), '/')) === 1;
        $expectedCookieSecure = $isLocalDevHttp ? self::value('STCMS_SESSION_COOKIE_SECURE', 'false') : 'true';
        if (!in_array($expectedCookieSecure, ['true', 'false'], true)) {
            throw new RuntimeException('Unsupported scaffold configuration.');
        }
        foreach (['APP_ENV' => 'production', 'STCMS_AUTH_ENABLED' => 'false',
            'STCMS_SESSION_COOKIE_SECURE' => $expectedCookieSecure] as $name => $expected) {
            if (self::value($name, $expected) !== $expected) {
                throw new RuntimeException('Unsupported scaffold configuration.');
            }
            $_ENV[$name] = $_SERVER[$name] = $expected;
        }

        $url = self::value('API_BASE_URL', 'https://api.fonitas.com/api/v1');
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user'])
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('API_BASE_URL must be a trusted HTTPS base URL.');
        }
        $_ENV['API_BASE_URL'] = $_SERVER['API_BASE_URL'] = $url;
        $default = self::value('DEFAULT_LANGUAGE', 'en');
        if (!preg_match('/^[a-z]{2}(?:-[a-zA-Z]{2})?$/D', $default)
            || \Fonitas\Platform\Configuration\SitePaths::resolve('pages/' . $default . '/index.twig') === null) {
            throw new RuntimeException('Invalid default language.');
        }
        $_ENV['DEFAULT_LANGUAGE'] = $_SERVER['DEFAULT_LANGUAGE'] = $default;

        // STCMS Bootstrap loads .env again. Preserve the already validated
        // server configuration rather than letting Dotenv mark it overridable.
        $loadedKeys = explode(',', (string) ($_ENV['SYMFONY_DOTENV_VARS'] ?? ''));
        $_ENV['SYMFONY_DOTENV_VARS'] = $_SERVER['SYMFONY_DOTENV_VARS'] =
            implode(',', array_diff($loadedKeys, $stcmsKeys));
    }

    public static function value(string $name, string $default = ''): string
    {
        $value = getenv($name);
        return $value !== false ? $value : (string) ($_ENV[$name] ?? $_SERVER[$name] ?? $default);
    }

    /**
     * Resolve a relative path against the project root while preserving absolute
     * Unix (/...) or Windows (C:\...) paths. Rejects null bytes and traversal.
     */
    public static function resolvePath(string $root, string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1) {
            throw new RuntimeException('Invalid path.');
        }
        $normalized = str_replace('\\', '/', $trimmed);
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                throw new RuntimeException('Path traversal is not permitted.');
            }
        }
        if (str_starts_with($normalized, '/') || preg_match('/\A[A-Za-z]:\//', $normalized) === 1) {
            return $trimmed;
        }
        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ltrim($normalized, './');
    }
}
