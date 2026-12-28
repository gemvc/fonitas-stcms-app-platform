<?php

declare(strict_types=1);

namespace Fonitas\Platform\Marketing;

/**
 * Renders safe, responsive HTML and plain-text marketing emails with brand header, CTA button, and unsubscribe link.
 * All dynamic values are strictly escaped to prevent HTML/CSS injection.
 */
final class EmailRenderer
{
    /** @return array{html: string, text: string} */
    public static function render(
        string $brandName,
        string $headline,
        string $body,
        string $ctaLabel,
        ?string $ctaUrl,
        string $accentColor,
        string $unsubscribeUrl,
        string $lang = 'en',
    ): array {
        $safeAccent = preg_match('/^#[0-9a-fA-F]{6}$/D', $accentColor) === 1 ? strtolower($accentColor) : '#14526b';
        $de = $lang === 'de';
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $brandEsc = $e($brandName);
        $headEsc = $e($headline);
        $bodyHtml = nl2br($e($body), false);
        $unsubEsc = $e($unsubscribeUrl);
        $unsubLabel = $de ? 'Von Marketing-E-Mails abmelden' : 'Unsubscribe from marketing emails';
        $footerNote = $de
            ? 'Sie erhalten diese Nachricht als registrierter Kunde von ' . $brandEsc . '.'
            : 'You are receiving this email as a registered customer of ' . $brandEsc . '.';

        $ctaHtml = '';
        $ctaText = '';
        if ($ctaLabel !== '' && $ctaUrl !== null && EmailTemplate::validUrl($ctaUrl) !== null) {
            $ctaUrlEsc = $e($ctaUrl);
            $ctaLabelEsc = $e($ctaLabel);
            $ctaHtml = '<p style="margin:24px 0 0;"><a href="' . $ctaUrlEsc . '" style="display:inline-block;padding:12px 22px;background:' . $safeAccent . ';color:#ffffff;text-decoration:none;border-radius:6px;font-weight:700;">' . $ctaLabelEsc . '</a></p>';
            $ctaText = "\n\n{$ctaLabel}: {$ctaUrl}";
        }

        $layout = \Fonitas\Platform\Configuration\SitePaths::booted()
            ? \Fonitas\Platform\Configuration\SitePaths::resolve('email-templates/layout.html')
            : (is_file(dirname(__DIR__, 2) . '/email-templates/layout.html') ? dirname(__DIR__, 2) . '/email-templates/layout.html' : null);
        if (is_string($layout)) {
            $wrapper = (string) file_get_contents($layout);
            $html = strtr($wrapper, [
                '{{ lang }}' => $de ? 'de' : 'en',
                '{{ brand_name }}' => $brandEsc,
                '{{ headline }}' => $headEsc,
                '{{ body }}' => $bodyHtml,
                '{{ accent_color }}' => $safeAccent,
                '{{ cta }}' => $ctaHtml,
                '{{ footer }}' => $footerNote . ' <a href="' . $unsubEsc . '">' . $unsubLabel . '</a>',
            ]);
            $text = "{$brandName}\n"
                . str_repeat('=', min(60, mb_strlen($brandName, 'UTF-8'))) . "\n\n"
                . "{$headline}\n\n"
                . "{$body}"
                . $ctaText
                . "\n\n---\n{$unsubLabel}: {$unsubscribeUrl}\n";
            return ['html' => $html, 'text' => $text];
        }

        $html = '<!doctype html><html lang="' . ($de ? 'de' : 'en') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:24px;background:#f4f6f8;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1e293b;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">'
            . '<tr><td style="padding:20px 28px;background:' . $safeAccent . ';color:#ffffff;font-size:18px;font-weight:700;">' . $brandEsc . '</td></tr>'
            . '<tr><td style="padding:28px;">'
            . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:#0f172a;">' . $headEsc . '</h1>'
            . '<div style="font-size:15px;line-height:1.6;color:#334155;">' . $bodyHtml . '</div>'
            . $ctaHtml
            . '</td></tr>'
            . '<tr><td style="padding:16px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;">'
            . '<p style="margin:0 0 6px;">' . $footerNote . '</p>'
            . '<p style="margin:0;"><a href="' . $unsubEsc . '" style="color:#475569;">' . $unsubLabel . '</a></p>'
            . '</td></tr></table></body></html>';

        $text = "{$brandName}\n"
            . str_repeat('=', min(60, mb_strlen($brandName, 'UTF-8'))) . "\n\n"
            . "{$headline}\n\n"
            . "{$body}"
            . $ctaText
            . "\n\n---\n{$unsubLabel}: {$unsubscribeUrl}\n";

        return ['html' => $html, 'text' => $text];
    }
}
