<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

enum Role: string
{
    case Customer = 'customer';
    case Owner = 'owner';
}
