<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

final readonly class Account
{
    public function __construct(
        public int $id,
        public string $email,
        #[\SensitiveParameter] public ?string $passwordHash,
        public bool $verified,
        public Role $role,
        public int $authVersion,
    ) {
    }

    /** Only the explicitly selected non-secret fields are provided to templates. */
    public function forView(): array
    {
        return ['email' => $this->email, 'role' => $this->role->value];
    }
}
