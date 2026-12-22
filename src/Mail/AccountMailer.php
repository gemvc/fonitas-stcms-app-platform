<?php

declare(strict_types=1);

namespace Fonitas\Platform\Mail;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final class AccountMailer
{
    public function __construct(
        private readonly MailConfiguration $config,
        private ?MailerInterface $mailer = null,
    ) {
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
        $this->mailer ??= SmtpMailerFactory::create($this->config);
        $this->mailer->send((new Email())
            ->from($this->config->from)
            ->to($email)
            ->subject($subject)
            ->text($intro . "\n\n" . $link . "\n\n" . $footer));
    }
}
