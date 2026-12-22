<?php

declare(strict_types=1);

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Cms\CmsController;
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;
use Fonitas\Platform\Website\PublicRouter;
use Gemvc\Database\Connection\Contracts\ConnectionInterface;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Database\Connection\Pdo\PdoConnectionAdapter;
use Gemvc\Stcms\Core\Application;
use Gemvc\Stcms\Core\Request;
use Gemvc\Stcms\Core\TemplateEngine;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$passed = 0;
$assert = static function (bool $cond, string $label) use (&$passed): void {
    if (!$cond) {
        throw new RuntimeException('Assertion failed: ' . $label);
    }
    $passed++;
};

/**
 * Counting PDO subclass backed by SQLite :memory: to verify exact query counts
 * and schema readiness behavior without external network/MySQL dependencies.
 */
final class CountingPdo extends PDO
{
    public int $queryCount = 0;

    /** @var list<string> */
    public array $queries = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queryCount++;
        $this->queries[] = $query;
        return $fetchMode === null
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

/**
 * Counting ConnectionManagerInterface stub that tracks getConnection() calls
 * and verifies single-connection reuse across a full HTTP request.
 */
final class CountingConnectionManager implements ConnectionManagerInterface
{
    public int $getCalls = 0;
    public int $releaseCalls = 0;
    public int $discardCalls = 0;
    private ?ConnectionInterface $cached = null;

    public function __construct(
        private readonly ?PDO $pdo,
        private readonly bool $returnNonPdo = false,
    ) {
    }

    public function getConnection(string $poolName = 'default'): ?ConnectionInterface
    {
        $this->getCalls++;
        if ($this->returnNonPdo) {
            return new class implements ConnectionInterface {
                public function getConnection(): ?object { return new stdClass(); }
                public function release(): void {}
                public function beginTransaction(): bool { return false; }
                public function commit(): bool { return false; }
                public function rollback(): bool { return false; }
                public function inTransaction(): bool { return false; }
                public function getError(): ?string { return null; }
                public function setError(?string $error, array $context = []): void {}
                public function clearError(): void {}
                public function isInitialized(): bool { return true; }
            };
        }
        if ($this->pdo === null) {
            return null;
        }
        return $this->cached ??= new PdoConnectionAdapter($this->pdo);
    }

    public function releaseConnection(ConnectionInterface $connection, bool $discard = false): void
    {
        $this->releaseCalls++;
        if ($discard) {
            $this->discardCalls++;
            $this->cached = null;
            $connection->release();
        }
    }

    public function getPoolStats(): array
    {
        return ['cached_connections' => $this->cached !== null ? 1 : 0];
    }

