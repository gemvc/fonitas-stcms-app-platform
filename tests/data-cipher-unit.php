<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Contact\ContactRepository;
use Fonitas\Platform\CustomerDashboard\PurchaseGrants;
use Fonitas\Platform\DeveloperBridge\{CentralSession, CentralSessionStore};
use Fonitas\Platform\FonitasIntegration\{Binding, BindingStore, RemoteConfig};
use Fonitas\Platform\Identity\Role;
use Fonitas\Platform\Security\DataCipher;
use Fonitas\Platform\Support\TicketRepository;

$pass = 0;
$check = static function (bool $cond, string $label) use (&$pass): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $pass++;
};

// 1. Key generation, validation & disabled pass-through mode
$key1 = DataCipher::generateKey();
$key2 = DataCipher::generateKey();
$check(strlen(base64_decode($key1, true)) === 32, 'generateKey produces 32 raw bytes');
$check($key1 !== $key2, 'generateKey produces unique keys');

$disabled = DataCipher::disabled();
$check(!$disabled->isEnabled(), 'disabled cipher reports isEnabled() === false');
$check($disabled->encrypt('hello', 'aad') === 'hello', 'disabled cipher passes plaintext through');
$check($disabled->decrypt('hello', 'aad') === 'hello', 'disabled cipher reads plaintext');

$badKeyCaught = false;
try {
    DataCipher::fromBase64('not-32-bytes');
} catch (RuntimeException) {
    $badKeyCaught = true;
}
$check($badKeyCaught, 'malformed key fails closed');

// 2. XChaCha20-Poly1305 AEAD roundtrip, unique nonces, AAD & tamper resistance
$cipher1 = DataCipher::fromBase64($key1);
$check($cipher1->isEnabled(), 'configured cipher reports isEnabled() === true');

$encA = $cipher1->encrypt('super-secret-value', 'table:col:1');
$encB = $cipher1->encrypt('super-secret-value', 'table:col:1');
$check(DataCipher::isEncrypted($encA), 'ciphertext uses enc:v1: envelope');
$check($encA !== $encB, 'identical plaintext produces distinct random-nonce ciphertexts');
$check(!str_contains($encA, 'super-secret-value'), 'ciphertext does not contain plaintext');
$check($cipher1->decrypt($encA, 'table:col:1') === 'super-secret-value', 'decrypt restores exact plaintext');
$check($cipher1->decrypt('legacy-unencrypted-row', 'table:col:1') === 'legacy-unencrypted-row', 'legacy plaintext rows remain readable');

$aadMismatch = false;
try {
    $cipher1->decrypt($encA, 'table:col:2');
} catch (RuntimeException) {
    $aadMismatch = true;
}
$check($aadMismatch, 'wrong AAD (cross-row swap) fails decryption');

$disabledOnEncrypted = false;
try {
    $disabled->decrypt($encA, 'table:col:1');
} catch (RuntimeException) {
    $disabledOnEncrypted = true;
}
$check($disabledOnEncrypted, 'disabled cipher fails closed on encrypted payload');

// 3. Zero-downtime key rotation (key1 -> key2 with previous = key1)
$rotated = DataCipher::fromBase64($key2, $key1);
$check($rotated->decrypt($encA, 'table:col:1') === 'super-secret-value', 'rotated cipher decrypts legacy key1 ciphertext');
$encNew = $rotated->encrypt('super-secret-value', 'table:col:1');
$check(substr($encNew, 7, 8) !== substr($encA, 7, 8), 'new writes use active key2 kid');
$check($rotated->decrypt($encNew, 'table:col:1') === 'super-secret-value', 'rotated cipher decrypts new key2 ciphertext');

// 4. Deterministic normalized blind index
$idx1 = $cipher1->blindIndex('  User@Example.COM ', 'identity_users:email');
$idx2 = $cipher1->blindIndex('user@example.com', 'identity_users:email');
$idxOtherCtx = $cipher1->blindIndex('user@example.com', 'other:email');
$check(strlen($idx1) === 64 && ctype_xdigit($idx1), 'blindIndex returns 64-char hex HMAC-SHA256');
$check($idx1 === $idx2, 'blindIndex normalizes whitespace and case');
$check($idx1 !== $idxOtherCtx, 'blindIndex isolates contexts');

// 5. Repository & file store integration (raw storage encrypted, domain reads transparent)
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE oem_purchase_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, application_id TEXT, license_id TEXT, grant_token TEXT, attached_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(customer_id, application_id, license_id))');
$pdo->exec('CREATE TABLE contact_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, sender_name TEXT, sender_email TEXT, subject TEXT, message TEXT, language TEXT, status TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE identity_users (id INTEGER PRIMARY KEY, email TEXT, role TEXT, verified_at TEXT)');
$pdo->exec("INSERT INTO identity_users (id, email, role, verified_at) VALUES (1, 'cust@example.com', 'customer', '2026-12-22 00:00:00'), (2, 'owner@example.com', 'owner', '2026-12-22 00:00:00')");
$pdo->exec('CREATE TABLE support_tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INTEGER, assigned_to INTEGER NULL, application_id TEXT NULL, subject TEXT, priority TEXT, status TEXT, language TEXT, last_message_at TEXT, first_response_at TEXT NULL, closed_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE support_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id INTEGER, author_id INTEGER, author_role TEXT, body TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');

