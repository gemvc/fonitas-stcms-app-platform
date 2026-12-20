<?php

declare(strict_types=1);

use Fonitas\Platform\Administration\AdminController;
use Fonitas\Platform\Cms\CmsController;
use Fonitas\Platform\Cms\CmsPage;
use Fonitas\Platform\Contact\ContactController;
use Fonitas\Platform\Contact\ContactMessage;
use Fonitas\Platform\Help\HelpArticle;
use Fonitas\Platform\Help\HelpController;

require dirname(__DIR__) . '/vendor/autoload.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

// 1. HelpArticle validation & routing.
$help = HelpArticle::validateInput([
    'slug' => '  Activate-License ',
    'category' => 'Licensing',
    'title_en' => 'How to activate your license',
    'body_en' => 'Paste your signed purchase link into My Licenses.',
    'title_de' => 'Lizenz aktivieren',
    'body_de' => 'Fügen Sie Ihren signierten Link ein.',
    'sort_order' => '5',
    'is_published' => '1',
]);
$assert($help !== null && $help['slug'] === 'activate-license', 'Valid help article normalized');
$assert(HelpArticle::validateInput(['slug' => '../evil'] + $help) === null, 'Traversal slug rejected');
$assert(HelpArticle::validateInput(['slug' => 'a'] + $help) === null, '1-char slug rejected');
$assert(HelpController::route('/en/help') === ['en', 'public_list', null], 'Help public list route');
$assert(HelpController::route('/de/help/activate-license') === ['de', 'public_view', 'activate-license'], 'Help public view route');
$assert(HelpController::route('/en/admin/help/create') === ['en', 'admin_create', null], 'Help admin create route');
$assert(HelpController::allowsPost('/en/admin/help/create') === true, 'Help POST create allowed');
$assert(HelpController::allowsPost('/en/help') === false, 'Help public POST denied');

// 2. ContactMessage validation & routing.
$contact = ContactMessage::validateInput([
    'sender_name' => '  Jane Doe ',
    'sender_email' => 'Jane@Example.Test',
    'subject' => 'Pre-sales inquiry',
    'message' => 'Hello, do you offer volume discounts for teams?',
]);
$assert($contact !== null && $contact['sender_email'] === 'jane@example.test', 'Valid contact normalized');
$assert(ContactMessage::validateInput(['sender_email' => 'bad'] + $contact) === null, 'Invalid contact email rejected');
$assert(ContactMessage::validateInput(['message' => 'Short'] + $contact) === null, 'Too-short contact message rejected');
$assert(ContactController::route('/en/contact') === ['en', 'public', null], 'Contact public route');
$assert(ContactController::route('/de/admin/messages') === ['de', 'admin_list', null], 'Contact admin inbox route');
$assert(ContactController::allowsPost('/en/contact') === true, 'Contact public POST allowed');
$assert(ContactController::allowsPost('/en/admin/messages/5/status') === true, 'Contact admin status POST allowed');
$assert(ContactController::allowsPost('/en/admin/messages') === false, 'Contact admin list POST denied');

// 3. CmsPage validation & routing + Brand Logo route.
$page = CmsPage::validateInput([
    'slug' => 'impressum',
    'title_en' => 'Legal Notice',
    'body_en' => 'Company legal information.',
    'title_de' => 'Impressum',
    'body_de' => 'Angaben gemäß § 5 TMG.',
    'show_in_footer' => '1',
    'is_published' => '1',
]);
$assert($page !== null && $page['slug'] === 'impressum' && $page['show_in_footer'] === true, 'Valid CMS page accepted');
$assert(CmsPage::validateInput(['slug' => 'bad_slug'] + $page) === null, 'Underscore slug rejected');
$assert(CmsController::route('/de/p/impressum') === ['de', 'public_view', 'impressum'], 'CMS public page route');
$assert(CmsController::route('/en/admin/pages') === ['en', 'admin_list', null], 'CMS admin list route');
$assert(CmsController::allowsPost('/en/admin/pages/create') === true, 'CMS admin create POST allowed');
$assert(CmsController::allowsPost('/en/p/impressum') === false, 'CMS public POST denied');
$assert(AdminController::route('/media/brand/logo') === ['en', 'brand_logo'], 'Brand logo media route');

echo "Help, Contact, CMS, and Logo unit tests passed.\n";
