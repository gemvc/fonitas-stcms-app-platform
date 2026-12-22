<?php

declare(strict_types=1);

namespace Fonitas\Platform\Frontend;

use Fonitas\Platform\Identity\{AccountRepository, LocalSession, Role};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};

/**
 * Owner-only appearance customization panel.
 * Allows selecting from installed templates, 10 color palettes, 10 font palettes, and brand metadata.
 */
final class AppearanceController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    public static function route(string $path): ?string
    {
        if (preg_match('#^/(en|de)/account/owner/appearance$#D', $path, $parts)) {
            return $parts[1];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        return self::route($path) !== null;
    }

    private function render(Application $app, string $lang, array $data, int $status = 200): Response
    {
        return new Response($app->getTemplateEngine()->render('owner/appearance.twig', [
            'lang' => $lang,
            'csrf' => $app->getCsrfToken(),
        ] + $data), $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function handle(Request $request, Application $app, string $lang): Response
    {
        $method = $request->getMethod();
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            return new Response('Method not allowed', 405, ['Allow' => 'GET, HEAD, POST']);
        }
        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Appearance settings unavailable', 503);
            }
        } catch (\Throwable $e) {
            error_log('Appearance settings unavailable: ' . get_class($e));
            return new Response('Appearance settings unavailable', 503);
        }

        $auth = \Fonitas\Platform\PanelAuth\PanelAuthContext::authorize($this->root, $app, $pdo, 'content');
        if ($auth['principal'] === null && $auth['account'] === null) {
            return \Fonitas\Platform\PanelAuth\PanelAuthContext::staffLoginRedirect($lang);
        }
        if (!$auth['allowed'] || $auth['principal'] === null) {
            return new Response('Forbidden', 403, ['Cache-Control' => 'no-store, private']);
        }
        $account = $auth['account'] ?? $auth['principal']->toCompatAccount();

        $registry = new ThemeRegistry($this->root);
        $repo = new AppearanceRepository($pdo);
        $notice = null;
        $status = 200;

        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
            $template = $_POST['template_slug'] ?? '';
            $color = $_POST['color_palette'] ?? '';
            $font = $_POST['font_palette'] ?? '';
            $brand = AppearanceSettings::validText($_POST['brand_name'] ?? null, 1, 120);
            $tagline = AppearanceSettings::validText($_POST['tagline'] ?? '', 0, 255);

            $packageManager = new ThemePackageManager($this->root);
            if (!$registry->hasTemplate($template)
                || !$packageManager->validateInstalledTheme($template)
                || !$registry->hasColorPalette($color)
                || !$registry->hasFontPalette($font)
                || $brand === null
                || $tagline === null) {
                $notice = 'invalid';
                $status = 422;
            } else {
                $repo->save(new AppearanceSettings($template, $color, $font, $brand, $tagline));
                $notice = 'saved';
            }
        }

        $current = $repo->load();
        return $this->render($app, $lang, [
            'theme' => $current->forView($registry),
            'templates' => $registry->templates(),
            'color_palettes' => ThemeRegistry::COLOR_PALETTES,
            'font_palettes' => ThemeRegistry::FONT_PALETTES,
            'notice' => $notice,
            'account' => $account->forView(),
        ], $status);
    }
}