// 5a. PurchaseGrants (direct insert + get + markAttached + forget)
$grants = new PurchaseGrants($pdo, $cipher1);
$appUuid = '11111111-1111-4111-8111-111111111111';
$licUuid = '22222222-2222-4222-8222-222222222222';
$plainGrant = 'fpg_' . str_repeat('a', 64);
$encGrant = $cipher1->encrypt($plainGrant, "oem_purchase_grants:grant_token:1:{$appUuid}:{$licUuid}");
$pdo->prepare('INSERT INTO oem_purchase_grants (customer_id, application_id, license_id, grant_token) VALUES (1, ?, ?, ?)')->execute([$appUuid, $licUuid, $encGrant]);
$rawGrant = (string) $pdo->query('SELECT grant_token FROM oem_purchase_grants WHERE id = 1')->fetchColumn();
$check(DataCipher::isEncrypted($rawGrant) && !str_contains($rawGrant, 'fpg_'), 'oem_purchase_grants.grant_token stored encrypted');
$loadedGrant = $grants->get(1, $appUuid, $licUuid);
$check($loadedGrant !== null && $loadedGrant['grant_token'] === $plainGrant, 'PurchaseGrants::get decrypts grant_token');
$grants->markAttached(1, $appUuid, $licUuid, 'wrong-token');
$check($grants->get(1, $appUuid, $licUuid)['attached_at'] === null, 'markAttached ignores wrong token');
$grants->markAttached(1, $appUuid, $licUuid, $plainGrant);
$check($grants->get(1, $appUuid, $licUuid)['attached_at'] !== null, 'markAttached succeeds with matching token');
$grants->forget(1, $appUuid, $licUuid, $plainGrant);
$check($grants->get(1, $appUuid, $licUuid) === null, 'forget deletes row with matching token');

// 5b. ContactRepository
$contacts = new ContactRepository($pdo, $cipher1);
$cid = $contacts->create([
    'sender_name' => 'Jane Doe',
    'sender_email' => 'jane@example.com',
    'subject' => 'Private license question',
    'message' => 'My key is ABC-123.',
], 'en');
$rawContact = $pdo->query("SELECT sender_name, sender_email, subject, message FROM contact_messages WHERE id = {$cid}")->fetch(PDO::FETCH_ASSOC);
$check(DataCipher::isEncrypted((string) $rawContact['sender_email']) && !str_contains((string) $rawContact['message'], 'ABC-123'), 'contact_messages stored encrypted in DB');
$foundContact = $contacts->find($cid);
$check($foundContact !== null && $foundContact->senderName === 'Jane Doe' && $foundContact->senderEmail === 'jane@example.com' && $foundContact->message === 'My key is ABC-123.', 'ContactRepository::find decrypts transparently');

// 5c. TicketRepository (insert encrypted + read decrypted)
$tickets = new TicketRepository($pdo, $cipher1);
$encSubj = $cipher1->encrypt('Cannot activate key', 'support_tickets:subject:1');
$pdo->prepare("INSERT INTO support_tickets (customer_id, application_id, subject, priority, status, language, last_message_at) VALUES (1, ?, ?, 'high', 'open', 'en', '2026-12-22 00:00:00')")->execute([$appUuid, $encSubj]);
$tid = (int) $pdo->lastInsertId();
$encBody = $cipher1->encrypt('Secret stack trace & key', 'support_messages:body:' . $tid);
$pdo->prepare("INSERT INTO support_messages (ticket_id, author_id, author_role, body) VALUES (?, 1, 'customer', ?)")->execute([$tid, $encBody]);
$foundTicket = $tickets->findById($tid);
$check($foundTicket !== null && $foundTicket->subject === 'Cannot activate key', 'TicketRepository::findById decrypts ticket subject');
$msgs = $tickets->messages($tid);
$check(count($msgs) === 1 && $msgs[0]->body === 'Secret stack trace & key', 'TicketRepository::messages decrypts message body');

