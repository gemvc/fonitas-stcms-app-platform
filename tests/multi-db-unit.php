<?php

declare(strict_types=1);

use Fonitas\Platform\Administration\{CustomerDirectory, SiteSettings, SiteSettingsRepository};
use Fonitas\Platform\Apps\{AppShowcase, AppShowcaseRepository};
use Fonitas\Platform\Cms\CmsPageRepository;
use Fonitas\Platform\Contact\{ContactMailQueue, ContactRepository};
use Fonitas\Platform\CustomerDashboard\{CheckoutAttempts, PurchaseGrants};
use Fonitas\Platform\FonitasIntegration\CheckoutReceipt;
use Fonitas\Platform\Frontend\{AppearanceRepository, AppearanceSettings};
use Fonitas\Platform\Gallery\GalleryRepository;
use Fonitas\Platform\Help\HelpRepository;
use Fonitas\Platform\Identity\{AccountRepository, RateLimiter, Role};
use Fonitas\Platform\Installation\{DatabaseConnection, PortableSchemaSql, Schema, SqlDialect};
use Fonitas\Platform\Mail\AccountMailQueue;
use Fonitas\Platform\Marketing\{MarketingMailQueue, MarketingRepository};
use Fonitas\Platform\Security\{DataCipher, KeyRotator};
use Fonitas\Platform\Support\{SupportMailQueue, SupportStaffRepository, TicketRepository};

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$assertions = 0;
$assert = static function (bool $cond, string $msg) use (&$assertions): void {
    ++$assertions;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

// 1. Driver normalization & validation
$assert(\Fonitas\Platform\Configuration\Environment::resolvePath('/srv/app', 'var/database.sqlite') === '/srv/app/var/database.sqlite', 'relative path resolves against root');
$assert(\Fonitas\Platform\Configuration\Environment::resolvePath('/srv/app', '/etc/fonitas/db.sqlite') === '/etc/fonitas/db.sqlite', 'absolute path preserved');
$traversalCaught = false;
try {
    \Fonitas\Platform\Configuration\Environment::resolvePath('/srv/app', '../etc/passwd');
} catch (RuntimeException) {
    $traversalCaught = true;
}
$assert($traversalCaught, 'relative path traversal rejected');
$assert(DatabaseConnection::normalizeDriver('') === 'mysql', 'empty driver defaults to mysql');
$assert(DatabaseConnection::normalizeDriver('mysql') === 'mysql', 'mysql driver');
$assert(DatabaseConnection::normalizeDriver('MariaDB') === 'mariadb', 'mariadb driver');
$assert(DatabaseConnection::normalizeDriver('SQLite') === 'sqlite', 'sqlite driver');
$assert(DatabaseConnection::normalizeDriver('sqlite3') === 'sqlite', 'sqlite3 alias');
$assert(DatabaseConnection::normalizeDriver('pgsql') === 'pgsql', 'pgsql driver');
$assert(DatabaseConnection::normalizeDriver('postgresql') === 'pgsql', 'postgresql alias');

$badDriverCaught = false;
try {
    DatabaseConnection::normalizeDriver('oracle');
} catch (RuntimeException) {
    $badDriverCaught = true;
}
$assert($badDriverCaught, 'unsupported driver rejected');

// 2. PortableSchemaSql covers all 24 versions for sqlite & pgsql
$versions = [
    '001_foundation', '002_identity_users', '003_identity_tokens', '004_identity_rate_limits',
    '005_identity_mail_jobs', '006_commerce_checkout_attempts', '007_oem_purchase_grants',
    '008_admin_site_settings', '009_gallery_items', '010_support_tickets', '011_support_messages',
    '012_support_mail_jobs', '013_identity_support_role', '014_support_ticket_tracking',
    '015_support_message_support_role', '016_help_articles', '017_contact_messages',
    '018_contact_mail_jobs', '019_admin_site_logo', '020_cms_pages', '021_site_appearance',
    '022_app_showcase_and_releases', '023_email_templates_and_campaigns', '024_encrypt_sensitive_columns',
    '025_app_release_files',
];
foreach ([SqlDialect::SQLITE, SqlDialect::PGSQL] as $drv) {
    foreach ($versions as $ver) {
        $sql = PortableSchemaSql::forVersion($drv, $ver);
        $assert(trim($sql) !== '', "{$drv} migration {$ver} non-empty");
    }
}

// 3. File-backed SQLite via DatabaseConnection::openSqlite() + full Schema::install() + idempotency
$tmpDir = sys_get_temp_dir() . '/fonitas-multidb-' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0700, true);
$dbFile = $tmpDir . '/portal.sqlite';

