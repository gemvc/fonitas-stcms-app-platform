<?php

declare(strict_types=1);

namespace Fonitas\Platform\Apps;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Configuration\SiteOrigin;
use Fonitas\Platform\DeveloperBridge\{CentralApiClient, CentralAppsClient, CentralBridgeError, InstallationOrganization};
use Fonitas\Platform\FonitasIntegration\{ContractError, RemoteConfig};
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Gallery\GalleryRepository;
use Fonitas\Platform\Identity\Account;
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Fonitas\Platform\PanelAuth\PanelAuthContext;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * PANEL_ADMIN desk for reviewing a local app version against the Fonitas testing manifest.
 * This build does not submit QA or start publishing.
 */
final class TestRequestController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/admin/fonitas/test$#D', $path, $m)) {
            return [$m[1], 'desk'];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        return false;
    }

    public function handle(Request $request, Application $app, string $lang, string $action): Response
    {
        $method = $request->getMethod();
        if (!in_array($method, ['GET', 'HEAD'], true) || $action !== 'desk') {
            return new Response('Method not allowed', 405, ['Allow' => 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Test request desk unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Test request desk unavailable: ' . get_class($e));
            return new Response('Test request desk unavailable', 503);
        }

        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $auth = PanelAuthContext::authorize($this->root, $app, $pdo, 'system');
        if ($auth['principal'] === null && $auth['account'] === null) {
            return PanelAuthContext::staffLoginRedirect($lang);
        }
        if (!$auth['allowed'] || $auth['principal'] === null) {
            return PanelAuthContext::forbiddenResponse($app, $lang, $this->root, $pdo, $site, $auth['account'], $auth['principal']);
        }
        $account = $auth['account'] ?? $auth['principal']->toCompatAccount();

        $repo = new AppShowcaseRepository($pdo);
        $gallery = new GalleryRepository($pdo);
        $theme = ThemeContext::load($this->root, $pdo);
        $query = $request->getQuery();
        $selectedAppId = self::positiveInt($query['app'] ?? null);
        $selectedReleaseId = self::positiveInt($query['release'] ?? null);

        $apps = [];
        foreach ($repo->listAll() as $item) {
            $apps[] = ['id' => $item->id, 'name' => $item->name];
        }

        $showcase = $selectedAppId > 0 ? $repo->findById($selectedAppId) : null;
        $releases = [];
        $release = null;
        if ($showcase !== null) {
            foreach ($repo->releasesForShowcase($showcase->id, false) as $item) {
                $releases[] = ['id' => $item->id, 'version' => $item->version];
                if ($item->id === $selectedReleaseId) {
                    $release = $item;
                }
            }
        }

        $screenshotCount = 0;
        if ($showcase?->applicationId !== null) {
            $screenshotCount = count($gallery->listPublished($showcase->applicationId));
        }

        [$hasSso, $central] = $this->loadCentralApplication($app, $auth['account'], $auth['principal'], $showcase?->applicationId);
        $origin = null;
        try {
            $origin = SiteOrigin::load();
        } catch (Throwable) {
            $origin = null;
        }

        $manifest = TestManifest::evaluate(
            $showcase,
            $release,
            $screenshotCount,
            $hasSso,
            $central,
            $origin,
            $lang,
        );

        return $this->html($app->getTemplateEngine()->render('apps/test_request.twig', [
            'lang' => $lang,
            'section' => 'test_request',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'panel_principal' => $auth['principal']->forView(),
            'site' => $site,
            'theme' => $theme,
            'apps' => $apps,
            'releases' => $releases,
            'selected_app' => $showcase?->id ?? 0,
            'selected_release' => $release?->id ?? 0,
            'manifest' => $manifest,
        ]), 200);
    }

    /**
     * @return array{0: bool, 1: array<string, mixed>|null}
     */
    private function loadCentralApplication(
        Application $app,
        ?Account $localAccount,
        \Fonitas\Platform\PanelAuth\PanelPrincipal $principal,
        ?string $applicationId,
    ): array {
        try {
            $config = RemoteConfig::load();
            $panelCtx = new PanelAuthContext($this->root, $app->getAuthSession());
            $store = $panelCtx->centralSessionStore($localAccount);
            $session = $store->load($panelCtx->ownerKey($localAccount), $config->base);
            if ($session === null) {
                return [false, null];
            }
            $session = InstallationOrganization::pinSession($this->root, $session, $store, $principal);
            if ($applicationId === null) {
                return [true, null];
            }
            $result = (new CentralAppsClient(new CentralApiClient($config)))->getApplication($session, $applicationId, $store);
            return [true, $result['application']];
        } catch (ContractError|CentralBridgeError|Throwable $e) {
            error_log('Test request central lookup failed: ' . get_class($e));
            return [false, null];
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
