<?php

declare(strict_types=1);

namespace Fonitas\WebLicense;

final readonly class VerificationResult
{
    public function __construct(
        public Decision $decision,
        public ?Claims $claims = null,
    ) {
    }

    public function isAllowed(): bool
    {
        return $this->decision->isAllowed() && $this->claims !== null;
    }
}
