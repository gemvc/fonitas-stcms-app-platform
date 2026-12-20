<?php

declare(strict_types=1);

namespace Fonitas\Platform\Contact;

use Fonitas\Platform\Mail\MailConfiguration;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;

/** Sends plain-text SMTP notifications for new public contact form inquiries. */
final class ContactMailer
{
    public function __construct(private readonly MailConfiguration $config)
    {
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

        $transport = Transport::fromDsn($this->config->dsn);
        if (!$transport instanceof SmtpTransport) {
            throw new \RuntimeException('Expected SMTP transport.');
        }
        $transport->getStream()->setTimeout(8);
        (new Mailer($transport))->send((new Email())
            ->from($this->config->from)
            ->replyTo($message->senderEmail)
            ->to($recipientEmail)
            ->subject($subject)
            ->text($body));
    }
}
