<?php

declare(strict_types=1);

namespace Fonitas\Platform\Website;

use Fonitas\Platform\Administration\AdminController;
use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Configuration\PlatformVersion;
use Fonitas\Platform\Apps\{AppShowcaseController, TestRequestController};
use Fonitas\Platform\Cms\CmsController;
use Fonitas\Platform\Contact\ContactController;
use Fonitas\Platform\DeveloperBridge\{CentralAppController, CentralFinanceController, CentralGrowthSupportController, DeveloperBridgeController};
use Fonitas\Platform\Frontend\{AppearanceController, ThemeContext, ThemeStudioController};
use Fonitas\Platform\Gallery\GalleryController;
use Fonitas\Platform\Help\HelpController;
use Fonitas\Platform\Identity\IdentityController;
use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Marketing\MarketingController;
use Fonitas\Platform\Support\SupportController;
use Fonitas\Platform\CustomerDashboard\CommerceController;
use Fonitas\Platform\CustomerDashboard\LicenseController;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\Application;
use Gemvc\Stcms\Core\MultilingualRouter;
use Gemvc\Stcms\Core\Request;
use Gemvc\Stcms\Core\Response;
use PDO;
use Throwable;

final class PublicRouter extends MultilingualRouter
{
    public function __construct(
        private readonly string $root,
        private readonly array $publicLanguages,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
        parent::__construct($publicLanguages);
    }

