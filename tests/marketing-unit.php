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

// 5. Phase 05 (PERF-03): Shared MailerInterface reuse across all 4 mailers
$sentMessages = [];
$fakeMailer = new class ($sentMessages) implements \Symfony\Component\Mailer\MailerInterface {
    /** @param list<\Symfony\Component\Mime\RawMessage> $sent */
    public function __construct(public array &$sent)
    {
    }

    public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
    {
        $this->sent[] = $message;
    }
};
$mailConfig = \Fonitas\Platform\Mail\MailConfiguration::fromSettings(
    'https://studio.example.com',
    'no-reply@example.com',
    'smtps://user:pass@smtp.example.com:465',
);
(new \Fonitas\Platform\Mail\AccountMailer($mailConfig, $fakeMailer))->send('user@example.com', 'en', 'verify', 'tok123');
(new \Fonitas\Platform\Contact\ContactMailer($mailConfig, $fakeMailer))->send(
    new \Fonitas\Platform\Contact\ContactMessage(1, 'Alice', 'alice@example.com', 'Hello', 'Body text', 'new', 'en', '2026-12-22 10:00:00'),
    'owner@example.com',
    'en',
    'Acme Studio',
);
(new \Fonitas\Platform\Support\SupportMailer($mailConfig, $fakeMailer))->send(
    new \Fonitas\Platform\Support\Ticket(2, 1, 'user@example.com', null, null, null, 'Need help', 'normal', 'open', 'en', '2026-12-22 10:00:00', null, null, '2026-12-22 10:00:00'),
    'owner@example.com',
    'en',
    'opened',
    'Acme Studio',
);
(new \Fonitas\Platform\Marketing\MarketingMailer($mailConfig, $fakeMailer))->send(
    [
        'language' => 'en',
        'subject' => 'Release 2.0',
        'headline' => 'Out now',
        'body' => 'Check it out',
        'cta_label' => 'Download',
        'cta_url' => 'https://studio.example.com/en/shop',
        'accent_color' => '#14526b',
    ],
    'user@example.com',
    str_repeat('b', 64),
    'Acme Studio',
);
$assert(count($sentMessages) === 4, 'All 4 mailers reuse a single injected MailerInterface instance');

// 6. Phase 05 (REL-02): MarketingMailQueue::finish() transactional idempotency
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE marketing_campaigns (id INTEGER PRIMARY KEY, status TEXT NOT NULL, sent_count INTEGER NOT NULL DEFAULT 0, failed_count INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('CREATE TABLE marketing_mail_jobs (id INTEGER PRIMARY KEY, campaign_id INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, sent_at TEXT NULL, last_error TEXT NULL)');
$pdo->exec("INSERT INTO marketing_campaigns (id, status, sent_count, failed_count) VALUES (10, 'sending', 0, 0)");
$pdo->exec("INSERT INTO marketing_mail_jobs (id, campaign_id, attempts) VALUES (1, 10, 1), (2, 10, 1)");

$mQueue = new \Fonitas\Platform\Marketing\MarketingMailQueue($pdo);
$job1 = ['id' => 1, 'campaign_id' => 10, 'attempts' => 0];
$mQueue->finish($job1, true);
$mQueue->finish($job1, true); // Duplicate finish must be a no-op
$row = $pdo->query('SELECT status, sent_count, failed_count FROM marketing_campaigns WHERE id = 10')->fetch(PDO::FETCH_ASSOC);
$assert((int) $row['sent_count'] === 1, 'Duplicate finish(sent=true) does not double-increment sent_count');
$assert($row['status'] === 'sending', 'Campaign stays sending while retryable/pending jobs remain');

// Simulate job 2 reaching its 5th (final) attempt
$pdo->exec('UPDATE marketing_mail_jobs SET attempts = 5 WHERE id = 2');

// Stale failure with wrong attempts count must not increment failed_count
$mQueue->finish(['id' => 2, 'campaign_id' => 10, 'attempts' => 2], false, 'TimeoutException');
$row = $pdo->query('SELECT status, sent_count, failed_count FROM marketing_campaigns WHERE id = 10')->fetch(PDO::FETCH_ASSOC);
$assert((int) $row['failed_count'] === 0, 'Stale finish(sent=false) with mismatched attempts does not increment failed_count');

// Matching final attempt increments failed_count once and completes campaign
$job2 = ['id' => 2, 'campaign_id' => 10, 'attempts' => 4];
$mQueue->finish($job2, false, 'SmtpException');
$mQueue->finish($job2, false, 'SmtpException'); // Duplicate terminal finish must be a no-op
$row = $pdo->query('SELECT status, sent_count, failed_count FROM marketing_campaigns WHERE id = 10')->fetch(PDO::FETCH_ASSOC);
$assert((int) $row['failed_count'] === 1, 'Duplicate terminal finish(sent=false) does not double-increment failed_count');
$assert($row['status'] === 'completed', 'Campaign transitions to completed when no retryable jobs remain');

echo "Marketing email designer & campaign unit tests passed.\n";
