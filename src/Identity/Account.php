<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

final readonly class Account
{
    /** @param list<string>|null $panelRoles */
    public function __construct(
        public int $id,
        public string $email,
        #[\SensitiveParameter] public ?string $passwordHash,
        public bool $verified,
        public Role $role,
        public int $authVersion,
        public ?array $panelRoles = null,
        public ?string $supportScope = null,
        public ?int $panelExpiresAt = null,
    ) {
    }

    /** Only the explicitly selected non-secret fields are provided to templates. */
    public function forView(): array
    {
        $view = ['email' => $this->email, 'role' => $this->role->value];
        if ($this->panelRoles !== null) {
            $view['roles'] = $this->panelRoles;
        }
        if ($this->supportScope !== null) {
            $view['support_scope'] = $this->supportScope;
        }
        if ($this->panelExpiresAt !== null) {
            $view['expires_at'] = gmdate('Y-m-d H:i', $this->panelExpiresAt) . ' UTC';
            $view['expires_at_unix'] = $this->panelExpiresAt;
        }
        return $view;
    }
}
