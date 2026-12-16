<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

final readonly class BoundApplication
{
    public function __construct(public string $id, public string $name, public string $status)
    {
    }
}
