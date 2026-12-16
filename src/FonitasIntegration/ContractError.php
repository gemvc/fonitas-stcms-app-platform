<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

/** Fixed, non-sensitive failure messages; never propagate remote response bodies. */
final class ContractError extends \RuntimeException
{
}
