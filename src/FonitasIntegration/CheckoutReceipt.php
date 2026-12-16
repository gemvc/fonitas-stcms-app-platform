<?php
declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

final readonly class CheckoutReceipt
{
    public function __construct(public string $id, public string $provider, public ?string $url) {}
}