    public function getError(): ?string { return null; }
    public function setError(?string $error, array $context = []): void {}
    public function clearError(): void {}
    public function isInitialized(): bool { return true; }
}

/** Build a complete SQLite mirror of all 23 migration records and required tables. */
$seedFullSchema = static function (CountingPdo $pdo, string $root, ?int $limitMigrations = null, bool $withMarker = true): void {
    $pdo->exec('CREATE TABLE platform_schema_migrations (version TEXT PRIMARY KEY, checksum TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE platform_installation (id INTEGER PRIMARY KEY)');
    if ($withMarker) {
        $pdo->exec('INSERT INTO platform_installation (id) VALUES (1)');
    }

    $ref = new ReflectionClass(Schema::class);
    /** @var list<string> $versions */
    $versions = $ref->getConstant('VERSIONS');
    $slice = $limitMigrations === null ? $versions : array_slice($versions, 0, $limitMigrations);
    $stmt = $pdo->prepare('INSERT INTO platform_schema_migrations (version, checksum) VALUES (?, ?)');
    foreach ($slice as $v) {
        $sql = file_get_contents($root . '/database/migrations/' . $v . '.sql');
        if (!is_string($sql)) {
            throw new RuntimeException('Missing migration file: ' . $v);
        }
        $stmt->execute([$v, hash('sha256', $sql)]);
    }

    $tables = [
        'identity_users' => 'id,email,password_hash,verified_at,role,auth_version',
        'identity_tokens' => 'user_id,purpose,token_hash,expires_at',
        'identity_rate_limits' => 'scope_hash,window_start,hits',
        'identity_mail_jobs' => 'id,email,language,purpose,attempts,available_at',
        'commerce_checkout_attempts' => 'id,customer_id,application_id,offer_id,buyer_email,idempotency_key,central_checkout_id,provider,created_at,accepted_at',
        'oem_purchase_grants' => 'id,customer_id,application_id,license_id,grant_token,attached_at,created_at',
        'admin_site_settings' => 'id,brand_name,theme,support_email,logo_mime,logo_etag,hero_title_en,hero_subtitle_en,hero_title_de,hero_subtitle_de,footer_text_en,footer_text_de,updated_by,updated_at',
        'gallery_items' => 'id,application_id,name,title,link_url,description,image_mime,image_etag,sort_order,is_published,created_by,created_at,updated_at',
        'support_tickets' => 'id,customer_id,assigned_to,application_id,subject,priority,status,language,last_message_at,first_response_at,closed_at,created_at,updated_at',
        'support_messages' => 'id,ticket_id,author_id,author_role,body,created_at',
        'support_mail_jobs' => 'id,ticket_id,recipient_email,language,event_type,attempts,available_at',
        'help_articles' => 'id,application_id,slug,category,title_en,body_en,title_de,body_de,sort_order,is_published,created_by,created_at,updated_at',
        'contact_messages' => 'id,sender_name,sender_email,subject,message,language,status,created_at',
        'contact_mail_jobs' => 'id,message_id,recipient_email,language,attempts,available_at',
        'cms_pages' => 'id,slug,title_en,body_en,title_de,body_de,show_in_footer,sort_order,is_published,updated_by,created_at,updated_at',
        'site_appearance' => 'id,template_slug,color_palette,font_palette,brand_name,tagline',
        'app_showcases' => 'id,slug,application_id,name,tagline_en,tagline_de,description_en,description_de,platforms,requirements_en,requirements_de,install_guide_en,install_guide_de,sort_order,is_published,created_by,created_at,updated_at',
        'app_releases' => 'id,showcase_id,version,release_date,platform,download_url,sha256,notes_en,notes_de,is_published,created_at',
        'marketing_email_templates' => 'id,slug,name,category,subject_en,subject_de,headline_en,headline_de,body_en,body_de,cta_label_en,cta_label_de,cta_url,accent_color,updated_by,created_at,updated_at',
        'marketing_campaigns' => 'id,template_id,title,language,subject,headline,body,cta_label,cta_url,accent_color,status,total_recipients,sent_count,failed_count,created_by,created_at',
        'marketing_mail_jobs' => 'id,campaign_id,recipient_email,unsubscribe_token,attempts,available_at,sent_at,last_error',
        'marketing_unsubscribes' => 'id,email,unsubscribed_at',
    ];
    foreach ($tables as $t => $cols) {
        $defs = implode(', ', array_map(static fn (string $c): string => $c . ' TEXT', explode(',', $cols)));
        $pdo->exec("CREATE TABLE {$t} ({$defs})");
    }
};

// 1. Successful installation: verifyIntegrity() executes full 24 queries; isRuntimeReady() executes 1 query then 0 (memoized).
Schema::resetRuntimeCache();
$pdoFull = new CountingPdo();
$seedFullSchema($pdoFull, $root);
$schemaFull = new Schema($pdoFull, $root);

$pdoFull->queryCount = 0;
$assert($schemaFull->verifyIntegrity() === true, 'Full installation passes verifyIntegrity()');
$assert($pdoFull->queryCount === 24, 'verifyIntegrity() executes full 24 queries (got ' . $pdoFull->queryCount . ')');

$pdoFull->queryCount = 0;
$assert($schemaFull->isReady() === true, 'isReady() remains backward-compatible full integrity check');
$assert($pdoFull->queryCount === 24, 'isReady() executes full 24 queries');

$pdoFull->queryCount = 0;
$assert($schemaFull->isRuntimeReady() === true, 'Full installation passes isRuntimeReady()');
$assert($pdoFull->queryCount === 1, 'isRuntimeReady() executes exactly 1 lightweight query (got ' . $pdoFull->queryCount . ')');

// Second call in same request uses per-request memoization (0 queries).
$pdoFull->queryCount = 0;
$assert($schemaFull->isRuntimeReady() === true, 'Repeated isRuntimeReady() in same request stays true');
$assert($pdoFull->queryCount === 0, 'Repeated isRuntimeReady() in same request executes 0 queries');

// Verify isRuntimeReady() works even when root has no database/migrations directory (proves 0 migration file reads!).
Schema::resetRuntimeCache();
$emptyRoot = sys_get_temp_dir() . '/fonitas-no-migrations-' . bin2hex(random_bytes(4));
mkdir($emptyRoot, 0700, true);
try {
    $schemaNoFiles = new Schema($pdoFull, $emptyRoot);
    $assert($schemaNoFiles->isRuntimeReady() === true, 'isRuntimeReady() does not read migration files from disk');
} finally {
    rmdir($emptyRoot);
}

// 2. Incomplete installation (only 5 migrations applied) -> fails both checks, never cached.
Schema::resetRuntimeCache();
$pdoIncomplete = new CountingPdo();
$seedFullSchema($pdoIncomplete, $root, 5, true);
$schemaIncomplete = new Schema($pdoIncomplete, $root);
$assert($schemaIncomplete->isRuntimeReady() === false, 'Incomplete installation fails isRuntimeReady()');
$assert($schemaIncomplete->verifyIntegrity() === false, 'Incomplete installation fails verifyIntegrity()');
// Verify failure is never cached
$pdoIncomplete->queryCount = 0;
$assert($schemaIncomplete->isRuntimeReady() === false, 'Incomplete installation re-checks live DB (not cached)');
$assert($pdoIncomplete->queryCount === 1, 'Failed readiness is never cached');

// 3. Failed migration / missing foundation marker -> fails safely.
Schema::resetRuntimeCache();
$pdoNoMarker = new CountingPdo();
$seedFullSchema($pdoNoMarker, $root, null, false);
$schemaNoMarker = new Schema($pdoNoMarker, $root);
$assert($schemaNoMarker->isRuntimeReady() === false, 'Missing installation marker fails isRuntimeReady()');
$markerThrew = false;
try {
    $schemaNoMarker->verifyIntegrity();
} catch (RuntimeException $e) {
    $markerThrew = str_contains($e->getMessage(), 'Foundation installation marker missing');
}
$assert($markerThrew, 'Missing installation marker throws in verifyIntegrity()');

// 4. Migration checksum mismatch during integrity validation -> throws RuntimeException.
Schema::resetRuntimeCache();
$pdoTampered = new CountingPdo();
$seedFullSchema($pdoTampered, $root);
$pdoTampered->exec("UPDATE platform_schema_migrations SET checksum = '" . str_repeat('0', 64) . "' WHERE version = '001_foundation'");
$tamperThrew = false;
try {
    (new Schema($pdoTampered, $root))->verifyIntegrity();
} catch (RuntimeException $e) {
    $tamperThrew = str_contains($e->getMessage(), 'Incompatible migration history');
}
$assert($tamperThrew, 'Checksum mismatch throws Incompatible migration history in verifyIntegrity()');

// 5. Invalid runtime readiness state (wrong latest version / extra migration) -> returns false.
Schema::resetRuntimeCache();
$pdoWrongLatest = new CountingPdo();
$seedFullSchema($pdoWrongLatest, $root);
$pdoWrongLatest->exec("UPDATE platform_schema_migrations SET version = '999_unknown' WHERE version = '023_email_templates_and_campaigns'");
$assert((new Schema($pdoWrongLatest, $root))->isRuntimeReady() === false, 'Unknown latest version fails isRuntimeReady()');

// 6. Readiness invalidation during upgrades (simulating pending migration or resetRuntimeCache).
Schema::resetRuntimeCache();
$pdoUpgrade = new CountingPdo();
$seedFullSchema($pdoUpgrade, $root);
$schemaUpgrade = new Schema($pdoUpgrade, $root);
$assert($schemaUpgrade->isRuntimeReady() === true, 'Pre-upgrade state is ready');
// Simulate upgrade transition: cache reset + latest migration removed/pending
$pdoUpgrade->exec("DELETE FROM platform_schema_migrations WHERE version = '023_email_templates_and_campaigns'");
Schema::resetRuntimeCache();
$assert($schemaUpgrade->isRuntimeReady() === false, 'Readiness invalidated immediately when migration is pending');

// 7. Database connection failure & policy enforcement via MySqlConnection.
$failingManager = new CountingConnectionManager(null);
$connFailed = false;
try {
    MySqlConnection::open($failingManager);
} catch (RuntimeException $e) {
    $connFailed = str_contains($e->getMessage(), 'Database connection failed');
}
$assert($connFailed, 'MySqlConnection::open() fails closed when ConnectionManager returns null');

$badDriverManager = new CountingConnectionManager(null, true);
$badDriverFailed = false;
try {
    MySqlConnection::open($badDriverManager);
} catch (RuntimeException $e) {
    $badDriverFailed = str_contains($e->getMessage(), 'did not return a PDO instance');
}
$assert($badDriverFailed, 'MySqlConnection::open() rejects non-PDO drivers');
$assert($badDriverManager->discardCalls === 1, 'MySqlConnection::open() discards non-PDO connection');

$remoteTlsFailed = false;
try {
    MySqlConnection::openWith('db.remote.example', '3306', 'fonitas', 'user', 'secret', '', 'production');
} catch (RuntimeException $e) {
    $remoteTlsFailed = str_contains($e->getMessage(), 'readable CA is required');
}
$assert($remoteTlsFailed, 'Remote production MySQL without CA fails closed');

// 8. Database connection reuse across MySqlConnection::open() and HTTP request lifecycle.
$reusePdo = new CountingPdo();
$seedFullSchema($reusePdo, $root);
$reuseManager = new CountingConnectionManager($reusePdo);

$p1 = MySqlConnection::open($reuseManager);
$p2 = MySqlConnection::open($reuseManager);
$assert($p1 === $p2, 'MySqlConnection::open() reuses the exact same PDO instance');

// 9. Normal HTTP request through PublicRouter (public page /en/ and dynamic controller /en/p/about).
Schema::resetRuntimeCache();
$httpPdo = new CountingPdo();
$seedFullSchema($httpPdo, $root);
$httpPdo->exec("INSERT INTO cms_pages (id,slug,title_en,body_en,title_de,body_de,show_in_footer,sort_order,is_published,updated_by,created_at,updated_at)
    VALUES (1,'about','About Us','Hello world','Ueber uns','Hallo Welt',1,1,1,1,'2026-01-01','2026-01-01')");
$httpManager = new CountingConnectionManager($httpPdo);

$_ENV['APP_ENV'] = 'production';
$_ENV['DEFAULT_LANGUAGE'] = 'en';
$_ENV['VITE_BASE_URL'] = 'http://localhost:8000';
$engine = new TemplateEngine(
    [$root . '/pages', $root . '/templates', $root . '/components'],
    $root,
    'production',
    'http://localhost:8000',
);
$router = new PublicRouter($root, ['en', 'de'], $httpManager);
$app = new Application($router, $engine);

// 9a. Static public page /en/ -> reuses 1 connection for both ThemeContext and SiteSettingsRepository.
$httpManager->getCalls = 0;
$httpPdo->queryCount = 0;
$resPublic = $router->handle(new Request('GET', '/en/', [], [], null), $app);
$assert($resPublic->getStatusCode() === 200, 'Public /en/ renders 200 OK');
$assert($httpManager->getCalls === 1, 'Public /en/ acquires DB connection exactly once (got ' . $httpManager->getCalls . ')');
$assert($httpPdo->queryCount === 3, 'Public /en/ executes only 3 queries: appearance, site_settings, footer_pages (got ' . $httpPdo->queryCount . ')');

// 9b. Dynamic CMS route /en/p/about -> 1 DB connection, 1 lightweight readiness query, 0 full schema probes.
Schema::resetRuntimeCache();
$httpManager->getCalls = 0;
$httpPdo->queryCount = 0;
$resCms = $router->handle(new Request('GET', '/en/p/about', [], [], null), $app);
$assert($resCms->getStatusCode() === 200, 'Dynamic /en/p/about renders 200 OK');
$assert($httpManager->getCalls === 1, 'Dynamic /en/p/about acquires DB connection exactly once (got ' . $httpManager->getCalls . ')');
$assert($httpPdo->queryCount <= 6, 'Dynamic /en/p/about runs <= 6 total queries (readiness + settings + footer + page + appearance; got ' . $httpPdo->queryCount . ')');
$assert(str_contains($resCms->getContent(), 'About Us'), 'Dynamic /en/p/about renders page content');

// 9c. Public page /en/ when DB is down -> attempts DB once and gracefully falls back to 200 with defaults.
$downManager = new CountingConnectionManager(null);
$downRouter = new PublicRouter($root, ['en', 'de'], $downManager);
$downApp = new Application($downRouter, $engine);
$resDownPublic = $downRouter->handle(new Request('GET', '/en/', [], [], null), $downApp);
$assert($resDownPublic->getStatusCode() === 200, 'Public /en/ remains 200 OK when DB is unavailable');
$assert($downManager->getCalls === 1, 'Public /en/ attempts failing DB only once, not twice (got ' . $downManager->getCalls . ')');

// 9d. Dynamic CMS route when DB is down -> fails closed with 503.
$downManager->getCalls = 0;
$resDownCms = $downRouter->handle(new Request('GET', '/en/p/about', [], [], null), $downApp);
$assert($resDownCms->getStatusCode() === 503, 'Dynamic /en/p/about fails closed with 503 when DB is unavailable');
$assert($downManager->getCalls === 1, 'Dynamic /en/p/about attempts failing DB only once');

// 9e. Dynamic CMS route when installation is incomplete -> fails closed with 503.
Schema::resetRuntimeCache();
$incompleteManager = new CountingConnectionManager($pdoIncomplete);
$incompleteRouter = new PublicRouter($root, ['en', 'de'], $incompleteManager);
$incompleteApp = new Application($incompleteRouter, $engine);
$resIncompleteCms = $incompleteRouter->handle(new Request('GET', '/en/p/about', [], [], null), $incompleteApp);
$assert($resIncompleteCms->getStatusCode() === 503, 'Dynamic route fails closed with 503 on incomplete installation');

echo "HTTP lifecycle & PERF-01 unit tests passed ({$passed} assertions).\n";
