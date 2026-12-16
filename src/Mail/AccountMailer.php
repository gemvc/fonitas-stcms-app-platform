<?php

declare(strict_types=1);

namespace Fonitas\Platform\Mail;

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;

final class AccountMailer
{
    public function __construct(private readonly MailConfiguration $config)
    {
    }

    public function send(string $email, string $language, string $purpose, #[\SensitiveParameter] string $token): void
    {
        $verify = $purpose === 'verify';
        $german = $language === 'de';
        $action = $verify ? 'verify' : 'reset';
        $link = $this->config->origin . '/' . rawurlencode($language) . '/auth/' . $action . '?token=' . rawurlencode($token);
        $subject = $german
            ? ($verify ? 'E-Mail-Adresse bestätigen' : 'Passwort zurücksetzen')
            : ($verify ? 'Verify your email address' : 'Reset your password');
        $intro = $german
            ? ($verify ? 'Bestätigen Sie Ihre Adresse und legen Sie Ihr Passwort fest.' : 'Legen Sie ein neues Passwort fest.')
            : ($verify ? 'Confirm your address and choose your password.' : 'Choose a new password.');
        $footer = $german
            ? 'Wenn Sie dies nicht angefordert haben, ignorieren Sie diese E-Mail.'
            : 'If you did not request this, ignore this email.';
        $transport = Transport::fromDsn($this->config->dsn);
        if (!$transport instanceof SmtpTransport) {
            throw new \RuntimeException('Expected SMTP transport.');
        }
        $transport->getStream()->setTimeout(8);
        (new Mailer($transport))->send((new Email())
            ->from($this->config->from)
            ->to($email)
            ->subject($subject)
            ->text($intro . "\n\n" . $link . "\n\n" . $footer));
    }
}