// 5d. CentralSessionStore & BindingStore encrypted files on disk
$tmpDir = sys_get_temp_dir() . '/fonitas-cipher-' . bin2hex(random_bytes(4));
mkdir($tmpDir . '/var', 0700, true);
mkdir($tmpDir . '/public', 0755, true);
try {
    $sessStore = new CentralSessionStore($tmpDir, $tmpDir . '/var/dev-session.json', $cipher1);
    $sess = new CentralSession(
        1,
        RemoteConfig::PRODUCTION_BASE,
        'plain-access-secret',
        'plain-refresh-secret',
        $appUuid,
        'owner@example.com',
        'Owner',
        null,
        null,
        '2026-12-22T00:00:00Z',
    );
    $sessStore->save($sess);
    $rawSessFile = (string) file_get_contents($tmpDir . '/var/dev-session.json');
    $check(!str_contains($rawSessFile, 'plain-access-secret') && !str_contains($rawSessFile, 'plain-refresh-secret') && str_contains($rawSessFile, 'enc:v1:'), 'CentralSessionStore encrypts tokens on disk');
    $reloadedSess = $sessStore->load(1, RemoteConfig::PRODUCTION_BASE);
    $check($reloadedSess !== null && $reloadedSess->accessToken === 'plain-access-secret' && $reloadedSess->refreshToken === 'plain-refresh-secret', 'CentralSessionStore decrypts tokens transparently');

    $_ENV['FONITAS_ENV'] = 'production';
    $_ENV['API_BASE_URL'] = RemoteConfig::PRODUCTION_BASE;
    $_ENV['APP_PUBLIC_URL'] = 'https://apps.example.com';
    $_ENV['FONITAS_BINDING_FILE'] = $tmpDir . '/var/binding.json';
    $remoteCfg = RemoteConfig::load();
    $bindStore = new BindingStore($tmpDir, $cipher1);
    $rawTok = 'fpi_' . str_repeat('f', 64);
    $bindStore->saveAll($remoteCfg, [new Binding($appUuid, $remoteCfg->origin, $remoteCfg->base, $rawTok)]);
    $rawBindFile = (string) file_get_contents($tmpDir . '/var/binding.json');
    $check(!str_contains($rawBindFile, $rawTok) && str_contains($rawBindFile, 'enc:v1:'), 'BindingStore encrypts installation token on disk');
    $loadedBind = $bindStore->load($remoteCfg, $appUuid);
    $check($loadedBind !== null && $loadedBind->token === $rawTok, 'BindingStore decrypts installation token transparently');

    // 7. Zero-downtime KeyRotator: rotate from K1/plaintext -> K2 across DB + private files
    $k2 = DataCipher::generateKey();
    $cipherRotate = DataCipher::fromBase64($k2, $key1);
    $cipherK2Only = DataCipher::fromBase64($k2);

    $check($cipherRotate->needsRotation('legacy-plain') === true, 'needsRotation true for legacy plaintext');
    $k1Enc = $cipher1->encrypt('secret', 'ctx');
    $check($cipherRotate->needsRotation($k1Enc) === true, 'needsRotation true for previous key');
    $k2Enc = $cipherRotate->reencrypt($k1Enc, 'ctx');
    $check(is_string($k2Enc) && $cipherRotate->needsRotation($k2Enc) === false, 'reencrypt produces active-key ciphertext');
    $check($cipherRotate->reencrypt($k2Enc, 'ctx') === null, 'reencrypt is idempotent on active-key ciphertext');
    $check($cipherK2Only->decrypt($k2Enc, 'ctx') === 'secret', 're-encrypted value decrypts with K2 alone');

    $rotPdo = new PDO('sqlite::memory:');
    $rotPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $rotPdo->exec('CREATE TABLE oem_purchase_grants (id INTEGER PRIMARY KEY, customer_id INTEGER, application_id TEXT, license_id TEXT, grant_token TEXT)');
    $rotPdo->exec('CREATE TABLE contact_messages (id INTEGER PRIMARY KEY, sender_name TEXT, sender_email TEXT, subject TEXT, message TEXT)');
    $rotPdo->exec('CREATE TABLE support_tickets (id INTEGER PRIMARY KEY, customer_id INTEGER, subject TEXT)');
    $rotPdo->exec('CREATE TABLE support_messages (id INTEGER PRIMARY KEY, ticket_id INTEGER, body TEXT)');

    $licUuid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    $rotPdo->prepare('INSERT INTO oem_purchase_grants VALUES (1, 7, ?, ?, ?)')->execute([$appUuid, $licUuid, 'legacy-grant-plain']);
    $rotPdo->prepare('INSERT INTO contact_messages VALUES (1, ?, ?, ?, ?)')->execute([
        $cipher1->encrypt('Alice', 'contact_messages:sender_name'),
        $cipher1->encrypt('alice@example.com', 'contact_messages:sender_email'),
        'Plain Subject',
        $cipher1->encrypt('Hello K1', 'contact_messages:message'),
    ]);
    $rotPdo->prepare('INSERT INTO support_tickets VALUES (1, 9, ?)')->execute([$cipher1->encrypt('Billing issue', 'support_tickets:subject:9')]);
    $rotPdo->prepare('INSERT INTO support_messages VALUES (1, 1, ?)')->execute([$cipher1->encrypt('Body under K1', 'support_messages:body:1')]);

    $rotator = new \Fonitas\Platform\Security\KeyRotator($cipherRotate);
    $dry = $rotator->rotateDatabase($rotPdo, true);
    $check($dry['oem_purchase_grants']['rotated'] === 1 && $dry['contact_messages']['rotated'] === 1
        && $dry['support_tickets']['rotated'] === 1 && $dry['support_messages']['rotated'] === 1, 'KeyRotator dry-run reports all 4 tables');
    $stillPlain = (string) $rotPdo->query('SELECT grant_token FROM oem_purchase_grants WHERE id = 1')->fetchColumn();
    $check($stillPlain === 'legacy-grant-plain', 'KeyRotator dry-run does not modify database');

    $real = $rotator->rotateDatabase($rotPdo, false);
    $check($real['oem_purchase_grants']['rotated'] === 1 && $real['support_messages']['rotated'] === 1, 'KeyRotator rotates database rows');
    $second = $rotator->rotateDatabase($rotPdo, false);
    $check($second['oem_purchase_grants']['rotated'] === 0 && $second['oem_purchase_grants']['skipped'] === 1
        && $second['contact_messages']['rotated'] === 0 && $second['support_tickets']['rotated'] === 0
        && $second['support_messages']['rotated'] === 0, 'KeyRotator DB pass is 100% idempotent');

    $rotatedGrant = (string) $rotPdo->query('SELECT grant_token FROM oem_purchase_grants WHERE id = 1')->fetchColumn();
    $check($cipherK2Only->decrypt($rotatedGrant, 'oem_purchase_grants:grant_token:7:' . $appUuid . ':' . $licUuid) === 'legacy-grant-plain', 'Rotated DB grant decrypts with K2 alone');
    $rotatedBody = (string) $rotPdo->query('SELECT body FROM support_messages WHERE id = 1')->fetchColumn();
    $check($cipherK2Only->decrypt($rotatedBody, 'support_messages:body:1') === 'Body under K1', 'Rotated DB support message decrypts with K2 alone');

    // Rotate private files (central session + panel staff + binding)
    rename($tmpDir . '/var/dev-session.json', $tmpDir . '/var/developer-central-session.json');
    rename($tmpDir . '/var/binding.json', $tmpDir . '/var/fonitas-binding.json');
    $_ENV['FONITAS_BINDING_FILE'] = $tmpDir . '/var/fonitas-binding.json';
    $panelStoreK1 = new \Fonitas\Platform\PanelAuth\PanelSessionStore($tmpDir, $tmpDir . '/var/panel-staff-sessions.json', $cipher1);
    $slotId = str_repeat('b', 64);
    $panelStoreK1->save($slotId, 'eyJhbGciOiJFZDI1NTE5In0.payload.sig', ['kty' => 'OKP'], time() + 3600);

    $fileReport = $rotator->rotateFiles($tmpDir, false);
    $check($fileReport['central_sessions']['rotated'] === 2 && $fileReport['panel_staff_sessions']['rotated'] === 1 && $fileReport['bindings']['rotated'] === 1, 'KeyRotator rotates all private token files');
    $fileSecond = $rotator->rotateFiles($tmpDir, false);
    $check($fileSecond['central_sessions']['rotated'] === 0 && $fileSecond['panel_staff_sessions']['rotated'] === 0 && $fileSecond['bindings']['rotated'] === 0, 'KeyRotator file pass is 100% idempotent');

    $panelStoreK2 = new \Fonitas\Platform\PanelAuth\PanelSessionStore($tmpDir, $tmpDir . '/var/panel-staff-sessions.json', $cipherK2Only);
    $loadedPanel = $panelStoreK2->load($slotId);
    $check($loadedPanel !== null && $loadedPanel['assertion'] === 'eyJhbGciOiJFZDI1NTE5In0.payload.sig', 'Rotated panel-staff-sessions.json decrypts with K2 alone');
} finally {
    @unlink($tmpDir . '/var/dev-session.json');
    @unlink($tmpDir . '/var/dev-session.json.lock');
    @unlink($tmpDir . '/var/developer-central-session.json');
    @unlink($tmpDir . '/var/developer-central-session.json.lock');
    @unlink($tmpDir . '/var/panel-staff-sessions.json');
    @unlink($tmpDir . '/var/panel-staff-sessions.json.lock');
    @unlink($tmpDir . '/var/binding.json');
    @unlink($tmpDir . '/var/fonitas-binding.json');
    @rmdir($tmpDir . '/var');
    @rmdir($tmpDir . '/public');
    @rmdir($tmpDir);
}

echo "OK: data-cipher-unit ({$pass} assertions)\n";
