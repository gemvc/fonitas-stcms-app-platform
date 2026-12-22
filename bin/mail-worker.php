<?php

declare(strict_types=1);

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;
use Fonitas\Platform\Identity\AccountRepository;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;
use Fonitas\Platform\Mail\AccountMailer;
use Fonitas\Platform\Mail\AccountMailQueue;
use Fonitas\Platform\Mail\MailConfiguration;
use Fonitas\Platform\Mail\SmtpMailerFactory;
use Fonitas\Platform\Contact\ContactMailer;
use Fonitas\Platform\Contact\ContactMailQueue;
use Fonitas\Platform\Contact\ContactRepository;
use Fonitas\Platform\Marketing\MarketingMailer;
use Fonitas\Platform\Marketing\MarketingMailQueue;
use Fonitas\Platform\Marketing\MarketingRepository;
use Fonitas\Platform\Support\SupportMailer;
use Fonitas\Platform\Support\SupportMailQueue;
use Fonitas\Platform\Support\TicketRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

try {
    Environment::load($root);
    RuntimeGate::assertAllowed($root);
    $pdo = MySqlConnection::open();
    if (!(new Schema($pdo, $root))->isRuntimeReady()) {
        throw new RuntimeException('Identity schema not ready.');
    }
    $mailConfig = MailConfiguration::load();
    $sharedMailer = SmtpMailerFactory::create($mailConfig);
    $accounts = new AccountRepository($pdo);
    $queue = new AccountMailQueue($pdo);
    $mailer = new AccountMailer($mailConfig, $sharedMailer);
    $supportQueue = new SupportMailQueue($pdo);
    $supportMailer = new SupportMailer($mailConfig, $sharedMailer);
    $tickets = new TicketRepository($pdo);
    $contactQueue = new ContactMailQueue($pdo);
    $contactMailer = new ContactMailer($mailConfig, $sharedMailer);
    $contacts = new ContactRepository($pdo);
    $marketingQueue = new MarketingMailQueue($pdo);
    $marketingMailer = new MarketingMailer($mailConfig, $sharedMailer);
    $marketingRepo = new MarketingRepository($pdo);
    $brandName = (new SiteSettingsRepository($pdo))->load()->brandName;
    $count = 0;
    $failures = 0;
    // Bounded batch: suitable for cron or an internal Compose worker.
    while ($count < 25 && ($job = $queue->claim()) !== null) {
        ++$count;
        try {
            $token = $accounts->issueToken($job['email'], $job['purpose']);
            if ($token !== null) {
                $mailer->send($job['email'], $job['language'], $job['purpose'], $token);
            }
            $queue->finish($job, true);
        } catch (Throwable $error) {
            ++$failures;
            error_log('Local mail job failed: ' . get_class($error));
            $queue->finish($job, false);
        }
    }
    $supportCount = 0;
    while ($supportCount < 25 && ($sjob = $supportQueue->claim()) !== null) {
        ++$supportCount;
        try {
            $ticket = $tickets->findById((int) $sjob['ticket_id']);
            if ($ticket !== null) {
                $supportMailer->send($ticket, (string) $sjob['recipient_email'], (string) $sjob['language'], (string) $sjob['event_type'], $brandName);
            }
            $supportQueue->finish($sjob, true);
        } catch (Throwable $error) {
            ++$failures;
            error_log('Support mail job failed: ' . get_class($error));
            $supportQueue->finish($sjob, false);
        }
    }
    $contactCount = 0;
    while ($contactCount < 25 && ($cjob = $contactQueue->claim()) !== null) {
        ++$contactCount;
        try {
            $msg = $contacts->find((int) $cjob['message_id']);
            if ($msg !== null) {
                $contactMailer->send($msg, (string) $cjob['recipient_email'], (string) $cjob['language'], $brandName);
            }
            $contactQueue->finish($cjob, true);
        } catch (Throwable $error) {
            ++$failures;
            error_log('Contact mail job failed: ' . get_class($error));
            $contactQueue->finish($cjob, false);
        }
    }
    $marketingCount = 0;
    /** @var array<int, array<string, mixed>|null> $campaignCache */
    $campaignCache = [];
    while ($marketingCount < 50 && ($mjob = $marketingQueue->claim()) !== null) {
        ++$marketingCount;
        try {
            $campaignId = (int) $mjob['campaign_id'];
            if (!array_key_exists($campaignId, $campaignCache)) {
                $campaignCache[$campaignId] = $marketingRepo->findCampaign($campaignId);
            }
            $campaign = $campaignCache[$campaignId];
            if ($campaign !== null) {
                $marketingMailer->send($campaign, (string) $mjob['recipient_email'], (string) $mjob['unsubscribe_token'], $brandName);
            }
            $marketingQueue->finish($mjob, true);
        } catch (Throwable $error) {
            ++$failures;
            error_log('Marketing mail job failed: ' . get_class($error));
            $marketingQueue->finish($mjob, false, get_class($error));
        }
    }
    $total = $count + $supportCount + $contactCount + $marketingCount;
    fwrite(STDOUT, "Processed {$total} local mail requests ({$failures} failures).\n");
    exit($failures === 0 ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Mail worker unavailable (' . get_class($error) . ").\n");
    exit(1);
}
