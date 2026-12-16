<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

use Fonitas\Platform\Mail\AccountMailQueue;

final class IdentityService
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly AccountMailQueue $mail,
    ) {
    }

    public function requestEmail(string $email, string $language, string $purpose): void
    {
        // Queue the same request for every syntactically valid address. No account
        // lookup or SMTP interaction occurs during the browser request.
        $this->mail->enqueue($email, $language, $purpose);
    }

    public function authenticate(string $email, #[\SensitiveParameter] mixed $password): ?Account
    {
        $account = $this->accounts->byEmail($email);
        return Credentials::matches($password, $account) ? $account : null;
    }
}
