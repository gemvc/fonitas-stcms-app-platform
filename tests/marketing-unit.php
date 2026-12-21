<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Marketing\{EmailRenderer, EmailTemplate, MarketingController};

$assert = static function (bool $cond, string $label): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
};

// 1. EmailTemplate validation
$base = [
    'slug' => 'hot-offer-2026',
    'name' => 'Summer Hot Offer',
    'category' => 'offer',
    'subject_en' => 'Save 30% on Pro',
    'subject_de' => '30% Rabatt auf Pro',
    'headline_en' => 'Limited-time offer',
    'headline_de' => 'Zeitlich begrenztes Angebot',
    'body_en' => "Upgrade today!\nOffer ends Sunday.",
    'body_de' => '',
    'cta_label_en' => 'Claim offer',
    'cta_label_de' => 'Angebot sichern',
    'cta_url' => 'https://studio.example.com/en/shop',
    'accent_color' => '#B45309',
];

$tpl = EmailTemplate::fromInput($base);
$assert($tpl !== null, 'Valid EmailTemplate accepted');
$assert($tpl->accentColor === '#b45309', 'Accent hex normalized lowercase');
$assert($tpl->forView('de')['subject'] === '30% Rabatt auf Pro', 'DE subject used');
$assert($tpl->forView('de')['body'] === "Upgrade today!\nOffer ends Sunday.", 'EN body fallback when DE empty');

$assert(EmailTemplate::fromInput(['slug' => '../evil'] + $base) === null, 'Traversal slug rejected');
$assert(EmailTemplate::fromInput(['category' => 'spam'] + $base) === null, 'Invalid category rejected');
$assert(EmailTemplate::fromInput(['accent_color' => 'red;background:url(x)'] + $base) === null, 'CSS injection in accent color rejected');
$assert(EmailTemplate::fromInput(['cta_url' => 'javascript:alert(1)'] + $base) === null, 'javascript: CTA URL rejected');
$assert(EmailTemplate::fromInput(['subject_en' => "Bad\r\nBcc: victim@example.com"] + $base) === null, 'Header injection in subject rejected');

// 2. Starter presets
$presets = EmailTemplate::starterPresets('https://studio.example.com');
$assert(count($presets) === 3, '3 starter presets provided');

// 3. EmailRenderer HTML escaping & unsubscribe link
$rendered = EmailRenderer::render(
    'Acme <Studio>',
    'Hello <script>alert(1)</script>',
    "Line 1\nLine 2",
    'Open Store',
    'https://studio.example.com/en/shop',
    '#14526b',
    'https://studio.example.com/en/unsubscribe?token=' . str_repeat('a', 64),
    'en',
);
$assert(!str_contains($rendered['html'], '<script>'), 'Script tag escaped in HTML email');
$assert(str_contains($rendered['html'], 'Acme &lt;Studio&gt;'), 'Brand name escaped');
$assert(str_contains($rendered['html'], 'https://studio.example.com/en/shop'), 'CTA URL included');
$assert(str_contains($rendered['html'], 'unsubscribe?token='), 'Unsubscribe link included in HTML');
$assert(str_contains($rendered['text'], 'unsubscribe?token='), 'Unsubscribe link included in plain text');

// 4. Routing & POST allowlist
$assert(MarketingController::route('/en/admin/marketing') === ['en', 'admin_manage'], 'EN admin marketing route');
$assert(MarketingController::route('/de/admin/marketing/seed') === ['de', 'admin_seed'], 'DE seed route');
$assert(MarketingController::route('/en/admin/marketing/template/delete') === ['en', 'admin_template_delete'], 'Delete template route');
$assert(MarketingController::route('/de/admin/marketing/campaign/send') === ['de', 'admin_campaign_send'], 'Send campaign route');
$assert(MarketingController::route('/en/unsubscribe') === ['en', 'unsubscribe'], 'EN unsubscribe route');
$assert(MarketingController::route('/de/unsubscribe') === ['de', 'unsubscribe'], 'DE unsubscribe route');
$assert(MarketingController::allowsPost('/en/admin/marketing') === true, 'POST allowed on admin/marketing');
$assert(MarketingController::allowsPost('/de/unsubscribe') === true, 'POST allowed on unsubscribe');
$assert(MarketingController::route('/fr/unsubscribe') === null, 'Unsupported language rejected');

echo "Marketing email designer & campaign unit tests passed.\n";
