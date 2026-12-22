<?php

declare(strict_types=1);

namespace Fonitas\Platform\Contact;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Identity\Account;
use Fonitas\Platform\Identity\AccountRepository;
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

/** Public contact form with anti-spam honeypot & rate limiting, plus Owner Admin message inbox. */
final class ContactController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string, 2: ?int}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/contact$#D', $path, $parts)) {
            return [$parts[1], 'public', null];
        }
        if (preg_match('#^/(en|de)/admin/messages$#D', $path, $parts)) {
            return [$parts[1], 'admin_list', null];
        }
        if (preg_match('#^/(en|de)/admin/messages/([1-9][0-9]*)/(status|delete)$#D', $path, $parts)) {
            return [$parts[1], 'admin_' . $parts[3], (int) $parts[2]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $route = self::route($path);
        return $route !== null && in_array($route[1], ['public', 'admin_status', 'admin_delete'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?int $messageId = null): Response
    {
        $method = $request->getMethod();
        $postOnly = in_array($action, ['admin_status', 'admin_delete'], true);
        $postAllowed = $postOnly || $action === 'public';
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)
            || ($postOnly && $method !== 'POST')
            || ($method === 'POST' && !$postAllowed)) {
            return new Response('Method not allowed', 405, ['Allow' => $postOnly ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Contact unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Contact unavailable: ' . get_class($e));
            return new Response('Contact unavailable', 503);
        }

        $repo = new ContactRepository($pdo);
        $site = SiteSettingsRepository::loadForView($lang, $pdo);

        if ($action === 'public') {
            if ($method !== 'POST') {
                return $this->renderPublic($app, $lang, $site, $pdo);
            }
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
            // Silent honeypot trap: bots filling the hidden website field receive a normal thank-you without persistence.
            if (is_string($_POST['website'] ?? null) && trim($_POST['website']) !== '') {
                return $this->renderPublic($app, $lang, $site, $pdo, 'sent', 'success', 200);
            }
            if (!(new RateLimiter($pdo))->allow('contact_form')) {
                return $this->renderPublic($app, $lang, $site, $pdo, 'rate', 'error', 429);
            }
            $data = ContactMessage::validateInput($_POST);
            if ($data === null) {
                return $this->renderPublic($app, $lang, $site, $pdo, 'invalid', 'error', 422);
            }
            $newId = $repo->create($data, $lang);
            $mailQueue = new ContactMailQueue($pdo);
            $supportEmail = $site['support_email'] ?? null;
            if (is_string($supportEmail) && $supportEmail !== '') {
                $mailQueue->enqueue($newId, $supportEmail, $lang);
            } else {
                foreach ($repo->ownerEmails() as $ownerEmail) {
                    $mailQueue->enqueue($newId, $ownerEmail, $lang);
                }
            }
            return $this->renderPublic($app, $lang, $site, $pdo, 'sent', 'success', 200);
        }

        // Owner-only inbox routes
        $account = (new LocalSession($app->getAuthSession(), new AccountRepository($pdo)))->current();
        if ($account === null) {
            return $this->redirect($lang, 'auth/login');
        }
        if ($account->role !== Role::Owner) {
            $content = $app->getTemplateEngine()->render('identity/form.twig', [
                'lang' => $lang,
                'action' => 'account',
                'csrf' => $app->getCsrfToken(),
                'notice' => 'forbidden',
                'account' => $account->forView(),
                'site' => $site,
                'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
            ]);
            return $this->html($content, 403);
        }

        $rawStatus = $request->getQuery()['status'] ?? null;
        $filterStatus = is_string($rawStatus) && in_array($rawStatus, ContactMessage::STATUSES, true) ? $rawStatus : null;

        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
            if ($action === 'admin_status') {
                $status = ContactMessage::validateStatus($_POST['status'] ?? null);
                if ($status === null || !$repo->updateStatus((int) $messageId, $status)) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $filterStatus, 'invalid_status', 'error', 422);
                }
                return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $filterStatus, 'status_updated', 'success', 200);
            }
            if ($action === 'admin_delete') {
                $deleted = $repo->delete((int) $messageId);
                return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $filterStatus, $deleted ? 'deleted' : 'not_found', $deleted ? 'success' : 'error', $deleted ? 200 : 404);
            }
        }

        return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $filterStatus);
    }

    /** @param array<string, mixed> $site */
    private function renderPublic(
        Application $app,
        string $lang,
        array $site,
        PDO $pdo,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $content = $app->getTemplateEngine()->render('contact/public.twig', [
            'lang' => $lang,
            'csrf' => $app->getCsrfToken(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]);
        return $this->html($content, $status);
    }

    /** @param array<string, mixed> $site */
    private function renderAdmin(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        ContactRepository $repo,
        PDO $pdo,
        ?string $filterStatus,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $messages = array_map(static fn (ContactMessage $m): array => $m->forView(), $repo->listAll($filterStatus));
        $content = $app->getTemplateEngine()->render('contact/admin.twig', [
            'lang' => $lang,
            'section' => 'messages',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
            'messages' => $messages,
            'counts' => $repo->statusCounts(),
            'filter_status' => $filterStatus,
            'statuses' => ContactMessage::STATUSES,
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]);
        return $this->html($content, $status);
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
