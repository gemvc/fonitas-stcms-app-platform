<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

final readonly class Binding
{
    public function __construct(
        public string $applicationId,
        public string $origin,
        public string $base,
        #[\SensitiveParameter] public string $token,
    ) {
        if (!Identifiers::uuid($applicationId) || !Identifiers::token($token)) {
            throw new ContractError('Invalid installation binding.');
        }
    }
}
