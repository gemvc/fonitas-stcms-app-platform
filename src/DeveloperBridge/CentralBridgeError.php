<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use RuntimeException;

/**
 * Safe error boundary for central Fonitas Developer API calls.
 * Never embeds tokens, passwords, or raw upstream response bodies.
 */
final class CentralBridgeError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $statusCode = 0,
    ) {
        parent::__construct($message, $statusCode);
    }
}
