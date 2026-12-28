<?php

declare(strict_types=1);

namespace Fonitas\WebLicense;

/**
 * Supported Fonitas Web License v1 profiles.
 * Profiles are strictly isolated and never interchangeable.
 */
enum Profile: string
{
    case WebApplication = 'WEB_APPLICATION';
    case SelfhostedPlatform = 'SELFHOSTED_PLATFORM';

    public function audience(): string
    {
        return match ($this) {
            self::WebApplication => 'fonitas-web-license',
            self::SelfhostedPlatform => 'fonitas-web-platform',
        };
    }

    public function requiresApplicationId(): bool
    {
        return $this === self::WebApplication;
    }

    /** @return list<string> */
    public function extraIds(): array
    {
        return match ($this) {
            self::WebApplication => ['application_id'],
            self::SelfhostedPlatform => [],
        };
    }
}
