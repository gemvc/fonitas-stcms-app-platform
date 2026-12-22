<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\FonitasIntegration\{BindingStore, RemoteConfig};
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Gallery\{GalleryItem, GalleryRepository};
use Fonitas\Platform\Help\{HelpArticle, HelpRepository};
use Fonitas\Platform\Identity\{Account, AccountRepository, LocalSession, Role};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * Public app showcase pages (/{lang}/apps, /{lang}/apps/{slug}) and Owner management (/{lang}/admin/apps).
 * 100% host-owned: stores descriptions, platforms, install guides, changelogs, and download links locally.
 */
final class AppShowcaseController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string, 2: ?string}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/apps$#D', $path, $m)) {
            return [$m[1], 'public_list', null];
        }
        if (preg_match('#^/(en|de)/apps/([a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?)$#D', $path, $m)) {
            return [$m[1], 'public_detail', $m[2]];
        }
        if (preg_match('#^/(en|de)/admin/apps$#D', $path, $m)) {
            return [$m[1], 'admin_manage', null];
        }
        if (preg_match('#^/(en|de)/admin/apps/delete$#D', $path, $m)) {
            return [$m[1], 'admin_delete', null];
        }
        if (preg_match('#^/(en|de)/admin/apps/release$#D', $path, $m)) {
            return [$m[1], 'admin_release', null];
        }
        if (preg_match('#^/(en|de)/admin/apps/release/delete$#D', $path, $m)) {
            return [$m[1], 'admin_release_delete', null];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $r = self::route($path);
        return $r !== null && in_array($r[1], ['admin_manage', 'admin_delete', 'admin_release', 'admin_release_delete'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?string $param = null): Response
    {
        $method = $request->getMethod();
        $postOnly = in_array($action, ['admin_delete', 'admin_release', 'admin_release_delete'], true);
        $postAllowed = $postOnly || $action === 'admin_manage';

        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)
            || ($postOnly && $method !== 'POST')
            || ($method === 'POST' && !$postAllowed)) {
            return new Response('Method not allowed', 405, ['Allow' => $postOnly ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Apps unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Apps unavailable: ' . get_class($e));
            return new Response('Apps unavailable', 503);
        }

        $repo = new AppShowcaseRepository($pdo);
        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $theme = ThemeContext::load($this->root, $pdo);

        if ($action === 'public_list') {
            $latest = $repo->latestVersionsByShowcase();
            $apps = [];
            foreach ($repo->listPublished() as $item) {
                $apps[] = $item->forView($lang) + ['latest_version' => $latest[$item->id] ?? null];
            }
            return $this->html($app->getTemplateEngine()->render('apps/public.twig', [
                'lang' => $lang,
                'site' => $site,
                'theme' => $theme,
                'apps' => $apps,
                'current' => null,
                'releases' => [],
                'screenshots' => [],
                'docs' => [],
            ]), 200);
        }

        if ($action === 'public_detail' && $param !== null) {
            $showcase = $repo->findPublishedBySlug($param);
            if ($showcase === null) {
                return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
            }
            $releases = array_map(
                static fn (AppRelease $r) => $r->forView($lang),
                $repo->releasesForShowcase($showcase->id, true),
            );
            $screenshots = [];
            $docs = [];
            if ($showcase->applicationId !== null) {
                $screenshots = array_map(
                    static fn (GalleryItem $g) => $g->forView(),
                    (new GalleryRepository($pdo))->listPublished($showcase->applicationId),
                );
                $docs = array_map(
                    static fn (HelpArticle $h) => $h->forView($lang),
                    (new HelpRepository($pdo))->listPublished('', '', $showcase->applicationId),
                );
            }
            return $this->html($app->getTemplateEngine()->render('apps/public.twig', [
                'lang' => $lang,
                'site' => $site,
                'theme' => $theme,
                'apps' => [],
                'current' => $showcase->forView($lang),
                'releases' => $releases,
                'screenshots' => $screenshots,
                'docs' => $docs,
            ]), 200);
        }

        // Owner administration routes
        $account = (new LocalSession($app->getAuthSession(), new AccountRepository($pdo)))->current();
        if ($account === null) {
            return new Response('', 303, ['Location' => '/' . $lang . '/auth/login', 'Cache-Control' => 'no-store']);
        }
        if ($account->role !== Role::Owner) {
            return $this->html($app->getTemplateEngine()->render('identity/form.twig', [
                'lang' => $lang,
                'action' => 'account',
                'csrf' => $app->getCsrfToken(),
                'notice' => 'forbidden',
                'account' => $account->forView(),
                'site' => $site,
                'theme' => $theme,
            ]), 403);
        }

        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
            if ($action === 'admin_manage') {
                return $this->saveShowcase($app, $lang, $account, $site, $theme, $repo);
            }
            if ($action === 'admin_delete') {
                $id = self::positiveInt($_POST['showcase_id'] ?? null);
                $ok = $id > 0 && $repo->delete($id);
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, $ok ? 'deleted' : 'not_found', $ok ? 'success' : 'error', $ok ? 200 : 404);
            }
            if ($action === 'admin_release') {
                $showcaseId = self::positiveInt($_POST['showcase_id'] ?? null);
                $existing = $showcaseId > 0 ? $repo->findById($showcaseId) : null;
                $parsed = $existing !== null ? AppRelease::fromInput($_POST, $showcaseId) : null;
                if ($parsed === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'invalid_release', 'error', 422);
                }
                $repo->addRelease($parsed);
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'release_saved', 'success');
            }
            if ($action === 'admin_release_delete') {
                $id = self::positiveInt($_POST['release_id'] ?? null);
                $ok = $id > 0 && $repo->deleteRelease($id);
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, $ok ? 'release_deleted' : 'not_found', $ok ? 'success' : 'error', $ok ? 200 : 404);
            }
        }

        $editId = self::positiveInt($_GET['edit'] ?? null);
        $editing = $editId > 0 ? $repo->findById($editId) : null;
        return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, null, 'info', 200, $editing);
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $theme */
    private function saveShowcase(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        array $theme,
        AppShowcaseRepository $repo,
    ): Response {
        $id = self::positiveInt($_POST['showcase_id'] ?? null);
        $parsed = AppShowcase::fromInput($_POST, $id);
        if ($parsed === null) {
            return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'invalid_app', 'error', 422);
        }
        if ($repo->slugExists($parsed->slug, $id)) {
            return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'duplicate_slug', 'error', 422);
        }
        if ($id > 0) {
            $repo->update($parsed);
        } else {
            $repo->create($parsed, $account->id);
        }
        return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'saved', 'success');
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $theme */
    private function renderAdmin(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        array $theme,
        AppShowcaseRepository $repo,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
        ?AppShowcase $editing = null,
    ): Response {
        $showcases = [];
        foreach ($repo->listAll() as $item) {
            $releases = array_map(
                static fn (AppRelease $r) => $r->forView($lang),
                $repo->releasesForShowcase($item->id, false),
            );
            $showcases[] = $item->forView($lang) + ['releases' => $releases];
        }
        return $this->html($app->getTemplateEngine()->render('apps/admin.twig', [
            'lang' => $lang,
            'section' => 'apps',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => $theme,
            'showcases' => $showcases,
            'editing' => $editing?->forView($lang),
            'platforms' => AppShowcase::PLATFORMS,
            'release_platforms' => AppRelease::PLATFORMS,
            'applications' => $this->boundApplications(),
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]), $status);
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

    private static function positiveInt(mixed $raw): int
    {
        return is_string($raw) && ctype_digit($raw) ? (int) $raw : 0;
    }

    private function html(string $content, int $status): Response
    {
        return new Response($content, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
