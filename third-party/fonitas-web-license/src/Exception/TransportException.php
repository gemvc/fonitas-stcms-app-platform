<?php

declare(strict_types=1);

namespace Fonitas\WebLicense\Exception;

final class TransportException extends LicenseException
{
    public function __construct(
        string $message,
        public readonly bool $transient = false,
        public readonly int $statusCode = 0,
    ) {
        parent::__construct($message, $statusCode);
    }
}
