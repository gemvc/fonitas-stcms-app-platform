<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\FonitasIntegration\BindingStore;
use Fonitas\Platform\FonitasIntegration\RemoteConfig;
use Fonitas\Platform\Identity\Account;
use Fonitas\Platform\Identity\AccountRepository;
use Fonitas\Platform\Identity\Credentials;
use Fonitas\Platform\Identity\LocalSession;
use Fonitas\Platform\Identity\RateLimiter;
use Fonitas\Platform\Identity\Role;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\Application;
use Gemvc\Stcms\Core\Request;
use Gemvc\Stcms\Core\Response;
use PDO;
use Throwable;

/** Customer support portal, staff ticket queue, ticket assignment/analytics, and Owner staff management. */
final class SupportController
{
    private ?PDO $requestPdo = null;

    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string, 2: ?int}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/account/tickets$#D', $path, $parts)) {
            return [$parts[1], 'customer_list', null];
        }
        if (preg_match('#^/(en|de)/account/tickets/create$#D', $path, $parts)) {
            return [$parts[1], 'customer_create', null];
        }
        if (preg_match('#^/(en|de)/account/tickets/([1-9][0-9]*)$#D', $path, $parts)) {
            return [$parts[1], 'customer_view', (int) $parts[2]];
        }
        if (preg_match('#^/(en|de)/account/tickets/([1-9][0-9]*)/(reply|close)$#D', $path, $parts)) {
            return [$parts[1], 'customer_' . $parts[3], (int) $parts[2]];
        }
        if (preg_match('#^/(en|de)/admin/tickets$#D', $path, $parts)) {
            return [$parts[1], 'admin_list', null];
        }
        if (preg_match('#^/(en|de)/admin/tickets/([1-9][0-9]*)$#D', $path, $parts)) {
            return [$parts[1], 'admin_view', (int) $parts[2]];
        }
        if (preg_match('#^/(en|de)/admin/tickets/([1-9][0-9]*)/(reply|status|assign)$#D', $path, $parts)) {
            return [$parts[1], 'admin_' . $parts[3], (int) $parts[2]];
        }
        if (preg_match('#^/(en|de)/admin/staff$#D', $path, $parts)) {
            return [$parts[1], 'staff_list', null];
        }
        if (preg_match('#^/(en|de)/admin/staff/(add|remove)$#D', $path, $parts)) {
            return [$parts[1], 'staff_' . $parts[2], null];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $route = self::route($path);
        return $route !== null && in_array($route[1], [
            'customer_create',
            'customer_reply',
            'customer_close',
            'admin_reply',
            'admin_status',
            'admin_assign',
            'staff_add',
            'staff_remove',
        ], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?int $ticketId = null): Response
    {
        $method = $request->getMethod();
        $isPostAction = in_array($action, [
            'customer_create',
            'customer_reply',
            'customer_close',
            'admin_reply',
            'admin_status',
            'admin_assign',
            'staff_add',
            'staff_remove',
        ], true);
        if ($isPostAction ? $method !== 'POST' : !in_array($method, ['GET', 'HEAD'], true)) {
            return new Response('Method not allowed', 405, ['Allow' => $isPostAction ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            $this->requestPdo = $pdo;
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Support unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Support unavailable: ' . get_class($e));
            return new Response('Support unavailable', 503);
        }

        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $isStaffManagement = str_starts_with($action, 'staff_');
        $isAdminQueue = str_starts_with($action, 'admin_');
        $principal = null;

        if ($isStaffManagement || $isAdminQueue) {
            $capability = $isStaffManagement ? 'system' : 'support_queue';
            $auth = \Fonitas\Platform\PanelAuth\PanelAuthContext::authorize($this->root, $app, $pdo, $capability);
            if ($auth['principal'] === null && $auth['account'] === null) {
                return \Fonitas\Platform\PanelAuth\PanelAuthContext::staffLoginRedirect($lang);
            }
            if (!$auth['allowed'] || $auth['principal'] === null) {
                return \Fonitas\Platform\PanelAuth\PanelAuthContext::forbiddenResponse($app, $lang, $this->root, $pdo, $site, $auth['account'], $auth['principal']);
            }
            $principal = $auth['principal'];
            $account = $auth['account'] ?? $principal->toCompatAccount();
        } else {
            $session = new LocalSession($app->getAuthSession(), new AccountRepository($pdo));
            $account = $session->current();
            if ($account === null) {
                return $this->redirect($lang, 'auth/login');
            }
        }

        if ($isPostAction) {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
        }

        $repo = new TicketRepository($pdo);
        $staffRepo = new SupportStaffRepository($pdo);
        $mailQueue = new SupportMailQueue($pdo);
        $rate = new RateLimiter($pdo);

        if ($isStaffManagement) {
            return $this->handleStaff($app, $lang, $action, $account, $site, $repo, $staffRepo);
        }
        if ($isAdminQueue && $principal !== null) {
            return $this->handleAdmin($request, $app, $lang, $action, $ticketId, $account, $principal, $site, $repo, $staffRepo, $mailQueue);
        }
        return $this->handleCustomer($app, $lang, $action, $ticketId, $account, $site, $repo, $mailQueue, $rate);
    }

    /** @param array<string, string|null> $site */
    private function handleStaff(
        Application $app,
        string $lang,
        string $action,
        Account $account,
        array $site,
        TicketRepository $repo,
        SupportStaffRepository $staffRepo,
    ): Response {
        if ($action === 'staff_add') {
            $email = Credentials::email($_POST['email'] ?? null);
            if ($email === null || !$staffRepo->addSupportStaff($email)) {
                return $this->renderStaff($app, $lang, $account, $site, $repo, $staffRepo, 'staff_add_failed', 'error', 422);
            }
            return $this->renderStaff($app, $lang, $account, $site, $repo, $staffRepo, 'staff_added', 'success', 200);
        }

        if ($action === 'staff_remove') {
            $rawId = $_POST['user_id'] ?? null;
            $userId = is_string($rawId) && ctype_digit($rawId) ? (int) $rawId : 0;
            if (!$staffRepo->removeSupportStaff($userId)) {
                return $this->renderStaff($app, $lang, $account, $site, $repo, $staffRepo, 'staff_remove_failed', 'error', 422);
            }
            return $this->renderStaff($app, $lang, $account, $site, $repo, $staffRepo, 'staff_removed', 'success', 200);
        }

        return $this->renderStaff($app, $lang, $account, $site, $repo, $staffRepo);
    }

    /** @param array<string, string|null> $site */
    private function handleCustomer(
        Application $app,
        string $lang,
        string $action,
        ?int $ticketId,
        Account $account,
        array $site,
        TicketRepository $repo,
        SupportMailQueue $mailQueue,
        RateLimiter $rate,
    ): Response {
        if ($action === 'customer_create') {
            if (!$rate->allow('support_ticket', $account->email)) {
                return $this->renderCustomer($app, $lang, $account, $site, $repo, null, 'rate', 'error', 429);
            }
            $data = Ticket::validateCreate($_POST);
            if ($data === null) {
                return $this->renderCustomer($app, $lang, $account, $site, $repo, null, 'invalid_ticket', 'error', 422);
            }
            $newId = $repo->create($account->id, $lang, $data);
            $this->notifyStaff($mailQueue, $repo, $site, $newId, $lang, 'ticket_created');
            return $this->redirect($lang, 'account/tickets/' . $newId);
        }

        if ($action === 'customer_list') {
            return $this->renderCustomer($app, $lang, $account, $site, $repo);
        }

        $ticket = $repo->findForCustomer((int) $ticketId, $account->id);
        if ($ticket === null) {
            return $this->renderCustomer($app, $lang, $account, $site, $repo, null, 'not_found', 'error', 404);
        }

        if ($action === 'customer_reply') {
            if (!$rate->allow('support_reply', $account->email)) {
                return $this->renderCustomer($app, $lang, $account, $site, $repo, $ticket, 'rate', 'error', 429);
            }
            $body = Ticket::validateReply($_POST['message'] ?? null);
            if ($body === null) {
                return $this->renderCustomer($app, $lang, $account, $site, $repo, $ticket, 'invalid_reply', 'error', 422);
            }
            if (!$repo->addReply($ticket->id, $account->id, Role::Customer, $body)) {
                return $this->renderCustomer($app, $lang, $account, $site, $repo, $ticket, 'ticket_closed', 'error', 409);
            }
            $this->notifyStaff($mailQueue, $repo, $site, $ticket->id, $lang, 'customer_replied', $ticket->assignedEmail);
            $refreshed = $repo->findForCustomer($ticket->id, $account->id);
            return $this->renderCustomer($app, $lang, $account, $site, $repo, $refreshed, 'reply_sent', 'success', 200);
        }

        if ($action === 'customer_close') {
            $repo->updateStatus($ticket->id, 'closed');
            $refreshed = $repo->findForCustomer($ticket->id, $account->id);
            return $this->renderCustomer($app, $lang, $account, $site, $repo, $refreshed, 'closed', 'success', 200);
        }

        return $this->renderCustomer($app, $lang, $account, $site, $repo, $ticket);
    }

    /** @param array<string, string|null> $site */
    private function handleAdmin(
        Request $request,
        Application $app,
        string $lang,
        string $action,
        ?int $ticketId,
        Account $account,
        \Fonitas\Platform\PanelAuth\PanelPrincipal $principal,
        array $site,
        TicketRepository $repo,
        SupportStaffRepository $staffRepo,
        SupportMailQueue $mailQueue,
    ): Response {
        $query = $request->getQuery();
        $rawStatus = $query['status'] ?? null;
        $filterStatus = is_string($rawStatus) && in_array($rawStatus, Ticket::STATUSES, true) ? $rawStatus : null;
        $rawAssignee = $query['assignee'] ?? null;
        $filterAssignee = is_string($rawAssignee) && ($rawAssignee === 'unassigned' || $rawAssignee === 'me' || ctype_digit($rawAssignee))
            ? $rawAssignee
            : null;

        if ($action === 'admin_list') {
            return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee);
        }

        $ticket = $repo->findById((int) $ticketId);
        if ($ticket === null || !$principal->canManageSupport($ticket->applicationId)) {
            return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, null, 'not_found', 'error', 404);
        }

        if ($action === 'admin_reply') {
            $body = Ticket::validateReply($_POST['message'] ?? null);
            if ($body === null) {
                return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $ticket, 'invalid_reply', 'error', 422);
            }
            if (!$repo->addReply($ticket->id, $account->id, $principal->isAdmin() ? Role::Owner : Role::Support, $body)) {
                return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $ticket, 'ticket_closed', 'error', 409);
            }
            $mailQueue->enqueue($ticket->id, $ticket->customerEmail, $ticket->language, 'owner_replied');
            $refreshed = $repo->findById($ticket->id);
            return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $refreshed, 'reply_sent', 'success', 200);
        }

        if ($action === 'admin_status') {
            $status = Ticket::validateStatus($_POST['status'] ?? null);
            if ($status === null) {
                return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $ticket, 'invalid_status', 'error', 422);
            }
            $repo->updateStatus($ticket->id, $status);
            $refreshed = $repo->findById($ticket->id);
            return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $refreshed, 'status_updated', 'success', 200);
        }

        if ($action === 'admin_assign') {
            $rawAgent = is_string($_POST['assigned_to'] ?? null) ? trim($_POST['assigned_to']) : '';
            if ($rawAgent === '') {
                $repo->assignTicket($ticket->id, null);
                $refreshed = $repo->findById($ticket->id);
                return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $refreshed, 'assigned_updated', 'success', 200);
            }
            $agentId = ctype_digit($rawAgent) ? (int) $rawAgent : 0;
            if (!$staffRepo->isAssignableAgent($agentId)) {
                return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $ticket, 'invalid_assignee', 'error', 422);
            }
            $repo->assignTicket($ticket->id, $agentId);
            $refreshed = $repo->findById($ticket->id);
            return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $refreshed, 'assigned_updated', 'success', 200);
        }

        return $this->renderAdmin($app, $lang, $account, $principal, $site, $repo, $staffRepo, $filterStatus, $filterAssignee, $ticket);
    }

    /** @param array<string, string|null> $site */
    private function notifyStaff(
        SupportMailQueue $mailQueue,
        TicketRepository $repo,
        array $site,
        int $ticketId,
        string $language,
        string $eventType,
        ?string $assignedEmail = null,
    ): void {
        if ($assignedEmail !== null && $assignedEmail !== '') {
            $mailQueue->enqueue($ticketId, $assignedEmail, $language, $eventType);
            return;
        }
        $supportEmail = $site['support_email'] ?? null;
        if (is_string($supportEmail) && $supportEmail !== '') {
            $mailQueue->enqueue($ticketId, $supportEmail, $language, $eventType);
            return;
        }
        foreach ($repo->staffNotificationEmails() as $email) {
            $mailQueue->enqueue($ticketId, $email, $language, $eventType);
        }
    }

    /** @param array<string, string|null> $site */
    private function renderCustomer(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        TicketRepository $repo,
        ?Ticket $activeTicket = null,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $tickets = array_map(static fn (Ticket $t): array => $t->forView(), $repo->listForCustomer($account->id));
        $messages = $activeTicket !== null
            ? array_map(static fn (TicketMessage $m): array => $m->forView(), $repo->messages($activeTicket->id))
            : [];
        $content = $app->getTemplateEngine()->render('support/customer.twig', [
            'lang' => $lang,
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $this->requestPdo),
            'tickets' => $tickets,
            'ticket' => $activeTicket?->forView(),
            'messages' => $messages,
            'applications' => $this->boundApplications(),
            'priorities' => Ticket::PRIORITIES,
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]);
        return $this->html($content, $status);
    }

    /** @param array<string, string|null> $site */
    private function renderAdmin(
        Application $app,
        string $lang,
        Account $account,
        \Fonitas\Platform\PanelAuth\PanelPrincipal $principal,
        array $site,
        TicketRepository $repo,
        SupportStaffRepository $staffRepo,
        ?string $filterStatus,
        ?string $filterAssignee,
        ?Ticket $activeTicket = null,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $tickets = array_map(
            static fn (Ticket $t): array => $t->forView(),
            $repo->listForAdmin($filterStatus, $filterAssignee, $account->id, 150, $principal->allowedSupportApplicationIds())
        );
        $messages = $activeTicket !== null
            ? array_map(static fn (TicketMessage $m): array => $m->forView(), $repo->messages($activeTicket->id))
            : [];
        $content = $app->getTemplateEngine()->render('support/admin.twig', [
            'lang' => $lang,
            'section' => 'tickets',
            'csrf' => $app->getCsrfToken(),
            'account' => $principal->forView(),
            'is_owner' => $principal->isAdmin(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $this->requestPdo),
            'tickets' => $tickets,
            'ticket' => $activeTicket?->forView(),
            'messages' => $messages,
            'counts' => $repo->statusCounts(),
            'analytics' => $repo->analytics(),
            'agents' => $staffRepo->listAssignableAgents(),
            'filter_status' => $filterStatus,
            'filter_assignee' => $filterAssignee,
            'statuses' => Ticket::STATUSES,
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]);
        return $this->html($content, $status);
    }

    /** @param array<string, string|null> $site */
    private function renderStaff(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        TicketRepository $repo,
        SupportStaffRepository $staffRepo,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $content = $app->getTemplateEngine()->render('support/staff.twig', [
            'lang' => $lang,
            'section' => 'staff',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $this->requestPdo),
            'analytics' => $repo->analytics(),
            'staff' => $staffRepo->listStaffWithStats(),
            'eligible_customers' => $staffRepo->listEligibleCustomers(),
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]);
        return $this->html($content, $status);
    }

    /** @param array<string, string|null> $site */
    private function forbidden(Application $app, string $lang, Account $account, array $site): Response
    {
        $content = $app->getTemplateEngine()->render('identity/form.twig', [
            'lang' => $lang,
            'action' => 'account',
            'csrf' => $app->getCsrfToken(),
            'notice' => 'forbidden',
            'account' => $account->forView(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $this->requestPdo),
        ]);
        return $this->html($content, 403);
    }

    /** @return list<string> */
    private function boundApplications(): array
    {
        try {
            $config = RemoteConfig::load();
            $ids = [];
            foreach ((new BindingStore($this->root))->loadAll($config) as $binding) {
                $ids[] = $binding->applicationId;
            }
            return $ids;
        } catch (Throwable) {
            return [];
        }
    }

    private function html(string $content, int $status): Response
    {
        return new Response($content, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function redirect(string $lang, string $path): Response
    {
        return new Response('', 303, [
            'Location' => '/' . $lang . '/' . $path,
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
