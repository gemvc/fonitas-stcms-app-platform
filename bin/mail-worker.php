<?php

declare(strict_types=1);

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\RuntimeLicense\RuntimeGate;
use Fonitas\Platform\Identity\AccountRepository;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;
use Fonitas\Platform\Mail\AccountMailer;
use Fonitas\Platform\Mail\AccountMailQueue;
use Fonitas\Platform\Mail\MailConfiguration;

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
    if (!(new Schema($pdo, $root))->isReady()) {
        throw new RuntimeException('Identity schema not ready.');
    }
    $accounts = new AccountRepository($pdo);
    $queue = new AccountMailQueue($pdo);
    $mailer = new AccountMailer(MailConfiguration::load());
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
    fwrite(STDOUT, "Processed {$count} local mail requests ({$failures} failures).\n");
    exit($failures === 0 ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Mail worker unavailable (' . get_class($error) . ").\n");
    exit(1);
}
