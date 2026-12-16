<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

final class Credentials
{
    // A fixed dummy hash equalizes the expensive password check for absent/pending accounts.
    private const DUMMY = '$argon2id$v=19$m=65536,t=4,p=1$bGIwWUNDZUZaMEhvRE5OUA$wxhC65SwpRGTrRuwegU59vljYCMR7dnhJh3nhKZ0m40';

    public static function email(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 254) {
            return null;
        }
        $email = strtolower(trim($value));
        return preg_match('/^[\x21-\x7e]+$/D', $email) === 1 && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? $email : null;
    }

    public static function validPassword(#[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 128 && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') >= 12 && !str_contains($value, "\0");
    }

    public static function hash(#[\SensitiveParameter] string $password): string
    {
        if (!self::validPassword($password)) {
            throw new \InvalidArgumentException('Invalid password.');
        }
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function matches(#[\SensitiveParameter] mixed $password, ?Account $account): bool
    {
        if (!is_string($password) || strlen($password) > 128 || str_contains($password, "\0")) {
            return false;
        }
        $hash = $account?->passwordHash ?? self::DUMMY;
        $matches = password_verify($password, $hash);
        return $matches && $account !== null && $account->verified && $account->passwordHash !== null;
    }

    public static function token(#[\SensitiveParameter] mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1 ? $value : null;
    }
}