try {
    $pdo = DatabaseConnection::openSqlite($dbFile);
    $assert(SqlDialect::driver($pdo) === SqlDialect::SQLITE, 'detected sqlite driver');

    $schema = new Schema($pdo, $root);
    $schema->install();
    $assert($schema->isRuntimeReady(), 'sqlite schema isRuntimeReady after install');
    $assert($schema->verifyIntegrity(), 'sqlite schema verifyIntegrity passes');

    // Second install must be an idempotent no-op
    $schema->install();
    $assert($schema->verifyIntegrity(), 'sqlite schema idempotent re-install passes');
    $assert(SqlDialect::tableExists($pdo, 'identity_users'), 'tableExists true for identity_users');
    $assert(!SqlDialect::tableExists($pdo, 'nonexistent_table_xyz'), 'tableExists false for nonexistent');

    // 4. Environment-driven DatabaseConnection::open() with DB_DRIVER=sqlite
    DatabaseConnection::reset();
    $_ENV['DB_DRIVER'] = $_SERVER['DB_DRIVER'] = 'sqlite';
    $_ENV['DB_PATH'] = $_SERVER['DB_PATH'] = $dbFile;
    $envPdo = DatabaseConnection::open();
    $assert(SqlDialect::driver($envPdo) === SqlDialect::SQLITE, 'env DB_DRIVER=sqlite opens sqlite');
    $assert((new Schema($envPdo, $root))->isRuntimeReady(), 'env sqlite connection sees installed schema');

    // 5. Identity: AccountRepository + RateLimiter + AccountMailQueue
    $accounts = new AccountRepository($pdo);
    $verifyToken = $accounts->issueToken('alice@example.com', 'verify');
    $assert(is_string($verifyToken) && strlen($verifyToken) === 64, 'verify token issued on sqlite');
    $assert($accounts->complete($verifyToken, 'verify', 'SuperSecurePass123!'), 'account verified on sqlite');
    $alice = $accounts->byEmail('alice@example.com');
    $assert($alice !== null && $alice->verified && $alice->role === Role::Customer, 'verified customer hydrated');
    $assert($accounts->promoteVerified('alice@example.com'), 'promoteVerified works on sqlite');
    $aliceOwner = $accounts->byEmail('alice@example.com');
    $assert($aliceOwner !== null && $aliceOwner->role === Role::Owner, 'owner promoted');

    $bobToken = $accounts->issueToken('bob@example.com', 'verify');
    $assert($bobToken !== null && $accounts->complete($bobToken, 'verify', 'BobSecurePass123!'), 'bob verified');
    $bob = $accounts->byEmail('bob@example.com');
    $assert($bob !== null, 'bob loaded');

    $limiter = new RateLimiter($pdo);
    $assert($limiter->allow('login', 'alice@example.com'), 'rate limiter hit 1 allowed on sqlite');
    $assert($limiter->allow('login', 'alice@example.com'), 'rate limiter hit 2 allowed on sqlite');

    $mailQ = new AccountMailQueue($pdo);
    $mailQ->enqueue('bob@example.com', 'en', 'reset');
    $claimed = $mailQ->claim();
    $assert($claimed !== null && $claimed['email'] === 'bob@example.com', 'AccountMailQueue claim works on sqlite');
    $mailQ->finish($claimed, true);
    $assert($mailQ->claim() === null, 'AccountMailQueue empty after finish');

    // 6. Commerce: CheckoutAttempts + PurchaseGrants (with XChaCha20-Poly1305 DataCipher)
    $key1 = base64_encode(random_bytes(32));
    $cipher = DataCipher::fromBase64($key1);
    $appId = '11111111-1111-4111-8111-111111111111';
    $offerId = '22222222-2222-4222-8222-222222222222';
    $licenseId = '33333333-3333-4333-8333-333333333333';

    $checkouts = new CheckoutAttempts($pdo);
    $attempt = $checkouts->reserve($bob, $appId, $offerId);
    $attempt2 = $checkouts->reserve($bob, $appId, $offerId);
    $assert($attempt['idempotency_key'] === $attempt2['idempotency_key'], 'CheckoutAttempts upsert idempotent on sqlite');
    $checkouts->record((int) $attempt['id'], new CheckoutReceipt('44444444-4444-4444-8444-444444444444', 'FREE', null));
    $assert(count($checkouts->history($bob->id, $appId)) === 1, 'CheckoutAttempts history works');

    $grants = new PurchaseGrants($pdo, $cipher);
    $grant = $grants->reserve($bob->id, $appId, $licenseId);
    $grant2 = $grants->reserve($bob->id, $appId, $licenseId);
    $assert($grant['grant_token'] === $grant2['grant_token'], 'PurchaseGrants upsert idempotent on sqlite');
    $grants->markAttached($bob->id, $appId, $licenseId, (string) $grant['grant_token']);
    $assert(count($grants->list($bob->id, $appId)) === 1, 'PurchaseGrants list works');

    // 7. SiteSettingsRepository + AppearanceRepository
    $settingsRepo = new SiteSettingsRepository($pdo);
    $settingsRepo->save(SiteSettings::defaults(), $aliceOwner->id, ['mime' => 'image/png', 'etag' => str_repeat('a', 64), 'data' => 'PNGDATA']);
    $settingsRepo->save(SiteSettings::defaults(), $aliceOwner->id);
    $logo = $settingsRepo->loadLogo();
    $assert($logo !== null && $logo['data'] === 'PNGDATA', 'SiteSettingsRepository upsert + BLOB works on sqlite');

    $appRepo = new AppearanceRepository($pdo);
    $appRepo->save(new AppearanceSettings('default', 'emerald', 'geometric', 'Acme Portal', 'Fast & portable'));
    $appRepo->save(new AppearanceSettings('default', 'ocean', 'modern-sans', 'Acme Portal 2', 'Updated'));
    $loadedApp = $appRepo->load();
    $assert($loadedApp->brandName === 'Acme Portal 2', 'AppearanceRepository upsert works on sqlite');

    // 8. Support: TicketRepository + SupportStaffRepository + SupportMailQueue
    $tickets = new TicketRepository($pdo, $cipher);
    $ticketId = $tickets->create($bob->id, 'en', [
        'subject' => 'Cannot activate on Mac',
        'priority' => 'high',
        'application_id' => $appId,
        'message' => 'Help please!',
    ]);
    $assert($ticketId > 0, 'ticket created on sqlite');
    $assert($tickets->addReply($ticketId, $aliceOwner->id, Role::Owner, 'Try SQLite mode!'), 'staff reply works on sqlite');
    $msgs = $tickets->messages($ticketId);
    $assert(count($msgs) === 2 && $msgs[1]->body === 'Try SQLite mode!', 'ticket messages hydrated on sqlite');
    $analytics = $tickets->analytics();
    $assert($analytics['total'] === 1 && $analytics['answered'] === 1, 'ticket analytics works on sqlite');
    $assert(count($tickets->listForAdmin()) === 1, 'listForAdmin works on sqlite');

    $staffRepo = new SupportStaffRepository($pdo);
    $assert(count($staffRepo->listAssignableAgents()) === 1, 'listAssignableAgents works on sqlite');
    $assert(count($staffRepo->listStaffWithStats()) === 1, 'listStaffWithStats works on sqlite');

    $supQ = new SupportMailQueue($pdo);
    $supQ->enqueue($ticketId, 'alice@example.com', 'en', 'ticket_created');
    $supJob = $supQ->claim();
    $assert($supJob !== null && (int) $supJob['ticket_id'] === $ticketId, 'SupportMailQueue claim works on sqlite');
    $supQ->finish($supJob, true);

    // 9. Contact + ContactMailQueue + CustomerDirectory
    $contactRepo = new ContactRepository($pdo, $cipher);
    $msgId = $contactRepo->create([
        'sender_name' => 'Jane',
        'sender_email' => 'jane@example.com',
        'subject' => 'Sales question',
        'message' => 'Hello!',
    ], 'en');
    $assert($msgId > 0 && count($contactRepo->listAll()) === 1, 'ContactRepository works on sqlite');

    $conQ = new ContactMailQueue($pdo);
    $conQ->enqueue($msgId, 'alice@example.com', 'en');
    $conJob = $conQ->claim();
    $assert($conJob !== null && (int) $conJob['message_id'] === $msgId, 'ContactMailQueue claim works on sqlite');
    $conQ->finish($conJob, true);

    $dir = new CustomerDirectory($pdo);
    $summary = $dir->summary();
    $assert($summary['total_users'] === 2 && $summary['owner_users'] === 1, 'CustomerDirectory summary works on sqlite');

    // 10. Gallery, Help, CMS, Apps, Marketing + KeyRotator
    $gallery = new GalleryRepository($pdo);
    $gid = $gallery->create([
        'application_id' => $appId, 'name' => 'shot-1', 'title' => 'Screenshot 1',
        'link_url' => null, 'description' => 'Desc', 'sort_order' => 0, 'is_published' => true,
    ], ['mime' => 'image/png', 'etag' => str_repeat('b', 64), 'data' => 'IMG'], $aliceOwner->id);
    $img = $gallery->findImage($gid, true);
    $assert($img !== null && $img['data'] === 'IMG', 'GalleryRepository works on sqlite');

    $help = new HelpRepository($pdo);
    $hid = $help->create([
        'application_id' => null, 'slug' => 'getting-started', 'category' => 'General',
        'title_en' => 'Start', 'body_en' => 'Body', 'title_de' => 'Start', 'body_de' => 'Text',
        'sort_order' => 0, 'is_published' => true,
    ], $aliceOwner->id);
    $assert($hid > 0 && $help->findPublishedBySlug('getting-started') !== null, 'HelpRepository works on sqlite');

    $cms = new CmsPageRepository($pdo);
    $cid = $cms->create([
        'slug' => 'privacy', 'title_en' => 'Privacy', 'body_en' => 'Policy',
        'title_de' => 'Datenschutz', 'body_de' => 'Text', 'show_in_footer' => true,
        'sort_order' => 0, 'is_published' => true,
    ], $aliceOwner->id);
    $assert($cid > 0 && $cms->findPublishedBySlug('privacy') !== null, 'CmsPageRepository works on sqlite');

    $apps = new AppShowcaseRepository($pdo);
    $sid = $apps->create(new AppShowcase(
        0, 'demo-app', $appId, 'Demo App', 'Tag', 'Tag', 'Desc', 'Desc',
        ['web'], 'PHP 8.4', 'PHP 8.4', 'Run it', 'Run it', 0, true,
    ), $aliceOwner->id);
    $assert($sid > 0 && $apps->findPublishedBySlug('demo-app') !== null, 'AppShowcaseRepository works on sqlite');

    $mkt = new MarketingRepository($pdo);
    $seeded = $mkt->seedStarterPresets('https://example.com', $aliceOwner->id);
    $assert($seeded >= 1, 'MarketingRepository seeded presets on sqlite');
    $templates = $mkt->listTemplates();
    $camp = $mkt->launchCampaignFromTemplate($templates[0], 'en', 'Launch', $aliceOwner->id);
    $assert($camp['recipients'] >= 1, 'MarketingRepository queued recipients on sqlite');
    $mktQ = new MarketingMailQueue($pdo);
    $mJob = $mktQ->claim();
    $assert($mJob !== null, 'MarketingMailQueue claim works on sqlite');
    $assert($mkt->unsubscribeByToken((string) $mJob['unsubscribe_token']), 'unsubscribeByToken works on sqlite');
    $mktQ->finish($mJob, true);

    // KeyRotator across SQLite tables
    $key2 = base64_encode(random_bytes(32));
    $rotator = new KeyRotator(DataCipher::fromBase64($key2, $key1));
    $rotStats = $rotator->rotateDatabase($pdo, false);
    $assert($rotStats['oem_purchase_grants']['rotated'] === 1, 'KeyRotator rotated grants on sqlite');
    $assert($rotStats['support_tickets']['rotated'] === 1, 'KeyRotator rotated tickets on sqlite');
    $assert($rotStats['contact_messages']['rotated'] === 1, 'KeyRotator rotated contact_messages on sqlite');
} finally {
    DatabaseConnection::reset();
    unset($_ENV['DB_DRIVER'], $_SERVER['DB_DRIVER'], $_ENV['DB_PATH'], $_SERVER['DB_PATH']);
    foreach (glob($tmpDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir);
}

echo "Multi-DB (SQLite/MySQL/MariaDB/PostgreSQL) unit tests passed ({$assertions} assertions).\n";
