<?php

declare(strict_types=1);

namespace Fonitas\Platform\Marketing;

use Fonitas\Platform\Mail\MailConfiguration;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;

/** Delivers branded HTML + plain-text marketing campaign emails over local SMTP with List-Unsubscribe header. */
final class MarketingMailer
{
    public function __construct(private readonly MailConfiguration $config)
    {
    }

    /** @param array<string, mixed> $campaign */
    public function send(array $campaign, string $recipientEmail, string $unsubscribeToken, string $brandName): void
    {
        $lang = (($campaign['language'] ?? 'en') === 'de') ? 'de' : 'en';
        $unsubscribeUrl = rtrim($this->config->origin, '/') . '/' . $lang . '/unsubscribe?token=' . rawurlencode($unsubscribeToken);

        $rendered = EmailRenderer::render(
            $brandName,
            (string) $campaign['headline'],
            (string) $campaign['body'],
            (string) ($campaign['cta_label'] ?? ''),
            is_string($campaign['cta_url'] ?? null) && $campaign['cta_url'] !== '' ? $campaign['cta_url'] : null,
            (string) ($campaign['accent_color'] ?? '#14526b'),
            $unsubscribeUrl,
            $lang,
        );

        $transport = Transport::fromDsn($this->config->dsn);
        if (!$transport instanceof SmtpTransport) {
            throw new \RuntimeException('Expected SMTP transport.');
        }
        $transport->getStream()->setTimeout(8);

        $email = (new Email())
            ->from($this->config->from)
            ->to($recipientEmail)
            ->subject((string) $campaign['subject'])
            ->text($rendered['text'])
            ->html($rendered['html']);
        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $unsubscribeUrl . '>');

        (new Mailer($transport))->send($email);
    }
}
