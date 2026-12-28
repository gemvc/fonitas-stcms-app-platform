<?php

declare(strict_types=1);

namespace Fonitas\WebLicense;

/**
 * Deterministic verification decisions matching fonitas-web-license v1.0.0 conformance vectors.
 */
enum Decision: string
{
    case Allow = 'allow';
    case Refresh = 'refresh';
    case Signature = 'signature';
    case Header = 'header';
    case Profile = 'profile';
    case Scope = 'scope';
    case Rollback = 'rollback';
    case Rights = 'rights';
    case Window = 'window';
    case Time = 'time';

    public function isAllowed(): bool
    {
        return $this === self::Allow || $this === self::Refresh;
    }
}
