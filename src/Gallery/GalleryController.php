<?php

declare(strict_types=1);

namespace Fonitas\Platform\Gallery;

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

/** Public image gallery, CSP-safe media streaming, and Owner Admin gallery CRUD. */
final class GalleryController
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
        if (preg_match('#^/media/gallery/([1-9][0-9]*)$#D', $path, $parts)) {
            return ['en', 'media', (int) $parts[1]];
        }
        if (preg_match('#^/(en|de)/gallery$#D', $path, $parts)) {
            return [$parts[1], 'public', null];
        }
        if (preg_match('#^/(en|de)/admin/gallery$#D', $path, $parts)) {
            return [$parts[1], 'admin_list', null];
        }
        if (preg_match('#^/(en|de)/admin/gallery/create$#D', $path, $parts)) {
            return [$parts[1], 'admin_create', null];
        }
        if (preg_match('#^/(en|de)/admin/gallery/([1-9][0-9]*)/(edit|delete)$#D', $path, $parts)) {
            return [$parts[1], 'admin_' . $parts[3], (int) $parts[2]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $route = self::route($path);
        return $route !== null && in_array($route[1], ['admin_create', 'admin_edit', 'admin_delete'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?int $itemId = null): Response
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
            $this->requestPdo = $pdo;
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Gallery unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Gallery unavailable: ' . get_class($e));
            return new Response('Gallery unavailable', 503);
        }

        $repo = new GalleryRepository($pdo);
        $session = new LocalSession($app->getAuthSession(), new AccountRepository($pdo));

        if ($action === 'media') {
            return $this->serveMedia($repo, $session, (int) $itemId);
        }

        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        if ($action === 'public') {
            $rawApp = $request->getQuery()['app'] ?? null;
            $filterApp = is_string($rawApp) && Identifiers::uuid($rawApp) ? $rawApp : null;
            $items = array_map(static fn (GalleryItem $item): array => $item->forView(), $repo->listPublished($filterApp));
            $content = $app->getTemplateEngine()->render('gallery/public.twig', [
                'lang' => $lang,
                'site' => $site,
                'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $pdo),
                'items' => $items,
                'filter_app' => $filterApp,
                'applications' => $this->boundApplications(),
            ]);
            return $this->html($content, 200);
        }

        // All admin_* routes require an authenticated local Owner.
        $account = $session->current();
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
                return $this->createItem($app, $lang, $account, $site, $repo);
            }
            if ($action === 'admin_edit') {
                return $this->updateItem($app, $lang, $account, $site, $repo, (int) $itemId);
            }
            if ($action === 'admin_delete') {
                $deleted = $repo->delete((int) $itemId);
                return $this->renderAdmin($app, $lang, $account, $site, $repo, null, $deleted ? 'deleted' : 'not_found', $deleted ? 'success' : 'error', $deleted ? 200 : 404);
            }
        }

        if ($action === 'admin_edit') {
            $editing = $repo->find((int) $itemId);
            if ($editing === null) {
                return $this->renderAdmin($app, $lang, $account, $site, $repo, null, 'not_found', 'error', 404);
            }
            return $this->renderAdmin($app, $lang, $account, $site, $repo, $editing);
        }

        return $this->renderAdmin($app, $lang, $account, $site, $repo);
    }

    private function serveMedia(GalleryRepository $repo, LocalSession $session, int $itemId): Response
    {
        $account = $session->current();
        $isOwner = $account !== null && $account->role === Role::Owner;
        $meta = $repo->findImageMeta($itemId, $isOwner);
        if ($meta === null) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $etag = '"' . $meta['etag'] . '"';
        $ifNoneMatch = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        $cacheControl = $meta['published'] ? 'public, max-age=86400' : 'private, no-store';
        if (\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($meta['etag'], $ifNoneMatch)) {
            return new Response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }
        $media = $repo->findImage($itemId, $isOwner);
        if ($media === null) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $etag = '"' . $media['etag'] . '"';
        return new Response($media['data'], 200, [
            'Content-Type' => $media['mime'],
            'Content-Length' => (string) strlen($media['data']),
            'ETag' => $etag,
            'Cache-Control' => $media['published'] ? 'public, max-age=86400' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, string|null> $site */
    private function createItem(Application $app, string $lang, Account $account, array $site, GalleryRepository $repo): Response
    {
        $meta = GalleryItem::validateInput($_POST);
        $image = $this->readUploadedImage();
        if ($meta === null) {
            return $this->renderAdmin($app, $lang, $account, $site, $repo, null, 'invalid_meta', 'error', 422);
        }
        if ($image === null) {
            return $this->renderAdmin($app, $lang, $account, $site, $repo, null, 'invalid_image', 'error', 422);
        }
        $repo->create($meta, $image, $account->id);
        return $this->renderAdmin($app, $lang, $account, $site, $repo, null, 'created', 'success', 200);
    }

    /** @param array<string, string|null> $site */
    private function updateItem(Application $app, string $lang, Account $account, array $site, GalleryRepository $repo, int $itemId): Response
    {
        $existing = $repo->find($itemId);
        if ($existing === null) {
            return $this->renderAdmin($app, $lang, $account, $site, $repo, null, 'not_found', 'error', 404);
        }
        $meta = GalleryItem::validateInput($_POST);
        if ($meta === null) {
            return $this->renderAdmin($app, $lang, $account, $site, $repo, $existing, 'invalid_meta', 'error', 422);
        }
        $image = null;
        if ($this->hasUploadedFile()) {
            $image = $this->readUploadedImage();
            if ($image === null) {
                return $this->renderAdmin($app, $lang, $account, $site, $repo, $existing, 'invalid_image', 'error', 422);
            }
        }
        $repo->update($itemId, $meta, $image);
        return $this->renderAdmin($app, $lang, $account, $site, $repo, null, 'updated', 'success', 200);
    }

    private function hasUploadedFile(): bool
    {
        return isset($_FILES['image']) && is_array($_FILES['image'])
            && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /** @return array{mime: string, etag: string, data: string}|null */
    private function readUploadedImage(): ?array
    {
        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            return null;
        }
        $error = $_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE;
        $tmpName = $_FILES['image']['tmp_name'] ?? null;
        $size = $_FILES['image']['size'] ?? 0;
        if ($error !== UPLOAD_ERR_OK || !is_string($tmpName) || !is_uploaded_file($tmpName)
            || !is_int($size) || $size < 1 || $size > GalleryItem::MAX_IMAGE_BYTES) {
            return null;
        }
        $bytes = file_get_contents($tmpName);
        if (!is_string($bytes)) {
            return null;
        }
        return GalleryItem::validateImageBytes($bytes);
    }

    /** @param array<string, string|null> $site */
    private function renderAdmin(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        GalleryRepository $repo,
        ?GalleryItem $editing = null,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $items = array_map(static fn (GalleryItem $item): array => $item->forView(), $repo->listAll());
        $content = $app->getTemplateEngine()->render('gallery/admin.twig', [
            'lang' => $lang,
            'section' => 'gallery',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $this->requestPdo),
            'items' => $items,
            'editing' => $editing?->forView(),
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
