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

echo "Gallery unit tests passed.\n";
