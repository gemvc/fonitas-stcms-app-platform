<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

final class Identifiers
{
    public static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $value) === 1;
    }

    public static function token(#[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match('/^fpi_[0-9a-f]{64}$/D', $value) === 1;
    }

    public static function key(#[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match('/^fpk_[0-9a-f]{64}$/D', $value) === 1;
    }
}
