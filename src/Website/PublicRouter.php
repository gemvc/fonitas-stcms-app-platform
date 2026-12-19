<?php

declare(strict_types=1);

namespace Fonitas\Platform\Website;

use Fonitas\Platform\Frontend\{AppearanceController, ThemeContext};
use Fonitas\Platform\Identity\IdentityController;
use Fonitas\Platform\CustomerDashboard\CommerceController;
use Fonitas\Platform\CustomerDashboard\LicenseController;
use Gemvc\Stcms\Core\Application;
use Gemvc\Stcms\Core\MultilingualRouter;
use Gemvc\Stcms\Core\Request;
use Gemvc\Stcms\Core\Response;

final class PublicRouter extends MultilingualRouter
{
    public function __construct(private readonly string $root, private readonly array $publicLanguages)
    {
        parent::__construct($publicLanguages);
    }

    public function handle(Request $request, Application $app): Response
    {
        $path = $request->getPath();
        $appearanceLang = AppearanceController::route($path);
        if ($appearanceLang !== null && in_array($appearanceLang, $this->publicLanguages, true)) {
            return (new AppearanceController($this->root))->handle($request, $app, $appearanceLang);
        }
        $identity = IdentityController::route($path);
        if ($identity !== null && in_array($identity[0], $this->publicLanguages, true)) {
            return (new IdentityController($this->root))->handle($request, $app, $identity[0], $identity[1]);
        }
        $commerce = CommerceController::route($path);
        if ($commerce !== null && in_array($commerce[0], $this->publicLanguages, true)) {
            return (new CommerceController($this->root))->handle($request, $app, $commerce[0], $commerce[1], $commerce[2]);
        }
        $license = LicenseController::route($path);
        if ($license !== null && in_array($license[0], $this->publicLanguages, true)) {
            return (new LicenseController($this->root))->handle($request, $app, $license[0], $license[1], $license[2]);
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
        if (is_file($page . '.twig')) {
            $template = $trimmed . '.twig';
        } elseif (is_file($page . '/index.twig')) {
            $template = $trimmed . '/index.twig';
        } else {
            return new Response('Not found', 404, ['Cache-Control' => 'no-store']);
        }
        $content = $app->getTemplateEngine()->render($template, [
            'lang' => $match[1],
            'path' => $path,
            'theme' => ThemeContext::load($this->root),
        ]);
        return new Response($content, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
