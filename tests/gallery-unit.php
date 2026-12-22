<?php

declare(strict_types=1);

use Fonitas\Platform\Gallery\GalleryController;
use Fonitas\Platform\Gallery\GalleryItem;

require dirname(__DIR__) . '/vendor/autoload.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

// 1. Metadata validation (name, title, link_url, description, sort_order, is_published).
$valid = GalleryItem::validateInput([
    'name' => '  Dashboard v2  ',
    'title' => 'Real-time License Overview',
    'link_url' => 'https://example.com/features',
    'description' => "Track active seats and renewals.\nWorks offline.",
    'sort_order' => '10',
    'is_published' => '1',
]);
$assert($valid !== null, 'Valid HTTPS gallery item accepted');
$assert($valid['name'] === 'Dashboard v2', 'Name trimmed');
$assert($valid['link_url'] === 'https://example.com/features', 'HTTPS link preserved');
$assert($valid['sort_order'] === 10, 'Sort order parsed');
$assert($valid['is_published'] === true, 'Published flag parsed');

$relative = GalleryItem::validateInput([
    'name' => 'Store Promo',
    'title' => 'Buy Desktop Pro',
    'link_url' => '/en/shop',
    'description' => 'One-click licensing.',
    'sort_order' => '0',
]);
$assert($relative !== null && $relative['link_url'] === '/en/shop', 'Relative same-origin link accepted');
$assert($relative['is_published'] === false, 'Unchecked publish defaults to false');

$noLink = GalleryItem::validateInput([
    'name' => 'Preview',
    'title' => 'Mobile UI',
    'link_url' => '',
    'description' => 'Clean mobile layout.',
]);
$assert($noLink !== null && $noLink['link_url'] === null, 'Empty optional link accepted');

// 2. Unsafe links & invalid metadata rejected fail-closed.
$base = [
    'name' => 'Demo',
    'title' => 'Demo Title',
    'link_url' => 'https://example.com',
    'description' => 'Demo description',
];
$assert(GalleryItem::validateInput(['link_url' => 'javascript:alert(1)'] + $base) === null, 'javascript: link rejected');
$assert(GalleryItem::validateInput(['link_url' => 'http://insecure.example.com'] + $base) === null, 'http:// link rejected');
$assert(GalleryItem::validateInput(['link_url' => '//evil.example.com/x'] + $base) === null, 'Protocol-relative link rejected');
$assert(GalleryItem::validateInput(['link_url' => 'data:text/html,hi'] + $base) === null, 'data: link rejected');
$assert(GalleryItem::validateInput(['name' => '   '] + $base) === null, 'Blank name rejected');
$assert(GalleryItem::validateInput(['title' => ''] + $base) === null, 'Empty title rejected');
$assert(GalleryItem::validateInput(['description' => ''] + $base) === null, 'Empty description rejected');
$assert(GalleryItem::validateInput(['application_id' => 'not-a-uuid'] + $base) === null, 'Invalid application UUID rejected');

// 3. Binary image validation (real 1x1 PNG accepted; PHP/SVG/text rejected).
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$assert(is_string($png), 'Fixture PNG decoded');
$img = GalleryItem::validateImageBytes($png);
$assert($img !== null && $img['mime'] === 'image/png' && strlen($img['etag']) === 64, 'Real PNG accepted');
$assert(GalleryItem::validateImageBytes('<?php echo "evil"; ?>') === null, 'PHP payload rejected');
$assert(GalleryItem::validateImageBytes('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>') === null, 'SVG payload rejected');
$assert(GalleryItem::validateImageBytes('') === null, 'Empty payload rejected');

