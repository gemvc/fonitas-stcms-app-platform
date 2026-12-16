<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Configuration\SiteOrigin;

final readonly class RemoteConfig
{
    public const PRODUCTION_BASE = 'https://api.fonitas.com/api/v1';

    private function __construct(public string $base, public string $origin)
    {
    }

    public static function load(): self
    {
        $url = rtrim(Environment::value('API_BASE_URL', self::PRODUCTION_BASE), '/');
        $parts = parse_url($url);
        $dev = Environment::value('FONITAS_ENV', 'production') === 'development';
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https' || ($parts['path'] ?? '') !== '/api/v1'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (!$dev && $url !== self::PRODUCTION_BASE)) {
            throw new ContractError('Unsupported Fonitas API base configuration.');
        }
        return new self($url, SiteOrigin::load());
    }
}
