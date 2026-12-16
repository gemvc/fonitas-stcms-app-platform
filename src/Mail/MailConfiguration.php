<?php

declare(strict_types=1);

namespace Fonitas\Platform\Mail;

use Fonitas\Platform\Configuration\Environment;
use RuntimeException;

final readonly class MailConfiguration
{
    private function __construct(
        public string $origin,
        public string $from,
        #[\SensitiveParameter] public string $dsn,
    ) {
    }

    public static function load(): self
    {
        $origin = rtrim(Environment::value('APP_PUBLIC_URL'), '/');
        $dsn = Environment::value('MAILER_DSN');
        $from = Environment::value('MAIL_FROM');
        $parts = parse_url($origin);
        $smtp = parse_url($dsn);
        $dev = Environment::value('FONITAS_ENV', 'production') === 'development';
        if (!filter_var($origin, FILTER_VALIDATE_URL) || !is_array($parts)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== ''
            || (($parts['scheme'] ?? '') !== 'https'
                && !($dev && ($parts['scheme'] ?? '') === 'http' && in_array($parts['host'] ?? '', ['localhost','127.0.0.1'], true)))) {
            throw new RuntimeException('Invalid APP_PUBLIC_URL.');
        }
        // Production uses implicit TLS SMTP with peer verification (no DSN options
        // that could disable verification). Plain SMTP only to the local dev sink.
        if (!is_array($smtp) || empty($smtp['host']) || isset($smtp['query']) || isset($smtp['fragment'])
            || ($smtp['path'] ?? '') !== ''
            || (($smtp['scheme'] ?? '') !== 'smtps'
                && !($dev && ($smtp['scheme'] ?? '') === 'smtp' && in_array($smtp['host'], ['mailpit','localhost','127.0.0.1'], true)))
            || !filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from)) {
            throw new RuntimeException('Invalid SMTP configuration.');
        }
        return new self($origin, $from, $dsn);
    }
}