// 4. Routing & POST allowlist.
$assert(GalleryController::route('/en/gallery') === ['en', 'public', null], 'EN public gallery route');
$assert(GalleryController::route('/de/gallery') === ['de', 'public', null], 'DE public gallery route');
$assert(GalleryController::route('/media/gallery/42') === ['en', 'media', 42], 'Media route');
$assert(GalleryController::route('/media/gallery/0') === null, 'Zero media ID rejected');
$assert(GalleryController::route('/en/admin/gallery') === ['en', 'admin_list', null], 'Admin gallery list route');
$assert(GalleryController::route('/en/admin/gallery/create') === ['en', 'admin_create', null], 'Admin gallery create route');
$assert(GalleryController::route('/de/admin/gallery/7/edit') === ['de', 'admin_edit', 7], 'Admin gallery edit route');
$assert(GalleryController::route('/en/admin/gallery/7/delete') === ['en', 'admin_delete', 7], 'Admin gallery delete route');
$assert(GalleryController::allowsPost('/en/admin/gallery/create') === true, 'POST allowed on create');
$assert(GalleryController::allowsPost('/en/admin/gallery/7/edit') === true, 'POST allowed on edit');
$assert(GalleryController::allowsPost('/en/admin/gallery/7/delete') === true, 'POST allowed on delete');
$assert(GalleryController::allowsPost('/en/gallery') === false, 'POST denied on public gallery');
$assert(GalleryController::allowsPost('/media/gallery/7') === false, 'POST denied on media');

// 5. Phase 06 (PERF-04 & SEC-03): RFC 9110 If-None-Match matching & defense-in-depth security headers
$etag = str_repeat('a', 64);
$assert(\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($etag, '"' . $etag . '"') === true, 'Strong ETag matches');
$assert(\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($etag, 'W/"' . $etag . '"') === true, 'Weak ETag matches');
$assert(\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($etag, '"other", W/"' . $etag . '"') === true, 'Comma-separated list matches');
$assert(\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($etag, '*') === true, 'Wildcard If-None-Match matches');
$assert(\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($etag, '"different"') === false, 'Mismatched ETag rejected');
$assert(\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($etag, '') === false, 'Empty header rejected');

$headers = \Fonitas\Platform\Website\HttpCache::securityHeaders();
$assert(($headers['X-Content-Type-Options'] ?? '') === 'nosniff', 'nosniff header present');
$assert(($headers['X-Frame-Options'] ?? '') === 'DENY', 'X-Frame-Options DENY present');
$assert(($headers['Referrer-Policy'] ?? '') === 'no-referrer', 'Referrer-Policy no-referrer present');
$assert(str_contains($headers['Content-Security-Policy'] ?? '', "object-src 'none'"), 'CSP header present');

// 6. Phase 06 (PERF-04): Zero-BLOB metadata queries (findImageMeta / loadLogoMeta)
$sqlite = new PDO('sqlite::memory:');
$sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sqlite->exec('CREATE TABLE gallery_items (id INTEGER PRIMARY KEY, image_mime TEXT NOT NULL, image_etag TEXT NOT NULL, is_published INTEGER NOT NULL)');
$sqlite->exec("INSERT INTO gallery_items (id, image_mime, image_etag, is_published) VALUES (5, 'image/png', '{$etag}', 1), (6, 'image/png', '{$etag}', 0)");
$galleryRepo = new \Fonitas\Platform\Gallery\GalleryRepository($sqlite);
$metaPub = $galleryRepo->findImageMeta(5, false);
$assert($metaPub !== null && $metaPub['etag'] === $etag && $metaPub['published'] === true && !array_key_exists('data', $metaPub), 'findImageMeta works without touching image_data column');
$assert($galleryRepo->findImageMeta(6, false) === null, 'findImageMeta hides unpublished items for non-owners');
$assert($galleryRepo->findImageMeta(6, true) !== null, 'findImageMeta returns unpublished items for owners');

$sqlite->exec('CREATE TABLE admin_site_settings (id INTEGER PRIMARY KEY, logo_mime TEXT NULL, logo_etag TEXT NULL)');
$sqlite->exec("INSERT INTO admin_site_settings (id, logo_mime, logo_etag) VALUES (1, 'image/webp', '{$etag}')");
$siteRepo = new \Fonitas\Platform\Administration\SiteSettingsRepository($sqlite);
$logoMeta = $siteRepo->loadLogoMeta();
$assert($logoMeta !== null && $logoMeta['mime'] === 'image/webp' && $logoMeta['etag'] === $etag && !array_key_exists('data', $logoMeta), 'loadLogoMeta works without touching logo_data column');

echo "Gallery unit tests passed.\n";
