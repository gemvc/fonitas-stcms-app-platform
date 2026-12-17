<?php
declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

/** Current central recorded status, not a local entitlement or Stripe session health check. */
final readonly class CheckoutState
{
    public function __construct(public CheckoutReceipt $receipt, public string $status, public ?string $paidAt) {}
}
