<?php

declare(strict_types=1);

namespace Fonitas\WebLicense\Exception;

use Fonitas\WebLicense\Decision;

final class LicenseDeniedException extends LicenseException
{
    public function __construct(
        string $message = 'License is not valid for this site.',
        public readonly ?Decision $decision = null,
    ) {
        parent::__construct($message);
    }
}
