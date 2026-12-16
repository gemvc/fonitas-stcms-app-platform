<?php

declare(strict_types=1);

namespace Fonitas\Platform\Configuration;

use RuntimeException;

final class SiteOrigin
{
    /** A canonical origin is deployment configuration, never the incoming Host. */
    public static function load(): string
    {
        $origin = rtrim(Environment::value('APP_PUBLIC_URL'), '/');
        $parts = parse_url($origin);
        $dev = Environment::value('FONITAS_ENV', 'production') === 'development';
        if (!filter_var($origin, FILTER_VALIDATE_URL) || !is_array($parts)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== ''
            || (($parts['scheme'] ?? '') !== 'https'
                && !($dev && ($parts['scheme'] ?? '') === 'http' && in_array($parts['host'] ?? '', ['localhost','127.0.0.1'], true)))) {
            throw new RuntimeException('Invalid APP_PUBLIC_URL.');
        }
        // Match the exact scheme/host/port representation used by the central Origin policy.
        $scheme = $parts['scheme'];
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid APP_PUBLIC_URL port.');
        }
        $canonical = $scheme . '://' . strtolower($parts['host'])
            . ($port === ($scheme === 'https' ? 443 : 80) ? '' : ':' . $port);
        if ($origin !== $canonical) {
            throw new RuntimeException('APP_PUBLIC_URL must use canonical origin format.');
        }
        return $canonical;
    }
}
