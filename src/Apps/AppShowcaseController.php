<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\FonitasIntegration\{BindingStore, RemoteConfig};
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Gallery\{GalleryItem, GalleryRepository};
use Fonitas\Platform\Help\{HelpArticle, HelpRepository};
use Fonitas\Platform\Identity\Account;
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * Public app showcase pages and My Apps management.
 * Host-owned descriptions, versions, and locally stored installer files.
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
        if (preg_match('#^/(en|de)/apps/([a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?)/releases/([1-9][0-9]*)/download$#D', $path, $m)) {
            return [$m[1], 'public_download', $m[2] . '/' . $m[3]];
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
        if (preg_match('#^/(en|de)/admin/apps/([1-9][0-9]*)$#D', $path, $m)) {
            return [$m[1], 'admin_detail', $m[2]];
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
        $store = new AppReleaseStore($this->root);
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
                static fn (AppRelease $r) => $r->forView($lang, $showcase->slug),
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

        if ($action === 'public_download' && is_string($param) && preg_match('#^([a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?)/([1-9][0-9]*)$#D', $param, $parts) === 1) {
            return $this->downloadRelease($repo, $store, $parts[1], (int) $parts[2], $method === 'HEAD');
        }

        $auth = \Fonitas\Platform\PanelAuth\PanelAuthContext::authorize($this->root, $app, $pdo, 'content');
        if ($auth['principal'] === null && $auth['account'] === null) {
            return \Fonitas\Platform\PanelAuth\PanelAuthContext::staffLoginRedirect($lang);
        }
        if (!$auth['allowed'] || $auth['principal'] === null) {
            return \Fonitas\Platform\PanelAuth\PanelAuthContext::forbiddenResponse($app, $lang, $this->root, $pdo, $site, $auth['account'], $auth['principal']);
        }
        $account = $auth['account'] ?? $auth['principal']->toCompatAccount();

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
                if ($id > 0) {
                    foreach ($repo->releasesForShowcase($id, false) as $release) {
                        $store->delete($release->storageKey);
                    }
                }
                $ok = $id > 0 && $repo->delete($id);
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, $ok ? 'deleted' : 'not_found', $ok ? 'success' : 'error', $ok ? 200 : 404);
            }
            if ($action === 'admin_release') {
                return $this->saveRelease($app, $lang, $account, $site, $theme, $repo, $store);
            }
            if ($action === 'admin_release_delete') {
                $id = self::positiveInt($_POST['release_id'] ?? null);
                $release = $id > 0 ? $repo->findRelease($id) : null;
                $ok = $release !== null && $repo->deleteRelease($id);
                if ($ok) {
                    $store->delete($release->storageKey);
                }
                $showcaseId = $release?->showcaseId ?? self::positiveInt($_POST['showcase_id'] ?? null);
                if ($showcaseId > 0 && $repo->findById($showcaseId) !== null) {
                    return $this->renderDetail($app, $lang, $account, $site, $theme, $repo, $showcaseId, $ok ? 'release_deleted' : 'not_found', $ok ? 'success' : 'error', $ok ? 200 : 404);
                }
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, $ok ? 'release_deleted' : 'not_found', $ok ? 'success' : 'error', $ok ? 200 : 404);
            }
        }

        if ($action === 'admin_detail') {
            $id = self::positiveInt($param);
            if ($id <= 0 || $repo->findById($id) === null) {
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'not_found', 'error', 404);
            }
            return $this->renderDetail($app, $lang, $account, $site, $theme, $repo, $id);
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
            return $this->redirect('/' . $lang . '/admin/apps/' . $id . '?notice=saved');
        }
        $newId = $repo->create($parsed, $account->id);
        return $this->redirect('/' . $lang . '/admin/apps/' . $newId . '?notice=saved');
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $theme */
    private function saveRelease(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        array $theme,
        AppShowcaseRepository $repo,
        AppReleaseStore $store,
    ): Response {
        $showcaseId = self::positiveInt($_POST['showcase_id'] ?? null);
        $existing = $showcaseId > 0 ? $repo->findById($showcaseId) : null;
        $parsed = $existing !== null ? AppRelease::fromInput($_POST, $showcaseId) : null;
        if ($parsed === null || $existing === null) {
            if ($showcaseId > 0) {
                return $this->renderDetail($app, $lang, $account, $site, $theme, $repo, $showcaseId, 'invalid_release', 'error', 422);
            }
            return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'invalid_release', 'error', 422);
        }

        $upload = $this->readUploadedInstaller();
        if ($upload === false) {
            $tooLarge = isset($_FILES['installer']['error'])
                && in_array($_FILES['installer']['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            return $this->renderDetail($app, $lang, $account, $site, $theme, $repo, $showcaseId, $tooLarge ? 'upload_too_large' : 'invalid_release', 'error', 422);
        }
        if (is_array($upload)) {
            $storageKey = AppReleaseStore::newKey($upload['file_name']);
            try {
                $store->save($upload['tmp'], $storageKey);
            } catch (Throwable) {
                return $this->renderDetail($app, $lang, $account, $site, $theme, $repo, $showcaseId, 'invalid_release', 'error', 422);
            }
            $parsed = $parsed->withStoredFile($upload['file_name'], $upload['file_size'], $upload['file_mime'], $storageKey, $upload['sha256']);
        }

        $repo->addRelease($parsed);
        return $this->redirect('/' . $lang . '/admin/apps/' . $showcaseId . '?notice=release_saved');
    }

    /** @return array{tmp: string, file_name: string, file_size: int, file_mime: string, sha256: string}|false|null */
    private function readUploadedInstaller(): array|false|null
    {
        if (!isset($_FILES['installer']) || !is_array($_FILES['installer'])) {
            return null;
        }
        $error = $_FILES['installer']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return false;
        }
        $tmp = $_FILES['installer']['tmp_name'] ?? null;
        $name = $_FILES['installer']['name'] ?? null;
        $size = $_FILES['installer']['size'] ?? 0;
        if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp) || !is_string($name) || !is_int($size)) {
            return false;
        }
        $inspected = AppReleaseFile::inspect($name, $size, $tmp);
        if ($inspected === null) {
            return false;
        }
        return ['tmp' => $tmp] + $inspected;
    }

    private function downloadRelease(AppShowcaseRepository $repo, AppReleaseStore $store, string $slug, int $releaseId, bool $headOnly): Response
    {
        $showcase = $repo->findPublishedBySlug($slug);
        $release = $repo->findRelease($releaseId);
        if ($showcase === null || $release === null || $release->showcaseId !== $showcase->id || !$release->isPublished || $release->storageKey === null) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $path = $store->path($release->storageKey);
        if ($path === null || !is_file($path) || is_link($path)) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $filename = $release->fileName ?? ('release-' . $release->id);
        $mime = $release->fileMime ?? 'application/octet-stream';
        $size = filesize($path);
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');
        if (is_int($size)) {
            header('Content-Length: ' . $size);
        }
        if (!$headOnly) {
            $handle = fopen($path, 'rb');
            if ($handle !== false) {
                while (!feof($handle)) {
                    $chunk = fread($handle, 8192);
                    if ($chunk === false) {
                        break;
                    }
                    echo $chunk;
                }
                fclose($handle);
            }
        }
        exit;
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
        $latest = $repo->latestVersionsByShowcase();
        $showcases = [];
        foreach ($repo->listAll() as $item) {
            $showcases[] = $item->forView($lang) + ['latest_version' => $latest[$item->id] ?? null];
        }
        $notice ??= is_string($_GET['notice'] ?? null) ? $_GET['notice'] : null;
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
            'applications' => $this->boundApplications(),
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]), $status);
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $theme */
    private function renderDetail(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        array $theme,
        AppShowcaseRepository $repo,
        int $showcaseId,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $showcase = $repo->findById($showcaseId);
        if ($showcase === null) {
            return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'not_found', 'error', 404);
        }
        $releases = array_map(
            static fn (AppRelease $r) => $r->forView($lang, $showcase->slug),
            $repo->releasesForShowcase($showcase->id, false),
        );
        $notice ??= is_string($_GET['notice'] ?? null) ? $_GET['notice'] : null;
        return $this->html($app->getTemplateEngine()->render('apps/detail.twig', [
            'lang' => $lang,
            'section' => 'apps',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => $theme,
            'app_item' => $showcase->forView($lang),
            'releases' => $releases,
            'release_platforms' => AppRelease::PLATFORMS,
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

    private function redirect(string $location): Response
    {
        return new Response('', 303, [
            'Location' => $location,
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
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
