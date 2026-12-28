<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Identity\{Account, AccountRepository, LocalSession, Role};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * Host-side Theme Installer (ZIP upload), Custom Theme Builder, ZIP Exporter,
 * and safe static theme.css server (/media/theme/{slug}.css).
 */
final class ThemeStudioController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string, 2: ?string}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/media/theme/([a-z0-9]+(?:-[a-z0-9]+)*)\.css$#D', $path, $m)) {
            return ['en', 'theme_css', $m[1]];
        }
        if (preg_match('#^/(en|de)/admin/themes$#D', $path, $m)) {
            return [$m[1], 'admin_list', null];
        }
        if (preg_match('#^/(en|de)/admin/themes/(install|save|activate|delete)$#D', $path, $m)) {
            return [$m[1], 'admin_' . $m[2], null];
        }
        if (preg_match('#^/(en|de)/admin/themes/export/([a-z0-9]+(?:-[a-z0-9]+)*)$#D', $path, $m)) {
            return [$m[1], 'admin_export', $m[2]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $r = self::route($path);
        return $r !== null && in_array($r[1], ['admin_install', 'admin_save', 'admin_activate', 'admin_delete'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?string $slug = null): Response
    {
        if ($action === 'theme_css' && $slug !== null) {
            return $this->serveThemeCss($slug);
        }

        $method = $request->getMethod();
        $postOnly = in_array($action, ['admin_install', 'admin_save', 'admin_activate', 'admin_delete'], true);
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)
            || ($postOnly && $method !== 'POST')
            || (!$postOnly && $method === 'POST')) {
            return new Response('Method not allowed', 405, ['Allow' => $postOnly ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Theme studio unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Theme studio unavailable: ' . get_class($e));
            return new Response('Theme studio unavailable', 503);
        }

        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $auth = \Fonitas\Platform\PanelAuth\PanelAuthContext::authorize($this->root, $app, $pdo, 'content');
        if ($auth['principal'] === null && $auth['account'] === null) {
            return \Fonitas\Platform\PanelAuth\PanelAuthContext::staffLoginRedirect($lang);
        }
        if (!$auth['allowed'] || $auth['principal'] === null) {
            return \Fonitas\Platform\PanelAuth\PanelAuthContext::forbiddenResponse($app, $lang, $this->root, $pdo, $site, $auth['account'], $auth['principal']);
        }
        $account = $auth['account'] ?? $auth['principal']->toCompatAccount();

        $manager = new ThemePackageManager($this->root);
        $appearanceRepo = new AppearanceRepository($pdo);

        if ($action === 'admin_export' && $slug !== null) {
            $zipBytes = $manager->exportZip($slug);
            if ($zipBytes === null) {
                return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
            }
            return new Response($zipBytes, 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="' . $slug . '-theme.zip"',
                'Content-Length' => (string) strlen($zipBytes),
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }

            if ($action === 'admin_install') {
                $targetSlug = is_string($_POST['slug'] ?? null) ? strtolower(trim($_POST['slug'])) : '';
                $file = $_FILES['theme_zip'] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                    || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                    return $this->renderAdmin($app, $lang, $account, $site, $pdo, $appearanceRepo, $manager, 'invalid_zip', 'error', 422);
                }
                $result = $manager->installZip($file['tmp_name'], $targetSlug);
                return $this->renderAdmin(
                    $app, $lang, $account, $site, $pdo, $appearanceRepo, $manager,
                    $result['ok'] ? 'installed' : ($result['error'] ?? 'invalid_zip'),
                    $result['ok'] ? 'success' : 'error',
                    $result['ok'] ? 200 : 422,
                );
            }

            if ($action === 'admin_save') {
                $targetSlug = is_string($_POST['slug'] ?? null) ? strtolower(trim($_POST['slug'])) : '';
                $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
                $category = is_string($_POST['category'] ?? null) ? $_POST['category'] : 'Custom';
                $description = is_string($_POST['description'] ?? null) ? $_POST['description'] : '';
                $css = is_string($_POST['custom_css'] ?? null) ? $_POST['custom_css'] : '';
                $layout = is_string($_POST['layout_twig'] ?? null) ? $_POST['layout_twig'] : null;

                $result = $manager->saveCustomTheme($targetSlug, $name, $category, $description, $css, $layout);
                return $this->renderAdmin(
                    $app, $lang, $account, $site, $pdo, $appearanceRepo, $manager,
                    $result['ok'] ? 'saved' : ($result['error'] ?? 'write_failed'),
                    $result['ok'] ? 'success' : 'error',
                    $result['ok'] ? 200 : 422,
                );
            }

            if ($action === 'admin_activate') {
                $targetSlug = is_string($_POST['slug'] ?? null) ? strtolower(trim($_POST['slug'])) : '';
                $registry = new ThemeRegistry($this->root);
                if (!$registry->hasTemplate($targetSlug)) {
                    return $this->renderAdmin($app, $lang, $account, $site, $pdo, $appearanceRepo, $manager, 'not_found', 'error', 404);
                }
                if (!$manager->validateInstalledTheme($targetSlug)) {
                    return $this->renderAdmin($app, $lang, $account, $site, $pdo, $appearanceRepo, $manager, 'invalid_layout', 'error', 422);
                }
                $current = $appearanceRepo->load();
                $appearanceRepo->save(new AppearanceSettings(
                    $targetSlug,
                    $current->colorPalette,
                    $current->fontPalette,
                    $current->brandName,
                    $current->tagline,
                ));
                return $this->renderAdmin($app, $lang, $account, $site, $pdo, $appearanceRepo, $manager, 'activated', 'success');
            }

            if ($action === 'admin_delete') {
                $targetSlug = is_string($_POST['slug'] ?? null) ? strtolower(trim($_POST['slug'])) : '';
                $current = $appearanceRepo->load();
                if ($current->template === $targetSlug) {
                    $appearanceRepo->save(new AppearanceSettings(
                        AppearanceSettings::DEFAULT_TEMPLATE,
                        $current->colorPalette,
                        $current->fontPalette,
                        $current->brandName,
                        $current->tagline,
                    ));
                }
                $ok = $manager->deleteTheme($targetSlug);
                return $this->renderAdmin(
                    $app, $lang, $account, $site, $pdo, $appearanceRepo, $manager,
                    $ok ? 'deleted' : 'delete_failed',
                    $ok ? 'success' : 'error',
                    $ok ? 200 : 422,
                );
            }
        }

        $editSlug = is_string($_GET['edit'] ?? null) ? strtolower(trim($_GET['edit'])) : '';
        $editing = ($editSlug !== '' && $editSlug !== 'default') ? $manager->readForEditor($editSlug) : null;
        return $this->renderAdmin($app, $lang, $account, $site, $pdo, $appearanceRepo, $manager, null, 'info', 200, $editing);
    }

    private function serveThemeCss(string $slug): Response
    {
        if (!ThemeRegistry::validSlug($slug)) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $dir = \Fonitas\Platform\Configuration\SitePaths::booted()
            ? \Fonitas\Platform\Configuration\SitePaths::themeDir($slug)
            : $this->root . '/templates/themes/' . $slug;
        $path = is_string($dir) ? $dir . '/theme.css' : '';
        if (!is_file($path) || is_link($path)) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $css = file_get_contents($path);
        if (!is_string($css)) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $etagToken = hash('sha256', $css);
        $etag = '"' . $etagToken . '"';
        $ifNoneMatch = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        if (\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($etagToken, $ifNoneMatch)) {
            return new Response('', 304, ['ETag' => $etag, 'Cache-Control' => 'public, max-age=3600']);
        }
        return new Response($css, 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Content-Length' => (string) strlen($css),
            'ETag' => $etag,
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, mixed> $site @param array<string, mixed>|null $editing */
    private function renderAdmin(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        \PDO $pdo,
        AppearanceRepository $appearanceRepo,
        ThemePackageManager $manager,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
        ?array $editing = null,
    ): Response {
        $registry = new ThemeRegistry($this->root);
        $current = $appearanceRepo->load();
        return $this->html($app->getTemplateEngine()->render('frontend/themes.twig', [
            'lang' => $lang,
            'section' => 'themes',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'installed' => array_values($registry->templates()),
            'active_slug' => $current->template,
            'editing' => $editing,
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]), $status);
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
