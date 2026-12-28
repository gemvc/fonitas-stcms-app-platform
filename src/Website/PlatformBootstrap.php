<?php

declare(strict_types=1);

namespace Fonitas\Platform\Website;

use Fonitas\Platform\Configuration\SitePaths;
use Gemvc\Stcms\Core\{Application, Bootstrap, TemplateEngine};

/** Boots STCMS with site-first Twig paths and package fallbacks. */
final class PlatformBootstrap
{
    public static function createApplication(string $siteRoot, PublicRouter $router): Application
    {
        $bootstrap = new Bootstrap($siteRoot);
        $config = $bootstrap->getConfig();
        $engine = new TemplateEngine(
            SitePaths::loaderPaths(),
            $siteRoot,
            $config['APP_ENV'],
            $config['VITE_BASE_URL'],
        );
        return new Application(
            $router,
            $engine,
            null,
            $bootstrap->createServiceGateway(),
        );
    }
}
