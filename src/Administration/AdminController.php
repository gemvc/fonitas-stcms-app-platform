<?php

declare(strict_types=1);

namespace Fonitas\Platform\Administration;

use Fonitas\Platform\FonitasIntegration\BindingStore;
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

/** Owner administration dashboard: branding/settings, local customers, and connected OEM applications. */
final class AdminController
{
    private const SECTIONS = ['overview', 'settings', 'customers', 'applications'];

    private ?PDO $requestPdo = null;

    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string}|null */
    public static function route(string $path): ?array
    {
        if ($path === '/media/brand/logo') {
            return ['en', 'brand_logo'];
        }
        if (preg_match('#^/(en|de)/admin$#D', $path, $parts)) {
            return [$parts[1], 'overview'];
        }
        if (preg_match('#^/(en|de)/admin/(settings|customers|applications)$#D', $path, $parts)) {
            return [$parts[1], $parts[2]];
        }
        if (preg_match('#^/(en|de)/admin/customers/revoke$#D', $path, $parts)) {
            return [$parts[1], 'customers_revoke'];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $route = self::route($path);
        return $route !== null && in_array($route[1], ['settings', 'customers_revoke'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action): Response
    {
        $method = $request->getMethod();
        $postAllowed = in_array($action, ['settings', 'customers_revoke'], true);
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)
            || ($action === 'customers_revoke' && $method !== 'POST')
            || ($method === 'POST' && !$postAllowed)) {
            return new Response('Method not allowed', 405, ['Allow' => $action === 'customers_revoke' ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            $this->requestPdo = $pdo;
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Administration unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Administration unavailable: ' . get_class($e));
            return new Response('Administration unavailable', 503);
        }

        $settingsRepo = new SiteSettingsRepository($pdo);
        if ($action === 'brand_logo') {
            return $this->serveBrandLogo($settingsRepo);
        }

        $session = new LocalSession($app->getAuthSession(), new AccountRepository($pdo));
        $account = $session->current();
        if ($account === null) {
            return $this->redirect($lang, 'auth/login');
        }
        if ($account->role !== Role::Owner) {
            $site = SiteSettingsRepository::loadForView($lang, $pdo);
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

        $directory = new CustomerDirectory($pdo);

        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
            if ($action === 'settings') {
                return $this->saveSettings($app, $lang, $account, $settingsRepo);
            }
            if ($action === 'customers_revoke') {
                return $this->revokeCustomer($app, $lang, $account, $settingsRepo, $directory, $pdo);
            }
        }

        return $this->renderSection($app, $lang, $action, $account, $settingsRepo, $directory, $pdo);
    }

    private function serveBrandLogo(SiteSettingsRepository $settingsRepo): Response
    {
        $meta = $settingsRepo->loadLogoMeta();
        if ($meta === null) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $etag = '"' . $meta['etag'] . '"';
        $ifNoneMatch = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        if (\Fonitas\Platform\Website\HttpCache::matchesIfNoneMatch($meta['etag'], $ifNoneMatch)) {
            return new Response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'public, max-age=86400',
            ]);
        }
        $logo = $settingsRepo->loadLogo();
        if ($logo === null) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        return new Response($logo['data'], 200, [
            'Content-Type' => $logo['mime'],
            'Content-Length' => (string) strlen($logo['data']),
            'ETag' => '"' . $logo['etag'] . '"',
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function saveSettings(Application $app, string $lang, Account $account, SiteSettingsRepository $settingsRepo): Response
    {
        $parsed = SiteSettings::fromInput($_POST);
        if ($parsed === null) {
            $current = $settingsRepo->load();
            return $this->render($app, $lang, 'settings', $account, $current, [
                'notice' => 'invalid_settings',
                'notice_kind' => 'error',
            ], 422);
        }
        $removeLogo = ($_POST['remove_logo'] ?? '0') === '1';
        $logo = null;
        if (!$removeLogo && isset($_FILES['logo']) && is_array($_FILES['logo'])
            && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $error = $_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE;
            $tmpName = $_FILES['logo']['tmp_name'] ?? null;
            $size = $_FILES['logo']['size'] ?? 0;
            $bytes = ($error === UPLOAD_ERR_OK && is_string($tmpName) && is_uploaded_file($tmpName) && is_int($size) && $size > 0 && $size <= 1048576)
                ? file_get_contents($tmpName)
                : false;
            $logo = is_string($bytes) ? \Fonitas\Platform\Gallery\GalleryItem::validateImageBytes($bytes) : null;
            if ($logo === null) {
                return $this->render($app, $lang, 'settings', $account, $settingsRepo->load(), [
                    'notice' => 'invalid_logo',
                    'notice_kind' => 'error',
                ], 422);
            }
        }
        $settingsRepo->save($parsed, $account->id, $logo, $removeLogo);
        return $this->render($app, $lang, 'settings', $account, $settingsRepo->load(), [
            'notice' => 'settings_saved',
            'notice_kind' => 'success',
        ]);
    }

    private function revokeCustomer(
        Application $app,
        string $lang,
        Account $account,
        SiteSettingsRepository $settingsRepo,
        CustomerDirectory $directory,
        PDO $pdo,
    ): Response {
        $rawId = $_POST['customer_id'] ?? null;
        $customerId = is_string($rawId) && ctype_digit($rawId) ? (int) $rawId : 0;
        $revoked = $directory->revokeCustomerSessions($customerId);
        return $this->renderSection(
            $app,
            $lang,
            'customers',
            $account,
            $settingsRepo,
            $directory,
            $pdo,
            $revoked ? 'session_revoked' : 'revoke_failed',
            $revoked ? 'success' : 'error',
            $revoked ? 200 : 422,
        );
    }

    private function renderSection(
        Application $app,
        string $lang,
        string $section,
        Account $account,
        SiteSettingsRepository $settingsRepo,
        CustomerDirectory $directory,
        PDO $pdo,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
    ): Response {
        $safeSection = in_array($section, self::SECTIONS, true) ? $section : 'overview';
        $settings = $settingsRepo->load();
        $boundApps = $this->boundApplications();
        $extra = [
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ];

        if ($safeSection === 'overview') {
            $extra['summary'] = $directory->summary();
            $extra['bound_count'] = count($boundApps);
            $extra['onboarding'] = (new OnboardingChecklist($pdo))->forOwner($settings, count($boundApps), $lang);
        } elseif ($safeSection === 'customers') {
            $extra['customers'] = $directory->listAccounts(100);
        } elseif ($safeSection === 'applications') {
            $stats = $directory->applicationStats();
            $apps = [];
            foreach ($boundApps as $appId) {
                $apps[] = [
                    'application_id' => $appId,
                    'checkouts' => $stats[$appId]['checkouts'] ?? 0,
                    'grants' => $stats[$appId]['grants'] ?? 0,
                ];
            }
            $extra['applications'] = $apps;
        }

        return $this->render($app, $lang, $safeSection, $account, $settings, $extra, $status);
    }

    /** @param array<string, mixed> $extra */
    private function render(
        Application $app,
        string $lang,
        string $section,
        Account $account,
        SiteSettings $settings,
        array $extra = [],
        int $status = 200,
    ): Response {
        $content = $app->getTemplateEngine()->render('admin/panel.twig', [
            'lang' => $lang,
            'section' => $section,
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $settings->forView($lang),
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $this->requestPdo),
            'themes' => SiteSettings::THEMES,
        ] + $extra);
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