    public function handle(Request $request, Application $app): Response
    {
        $path = $request->getPath();
        $appearanceLang = AppearanceController::route($path);
        if ($appearanceLang !== null && in_array($appearanceLang, $this->publicLanguages, true)) {
            return (new AppearanceController($this->root, $this->db))->handle($request, $app, $appearanceLang);
        }
        $themeStudio = ThemeStudioController::route($path);
        if ($themeStudio !== null && ($themeStudio[1] === 'theme_css' || in_array($themeStudio[0], $this->publicLanguages, true))) {
            return (new ThemeStudioController($this->root, $this->db))->handle($request, $app, $themeStudio[0], $themeStudio[1], $themeStudio[2]);
        }
        $apps = AppShowcaseController::route($path);
        if ($apps !== null && in_array($apps[0], $this->publicLanguages, true)) {
            return (new AppShowcaseController($this->root, $this->db))->handle($request, $app, $apps[0], $apps[1], $apps[2]);
        }
        $marketing = MarketingController::route($path);
        if ($marketing !== null && in_array($marketing[0], $this->publicLanguages, true)) {
            return (new MarketingController($this->root, $this->db))->handle($request, $app, $marketing[0], $marketing[1]);
        }
        $developerBridge = DeveloperBridgeController::route($path);
        if ($developerBridge !== null && in_array($developerBridge[0], $this->publicLanguages, true)) {
            return (new DeveloperBridgeController($this->root, $this->db))->handle($request, $app, $developerBridge[0], $developerBridge[1]);
        }
        $testRequest = TestRequestController::route($path);
        if ($testRequest !== null && in_array($testRequest[0], $this->publicLanguages, true)) {
            return (new TestRequestController($this->root, $this->db))->handle($request, $app, $testRequest[0], $testRequest[1]);
        }
        $centralApps = CentralAppController::route($path);
        if ($centralApps !== null && in_array($centralApps[0], $this->publicLanguages, true)) {
            return (new CentralAppController($this->root, $this->db))->handle($request, $app, $centralApps[0], $centralApps[1], $centralApps[2]);
        }
        $centralFinance = CentralFinanceController::route($path);
        if ($centralFinance !== null && in_array($centralFinance[0], $this->publicLanguages, true)) {
            return (new CentralFinanceController($this->root, $this->db))->handle($request, $app, $centralFinance[0], $centralFinance[1], $centralFinance[2]);
        }
        $centralGrowth = CentralGrowthSupportController::route($path);
        if ($centralGrowth !== null && in_array($centralGrowth[0], $this->publicLanguages, true)) {
            return (new CentralGrowthSupportController($this->root, $this->db))->handle($request, $app, $centralGrowth[0], $centralGrowth[1], $centralGrowth[2]);
        }
        $gallery = GalleryController::route($path);
        if ($gallery !== null && ($gallery[1] === 'media' || in_array($gallery[0], $this->publicLanguages, true))) {
            return (new GalleryController($this->root, $this->db))->handle($request, $app, $gallery[0], $gallery[1], $gallery[2]);
        }
        $help = HelpController::route($path);
        if ($help !== null && in_array($help[0], $this->publicLanguages, true)) {
            return (new HelpController($this->root, $this->db))->handle($request, $app, $help[0], $help[1], $help[2]);
        }
        $contact = ContactController::route($path);
        if ($contact !== null && in_array($contact[0], $this->publicLanguages, true)) {
            return (new ContactController($this->root, $this->db))->handle($request, $app, $contact[0], $contact[1], $contact[2]);
        }
        $cms = CmsController::route($path);
        if ($cms !== null && in_array($cms[0], $this->publicLanguages, true)) {
            return (new CmsController($this->root, $this->db))->handle($request, $app, $cms[0], $cms[1], $cms[2]);
        }
        $support = SupportController::route($path);
        if ($support !== null && in_array($support[0], $this->publicLanguages, true)) {
            return (new SupportController($this->root, $this->db))->handle($request, $app, $support[0], $support[1], $support[2]);
        }
        $identity = IdentityController::route($path);
        if ($identity !== null && in_array($identity[0], $this->publicLanguages, true)) {
            return (new IdentityController($this->root, $this->db))->handle($request, $app, $identity[0], $identity[1]);
        }
        $admin = AdminController::route($path);
        if ($admin !== null && ($admin[1] === 'brand_logo' || in_array($admin[0], $this->publicLanguages, true))) {
            return (new AdminController($this->root, $this->db))->handle($request, $app, $admin[0], $admin[1]);
        }
        $commerce = CommerceController::route($path);
        if ($commerce !== null && in_array($commerce[0], $this->publicLanguages, true)) {
            return (new CommerceController($this->root, $this->db))->handle($request, $app, $commerce[0], $commerce[1], $commerce[2]);
        }
        $license = LicenseController::route($path);
        if ($license !== null && in_array($license[0], $this->publicLanguages, true)) {
            return (new LicenseController($this->root, $this->db))->handle($request, $app, $license[0], $license[1], $license[2]);
        }
        if ($path === '/') {
            return (new Response())->redirect('/' . $_ENV['DEFAULT_LANGUAGE'] . '/');
        }
        // Only published language pages are routable, never arbitrary Twig loader paths.
        if (!preg_match('#^/([a-z]{2}(?:-[a-zA-Z]{2})?)(?:/[a-zA-Z0-9_-]+)*/?$#D', $path, $match)
            || !in_array($match[1], $this->publicLanguages, true)) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $trimmed = trim($path, '/');
        $page = $this->root . '/pages/' . $trimmed;
        $resolved = \Fonitas\Platform\Configuration\SitePaths::booted()
            ? (\Fonitas\Platform\Configuration\SitePaths::resolve('pages/' . $trimmed . '.twig')
                ?? \Fonitas\Platform\Configuration\SitePaths::resolve('pages/' . $trimmed . '/index.twig'))
            : null;
        $template = $resolved !== null
            ? (str_ends_with($resolved, '/index.twig') ? $trimmed . '/index.twig' : $trimmed . '.twig')
            : (is_file($page . '.twig') ? $trimmed . '.twig' : (is_file($page . '/index.twig') ? $trimmed . '/index.twig' : null));
        if ($template === null) {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $pdo = $this->tryOpenDatabase();
        $content = $app->getTemplateEngine()->render($template, [
            'lang' => $match[1],
            'path' => $path,
            'request' => $request->forTemplate(),
            'get_params' => $request->getQuery(),
            'theme' => $pdo !== null ? ThemeContext::load($this->root, $pdo) : ThemeContext::defaults($this->root),
            'site' => $pdo !== null ? SiteSettingsRepository::loadForView($match[1], $pdo) : SiteSettingsRepository::defaultsForView($match[1]),
            'platform_version' => PlatformVersion::current(),
        ]);
        return new Response($content, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }

    private function tryOpenDatabase(): ?PDO
    {
        try {
            return MySqlConnection::open($this->db);
        } catch (Throwable) {
            return null;
        }
    }
}
