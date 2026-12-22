<?php

declare(strict_types=1);

namespace Fonitas\Platform\Help;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\FonitasIntegration\BindingStore;
use Fonitas\Platform\FonitasIntegration\Identifiers;
use Fonitas\Platform\FonitasIntegration\RemoteConfig;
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

/** Public searchable Help/Docs center and Owner Admin article management. */
final class HelpController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string, 2: ?string}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/help$#D', $path, $parts)) {
            return [$parts[1], 'public_list', null];
        }
        if (preg_match('#^/(en|de)/help/([a-z0-9]+(?:-[a-z0-9]+)*)$#D', $path, $parts)) {
            return [$parts[1], 'public_view', $parts[2]];
        }
        if (preg_match('#^/(en|de)/admin/help$#D', $path, $parts)) {
            return [$parts[1], 'admin_list', null];
        }
        if (preg_match('#^/(en|de)/admin/help/create$#D', $path, $parts)) {
            return [$parts[1], 'admin_create', null];
        }
        if (preg_match('#^/(en|de)/admin/help/([1-9][0-9]*)/(edit|delete)$#D', $path, $parts)) {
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
                return new Response('Help center unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Help center unavailable: ' . get_class($e));
            return new Response('Help center unavailable', 503);
        }

        $repo = new HelpRepository($pdo);
        $site = SiteSettingsRepository::loadForView($lang, $pdo);

        if ($action === 'public_list') {
            $q = $request->getQuery();
            $search = is_string($q['q'] ?? null) ? trim(substr($q['q'], 0, 100)) : '';
            $cat = is_string($q['category'] ?? null) ? trim(substr($q['category'], 0, 60)) : '';
            $rawApp = $q['app'] ?? null;
            $filterApp = is_string($rawApp) && Identifiers::uuid($rawApp) ? $rawApp : null;
            $articles = array_map(
                static fn (HelpArticle $a): array => $a->forView($lang),
                $repo->listPublished($search !== '' ? $search : null, $cat !== '' ? $cat : null, $filterApp)
            );
            $content = $app->getTemplateEngine()->render('help/public.twig', [
                'lang' => $lang,
                'site' => $site,
                'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
                'articles' => $articles,
                'article' => null,
                'categories' => $repo->publishedCategories(),
                'applications' => $this->boundApplications(),
                'search' => $search,
                'filter_category' => $cat !== '' ? $cat : null,
                'filter_app' => $filterApp,
            ]);
            return $this->html($content, 200);
        }

        if ($action === 'public_view') {
            $article = $param !== null ? $repo->findPublishedBySlug($param) : null;
            $content = $app->getTemplateEngine()->render('help/public.twig', [
                'lang' => $lang,
                'site' => $site,
                'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
                'articles' => [],
                'article' => $article?->forView($lang),
                'categories' => $repo->publishedCategories(),
                'applications' => $this->boundApplications(),
                'search' => '',
                'filter_category' => null,
                'filter_app' => null,
            ]);
            return $this->html($content, $article !== null ? 200 : 404);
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
                $data = HelpArticle::validateInput($_POST);
                if ($data === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'invalid', 'error', 422);
                }
                if ($repo->create($data, $account->id) === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'duplicate_slug', 'error', 422);
                }
                return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'created', 'success', 200);
            }
            if ($action === 'admin_edit') {
                $id = (int) $param;
                $existing = $repo->find($id);
                if ($existing === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'not_found', 'error', 404);
                }
                $data = HelpArticle::validateInput($_POST);
                if ($data === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $existing, 'invalid', 'error', 422);
                }
                if (!$repo->update($id, $data)) {
                    return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, $existing, 'duplicate_slug', 'error', 422);
                }
                return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, 'updated', 'success', 200);
            }
            if ($action === 'admin_delete') {
                $deleted = $repo->delete((int) $param);
                return $this->renderAdmin($app, $lang, $account, $site, $repo, $pdo, null, $deleted ? 'deleted' : 'not_found', $deleted ? 'success' : 'error', $deleted ? 200 : 404);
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
        HelpRepository $repo,
        PDO $pdo,
        ?HelpArticle $editing = null,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $articles = array_map(static fn (HelpArticle $a): array => $a->forView($lang), $repo->listAll());
        $content = $app->getTemplateEngine()->render('help/admin.twig', [
            'lang' => $lang,
            'section' => 'help',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
            'articles' => $articles,
            'editing' => $editing?->forView($lang),
            'applications' => $this->boundApplications(),
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]);
        return $this->html($content, $status);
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
