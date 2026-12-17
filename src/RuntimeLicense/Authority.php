<?php
declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

interface Authority
{
    public function enroll(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $credential): string;
    public function refresh(#[\SensitiveParameter] string $credential): string;
    public function jwk(string $kid): array;
}
