<?php

declare(strict_types=1);

use Fonitas\Platform\Support\SupportController;
use Fonitas\Platform\Support\Ticket;

require dirname(__DIR__) . '/vendor/autoload.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

// 1. Ticket creation validation.
$valid = Ticket::validateCreate([
    'subject' => '  License activation issue  ',
    'priority' => 'high',
    'application_id' => '11111111-1111-4111-8111-111111111111',
    'message' => "Hello,\nMy desktop key says expired.",
]);
$assert($valid !== null, 'Valid ticket accepted');
$assert($valid['subject'] === 'License activation issue', 'Subject trimmed');
$assert($valid['priority'] === 'high', 'Priority preserved');
$assert($valid['application_id'] === '11111111-1111-4111-8111-111111111111', 'App UUID preserved');

$noApp = Ticket::validateCreate([
    'subject' => 'Billing question',
    'priority' => 'low',
    'application_id' => '',
    'message' => 'Where can I download my invoice?',
]);
$assert($noApp !== null && $noApp['application_id'] === null, 'Empty optional app ID accepted');

// 2. Reject invalid inputs fail-closed.
$base = [
    'subject' => 'Valid subject',
    'priority' => 'normal',
    'message' => 'Valid message body.',
];
$assert(Ticket::validateCreate(['subject' => 'Hi'] + $base) === null, 'Too-short subject rejected');
$assert(Ticket::validateCreate(['priority' => 'urgent'] + $base) === null, 'Unknown priority rejected');
$assert(Ticket::validateCreate(['message' => 'Hi'] + $base) === null, 'Too-short message rejected');
$assert(Ticket::validateCreate(['application_id' => 'not-uuid'] + $base) === null, 'Invalid app UUID rejected');
$assert(Ticket::validateReply('OK') === 'OK', 'Valid reply accepted');
$assert(Ticket::validateReply(' ') === null, 'Blank reply rejected');
$assert(Ticket::validateStatus('answered') === 'answered', 'Valid status accepted');
$assert(Ticket::validateStatus('deleted') === null, 'Invalid status rejected');

// 3. Routing & POST allowlist.
$assert(SupportController::route('/en/account/tickets') === ['en', 'customer_list', null], 'Customer list route');
$assert(SupportController::route('/de/account/tickets/create') === ['de', 'customer_create', null], 'Customer create route');
$assert(SupportController::route('/en/account/tickets/15') === ['en', 'customer_view', 15], 'Customer view route');
$assert(SupportController::route('/en/account/tickets/15/reply') === ['en', 'customer_reply', 15], 'Customer reply route');
$assert(SupportController::route('/en/account/tickets/15/close') === ['en', 'customer_close', 15], 'Customer close route');
$assert(SupportController::route('/en/admin/tickets') === ['en', 'admin_list', null], 'Admin list route');
$assert(SupportController::route('/de/admin/tickets/15') === ['de', 'admin_view', 15], 'Admin view route');
$assert(SupportController::route('/en/admin/tickets/15/reply') === ['en', 'admin_reply', 15], 'Admin reply route');
$assert(SupportController::route('/en/admin/tickets/15/status') === ['en', 'admin_status', 15], 'Admin status route');
$assert(SupportController::route('/en/admin/tickets/15/assign') === ['en', 'admin_assign', 15], 'Admin assign route');
$assert(SupportController::route('/en/admin/staff') === ['en', 'staff_list', null], 'Staff list route');
$assert(SupportController::route('/de/admin/staff/add') === ['de', 'staff_add', null], 'Staff add route');
$assert(SupportController::route('/en/admin/staff/remove') === ['en', 'staff_remove', null], 'Staff remove route');
$assert(SupportController::route('/en/account/tickets/0') === null, 'Zero ticket ID rejected');
$assert(SupportController::route('/en/admin/tickets/abc') === null, 'Non-numeric ticket ID rejected');

$assert(SupportController::allowsPost('/en/account/tickets/create') === true, 'POST allowed on create');
$assert(SupportController::allowsPost('/en/account/tickets/5/reply') === true, 'POST allowed on customer reply');
$assert(SupportController::allowsPost('/en/account/tickets/5/close') === true, 'POST allowed on customer close');
$assert(SupportController::allowsPost('/en/admin/tickets/5/reply') === true, 'POST allowed on admin reply');
$assert(SupportController::allowsPost('/en/admin/tickets/5/status') === true, 'POST allowed on admin status');
$assert(SupportController::allowsPost('/en/admin/tickets/5/assign') === true, 'POST allowed on admin assign');
$assert(SupportController::allowsPost('/en/admin/staff/add') === true, 'POST allowed on staff add');
$assert(SupportController::allowsPost('/en/admin/staff/remove') === true, 'POST allowed on staff remove');
$assert(SupportController::allowsPost('/en/admin/staff') === false, 'POST denied on staff list');
$assert(SupportController::allowsPost('/en/account/tickets') === false, 'POST denied on customer list');
$assert(SupportController::allowsPost('/en/admin/tickets') === false, 'POST denied on admin list');

$controllerSource = file_get_contents(dirname(__DIR__) . '/src/Support/SupportController.php');
$assert(is_string($controllerSource) && str_contains($controllerSource, 'listForAdmin($filterStatus, $filterAssignee, $account->id, 150, $principal->allowedSupportApplicationIds())'), 'Admin ticket queue passes app scope as the fifth listForAdmin argument');

echo "Support unit tests passed.\n";
