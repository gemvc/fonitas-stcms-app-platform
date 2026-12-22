<?php

declare(strict_types=1);

namespace Fonitas\Platform\Cms;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Identity\Account;
use Fonitas\Platform\Identity\AccountRepository;
use Fonitas\Platform\Identity\LocalSession;
use Fonitas\Platform\Identity\Role;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\Application;
use Gemvc\Stcms\Core\Request;
use Gemvc\Stcms\Core\Response;
use PDO;
use Throwable;

/** Public custom page viewer (/{lang}/p/{slug}) and Owner Admin CMS page management. */
final class CmsController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string, 2: ?string}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/p/([a-z0-9]+(?:-[a-z0-9]+)*)$#D', $path, $parts)) {
            return [$parts[1], 'public_view', $parts[2]];
        }
        if (preg_match('#^/(en|de)/admin/pages$#D', $path, $parts)) {
            return [$parts[1], 'admin_list', null];
        }
        if (preg_match('#^/(en|de)/admin/pages/create$#D', $path, $parts)) {
            return [$parts[1], 'admin_create', null];
        }
        if (preg_match('#^/(en|de)/admin/pages/([1-9][0-9]*)/(edit|delete)$#D', $path, $parts)) {
            return [$parts[1], 'admin_' . $parts[3], $parts[2]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $route = self::route($path);
        return $route !== null && in_array($route[1], ['admin_create', 'admin_edit', 'admin_delete'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?string $param = null): Response
    {
        $method = $request->getMethod();
        $postOnly = in_array($action, ['admin_create', 'admin_delete'], true);
        $postAllowed = $postOnly || $action === 'admin_edit';
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)
            || ($postOnly && $method !== 'POST')
            || ($method === 'POST' && !$postAllowed)) {
            return new Response('Method not allowed', 405, ['Allow' => $postOnly ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Pages unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('CMS pages unavailable: ' . get_class($e));
            return new Response('Pages unavailable', 503);
        }

        $repo = new CmsPageRepository($pdo);
        $site = SiteSettingsRepository::loadForView($lang, $pdo);

        if ($action === 'public_view') {
            $page = $param !== null ? $repo->findPublishedBySlug($param) : null;
            if ($page === null) {
                return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
            }
            $content = $app->getTemplateEngine()->render('cms/public.twig', [
                'lang' => $lang,
                'site' => $site,
                'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
                'page' => $page->forView($lang),
            ]);
            return $this->html($content, 200);
        }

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

        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
            if ($action === 'admin_create') {
                $data = CmsPage::validateInput($_POST);
                if ($data === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'invalid', 'error', 422);
                }
                if ($repo->create($data, $account->id) === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'duplicate_slug', 'error', 422);
                }
                return $this->renderAdmin($app, $lang, $account, SiteSettingsRepository::loadForView($lang, $pdo), $repo, $pdo, null, 'created', 'success', 200);
            }
            if ($action === 'admin_edit') {
                $id = (int) $param;
                $existing = $repo->find($id);
                if ($existing === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'not_found', 'error', 404);
                }
                $data = CmsPage::validateInput($_POST);
                if ($data === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $existing, 'invalid', 'error', 422);
                }
                if (!$repo->update($id, $data, $account->id)) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $existing, 'duplicate_slug', 'error', 422);
                }
                return $this->renderAdmin($app, $lang, $account, SiteSettingsRepository::loadForView($lang, $pdo), $repo, $pdo, null, 'updated', 'success', 200);
            }
            if ($action === 'admin_delete') {
                $deleted = $repo->delete((int) $param);
                return $this->renderAdmin($app, $lang, $account, SiteSettingsRepository::loadForView($lang, $pdo), $repo, $pdo, null, $deleted ? 'deleted' : 'not_found', $deleted ? 'success' : 'error', $deleted ? 200 : 404);
            }
        }

        if ($action === 'admin_edit') {
            $editing = $repo->find((int) $param);
            if ($editing === null) {
                return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'not_found', 'error', 404);
            }
            return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $editing);
        }

        return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo);
    }

    /** @param array<string, mixed> $site */
    private function renderAdmin(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        CmsPageRepository $repo,
        PDO $pdo,
        ?CmsPage $editing = null,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $pages = array_map(static fn (CmsPage $p): array => $p->forView($lang), $repo->listAll());
        $content = $app->getTemplateEngine()->render('cms/admin.twig', [
            'lang' => $lang,
            'section' => 'pages',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
            'pages' => $pages,
            'editing' => $editing?->forView($lang),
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
