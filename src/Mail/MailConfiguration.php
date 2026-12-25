<?php

declare(strict_types=1);

namespace Fonitas\Platform\Mail;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Configuration\SiteOrigin;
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
        $origin = SiteOrigin::load();
        $dsn = Environment::value('MAILER_DSN');
        $from = Environment::value('MAIL_FROM');
        return self::fromSettings($origin, $from, $dsn, Environment::value('FONITAS_ENV', 'production') === 'development');
    }

    public static function fromSettings(string $origin, string $from, #[\SensitiveParameter] string $dsn, bool $dev = false): self
    {
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from)) {
            throw new RuntimeException('Invalid SMTP configuration.');
        }
        if ($dev && $dsn === 'null://null') {
            return new self($origin, $from, $dsn);
        }
        $smtp = parse_url($dsn);
        // Production uses implicit TLS SMTP with peer verification (no DSN options
        // that could disable verification). Plain SMTP only to the local dev sink.
        if (!is_array($smtp) || empty($smtp['host']) || isset($smtp['query']) || isset($smtp['fragment'])
            || ($smtp['path'] ?? '') !== ''
            || (($smtp['scheme'] ?? '') !== 'smtps'
                && !($dev && ($smtp['scheme'] ?? '') === 'smtp' && in_array($smtp['host'], ['mailpit','localhost','127.0.0.1'], true)))) {
            throw new RuntimeException('Invalid SMTP configuration.');
        }
        return new self($origin, $from, $dsn);
    }
}
