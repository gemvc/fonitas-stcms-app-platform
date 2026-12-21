<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

/**
 * Result of POST /auth/login against the central Fonitas API:
 * either an active CentralSession or an MFA challenge requiring a 6-digit TOTP code.
 */
final readonly class CentralLoginResult
{
    private function __construct(
        public bool $mfaRequired,
        public ?CentralSession $session,
        #[\SensitiveParameter] public ?string $challengeToken,
        public ?string $email,
    ) {
    }

    public static function authenticated(CentralSession $session): self
    {
        return new self(false, $session, null, $session->email);
    }

    public static function mfaChallenge(string $email, #[\SensitiveParameter] string $challengeToken): self
    {
        return new self(true, null, $challengeToken, $email);
    }
}
