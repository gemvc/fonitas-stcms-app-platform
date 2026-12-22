<?php

declare(strict_types=1);

namespace Fonitas\Platform\Contact;

use Fonitas\Platform\Mail\MailConfiguration;
use Fonitas\Platform\Mail\SmtpMailerFactory;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/** Sends plain-text SMTP notifications for new public contact form inquiries. */
final class ContactMailer
{
    public function __construct(
        private readonly MailConfiguration $config,
        private ?MailerInterface $mailer = null,
    ) {
    }

    public function send(ContactMessage $message, string $recipientEmail, string $language, string $brandName): void
    {
        $de = $language === 'de';
        $link = $this->config->origin . '/' . rawurlencode($language) . '/admin/messages';
        $subject = $de
            ? "[{$brandName}] Kontaktanfrage #{$message->id}: {$message->subject}"
            : "[{$brandName}] Contact inquiry #{$message->id}: {$message->subject}";
        $body = ($de ? "Neue Nachricht über das Kontaktformular:\n\n" : "New message from the contact form:\n\n")
            . ($de ? 'Name: ' : 'Name: ') . $message->senderName . "\n"
            . ($de ? 'E-Mail: ' : 'Email: ') . $message->senderEmail . "\n"
            . ($de ? 'Betreff: ' : 'Subject: ') . $message->subject . "\n\n"
            . $message->message . "\n\n"
            . ($de ? 'Posteingang: ' : 'Admin inbox: ') . $link . "\n";

        $this->mailer ??= SmtpMailerFactory::create($this->config);
        $this->mailer->send((new Email())
            ->from($this->config->from)
            ->replyTo($message->senderEmail)
            ->to($recipientEmail)
            ->subject($subject)
            ->text($body));
    }
}
