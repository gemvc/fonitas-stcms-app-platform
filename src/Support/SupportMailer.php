<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

use Fonitas\Platform\Mail\MailConfiguration;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;

/** Sends bilingual plain-text SMTP notifications for support ticket activity. */
final class SupportMailer
{
    public function __construct(private readonly MailConfiguration $config)
    {
    }

    public function send(Ticket $ticket, string $recipientEmail, string $language, string $eventType, string $brandName): void
    {
        $de = $language === 'de';
        $isCustomerNotice = $eventType === 'owner_replied';
        $path = $isCustomerNotice
            ? '/' . rawurlencode($language) . '/account/tickets/' . $ticket->id
            : '/' . rawurlencode($language) . '/admin/tickets/' . $ticket->id;
        $link = $this->config->origin . $path;

        if ($eventType === 'owner_replied') {
            $subject = $de
                ? "[{$brandName}] Antwort auf Ihr Ticket #{$ticket->id}: {$ticket->subject}"
                : "[{$brandName}] Reply to your ticket #{$ticket->id}: {$ticket->subject}";
            $intro = $de
                ? 'Das Support-Team hat auf Ihr Ticket geantwortet. Öffnen Sie Ihr Konto, um die Nachricht zu lesen und zu antworten:'
                : 'The support team replied to your ticket. Open your account to read the reply and respond:';
        } elseif ($eventType === 'customer_replied') {
            $subject = $de
                ? "[{$brandName}] Neue Kundenantwort zu Ticket #{$ticket->id}: {$ticket->subject}"
                : "[{$brandName}] New customer reply on ticket #{$ticket->id}: {$ticket->subject}";
            $intro = $de
                ? "Der Kunde ({$ticket->customerEmail}) hat auf Ticket #{$ticket->id} geantwortet:"
                : "Customer ({$ticket->customerEmail}) replied to ticket #{$ticket->id}:";
        } else {
            $subject = $de
                ? "[{$brandName}] Neues Support-Ticket #{$ticket->id}: {$ticket->subject}"
                : "[{$brandName}] New support ticket #{$ticket->id}: {$ticket->subject}";
            $intro = $de
                ? "Ein neues Support-Ticket wurde von {$ticket->customerEmail} erstellt (Priorität: {$ticket->priority}):"
                : "A new support ticket was opened by {$ticket->customerEmail} (priority: {$ticket->priority}):";
        }

        $transport = Transport::fromDsn($this->config->dsn);
        if (!$transport instanceof SmtpTransport) {
            throw new \RuntimeException('Expected SMTP transport.');
        }
        $transport->getStream()->setTimeout(8);
        (new Mailer($transport))->send((new Email())
            ->from($this->config->from)
            ->to($recipientEmail)
            ->subject($subject)
            ->text($intro . "\n\n" . $link . "\n"));
    }
}
