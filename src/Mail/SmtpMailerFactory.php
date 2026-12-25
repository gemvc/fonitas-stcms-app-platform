<?php

declare(strict_types=1);

namespace Fonitas\Platform\Mail;

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

/**
 * Builds a configured Symfony SMTP Mailer so a worker batch reuses one
 * persistent SMTP transport instead of opening a fresh TCP/TLS/AUTH handshake
 * for every queued message.
 */
final class SmtpMailerFactory
{
    public const STREAM_TIMEOUT_SECONDS = 8;

    public static function create(MailConfiguration $config): MailerInterface
    {
        if ($config->dsn === 'null://null') {
            return new Mailer(new NullTransport());
        }
        $transport = Transport::fromDsn($config->dsn);
        if (!$transport instanceof SmtpTransport) {
            throw new \RuntimeException('Expected SMTP transport.');
        }
        $transport->getStream()->setTimeout(self::STREAM_TIMEOUT_SECONDS);
        return new Mailer($transport);
    }
}
