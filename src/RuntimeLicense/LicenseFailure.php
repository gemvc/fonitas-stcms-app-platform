<?php
declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

final class LicenseFailure extends \RuntimeException
{
    /** A transient failure never supplies new authority. */
    public function __construct(public readonly bool $transient = false)
    {
        parent::__construct($transient ? 'License service temporarily unavailable.' : 'License authority rejected or invalid.');
    }
}
