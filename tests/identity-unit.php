<?php

declare(strict_types=1);

use Fonitas\Platform\Identity\Account;
use Fonitas\Platform\Identity\Credentials;
use Fonitas\Platform\Identity\Role;
use Fonitas\Platform\Mail\MailConfiguration;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $value, string $test): void
{
    if (!$value) {
        throw new RuntimeException('Identity check failed: ' . $test);
    }
}
check(Credentials::email('Ali@Example.com') === 'ali@example.com', 'normalized email');
check(Credentials::email(['x']) === null && Credentials::email("invalid\n@example.com") === null, 'invalid email');
check(!Credentials::validPassword('too short') && !Credentials::validPassword(str_repeat('x', 129)), 'password bounds');
check(!Credentials::validPassword(str_repeat('😀', 4)), 'minimum Unicode character count');
$password = 'a-valid-local-test-password';
$hash = Credentials::hash($password);
check(password_get_info($hash)['algoName'] === 'argon2id', 'argon2id');
$account = new Account(1, 'user@example.test', $hash, true, Role::Customer, 2);
check(Credentials::matches($password, $account) && !Credentials::matches('incorrect', $account), 'password verification');
check(!Credentials::matches($password, null), 'missing account');
check(Credentials::token(str_repeat('a', 64)) !== null && Credentials::token(str_repeat('z', 64)) === null, 'token shape');
putenv('FONITAS_ENV=production');
putenv('APP_PUBLIC_URL=https://app.example.test');
putenv('MAIL_FROM=account@app.example.test');
putenv('MAILER_DSN=smtps://u:p@smtp.example.test:465');
check(MailConfiguration::load()->origin === 'https://app.example.test', 'mail configuration');
foreach (['smtp://mailpit:1025', 'smtps://u:p@smtp.example.test:465?verify_peer=0'] as $badDsn) {
    putenv('MAILER_DSN=' . $badDsn);
    try {
        MailConfiguration::load();
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException('Insecure SMTP accepted.');
}
echo "Identity unit checks passed.\n";
