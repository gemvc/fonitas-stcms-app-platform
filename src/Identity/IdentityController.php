<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

use Fonitas\Platform\Installation\MySqlConnection;
use Fonitas\Platform\Installation\Schema;
use Fonitas\Platform\Mail\AccountMailQueue;
use Fonitas\Platform\Mail\MailConfiguration;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\Application;
use Gemvc\Stcms\Core\Request;
use Gemvc\Stcms\Core\Response;
use PDO;

final class IdentityController
{
    private const AUTH_ACTIONS = ['register','login','forgot','verify','reset','logout'];

    private ?PDO $requestPdo = null;

    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** Only explicit module routes, not arbitrary template or action paths. */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/auth/([a-z]+)$#D', $path, $parts)
            && in_array($parts[2], self::AUTH_ACTIONS, true)) {
            return [$parts[1], $parts[2]];
        }
        if (preg_match('#^/(en|de)/account(?:/(owner))?$#D', $path, $parts)) {
            return [$parts[1], isset($parts[2]) ? 'owner' : 'account'];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $route = self::route($path);
        return $route !== null && in_array($route[1], self::AUTH_ACTIONS, true);
    }

    private function render(Application $app, string $lang, string $action, ?string $notice = null, int $status = 200, ?Account $account = null, array $extra = []): Response
    {
        $content = $app->getTemplateEngine()->render('identity/form.twig', [
            'lang' => $lang,
            'action' => $action,
            'csrf' => $app->getCsrfToken(),
            'notice' => $notice,
            'account' => $account?->forView(),
            'theme' => $this->requestPdo !== null
                ? \Fonitas\Platform\Frontend\ThemeContext::load($this->root, $this->requestPdo)
                : \Fonitas\Platform\Frontend\ThemeContext::defaults($this->root),
            'site' => $this->requestPdo !== null
                ? \Fonitas\Platform\Administration\SiteSettingsRepository::loadForView($lang, $this->requestPdo)
                : \Fonitas\Platform\Administration\SiteSettingsRepository::defaultsForView($lang),
        ] + $extra);
        return new Response($content, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function redirect(string $lang, string $path): Response
    {
        return new Response('', 303, ['Location' => '/' . $lang . '/' . $path, 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function handle(Request $request, Application $app, string $lang, string $action): Response
    {
        $method = $request->getMethod();
        if (!in_array($method, ['GET','HEAD','POST'], true) || ($action === 'logout' && $method !== 'POST')
            || ($method === 'POST' && !in_array($action, self::AUTH_ACTIONS, true))) {
            return new Response('Method not allowed', 405, ['Allow' => $action === 'logout' ? 'POST' : 'GET, HEAD']);
        }

        // All dynamic identity routes fail closed before any operation if the expected schema is not installed.
        try {
            $pdo = MySqlConnection::open($this->db);
            $this->requestPdo = $pdo;
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Identity unavailable', 503);
            }
            MailConfiguration::load();
        } catch (\Throwable $e) {
            error_log('Local identity unavailable: ' . get_class($e));
            return new Response('Identity unavailable', 503);
        }
        $repo = new AccountRepository($pdo);
        $session = new LocalSession($app->getAuthSession(), $repo);
        $rate = new RateLimiter($pdo);
        $service = new IdentityService($repo, new AccountMailQueue($pdo));

        if ($action === 'account' || $action === 'owner') {
            if ($action === 'owner') {
                $auth = \Fonitas\Platform\PanelAuth\PanelAuthContext::authorize($this->root, $app, $pdo, 'system');
                if ($auth['principal'] === null && $auth['account'] === null) {
                    return \Fonitas\Platform\PanelAuth\PanelAuthContext::staffLoginRedirect($lang);
                }
                if (!$auth['allowed'] || $auth['principal'] === null) {
                    return $this->render($app, $lang, 'account', 'forbidden', 403, $auth['account'] ?? $auth['principal']?->toCompatAccount());
                }
                $account = $auth['account'] ?? $auth['principal']->toCompatAccount();
            } else {
                $account = $session->current();
                if ($account === null) {
                    return $this->redirect($lang, 'auth/login');
                }
            }
            $extra = [];
            if ($action === 'owner') {
                $bound = [];
                try {
                    $config = \Fonitas\Platform\FonitasIntegration\RemoteConfig::load();
                    foreach ((new \Fonitas\Platform\FonitasIntegration\BindingStore($this->root))->loadAll($config) as $binding) {
                        $bound[] = $binding->applicationId;
                    }
                } catch (\Throwable) {
                    $bound = [];
                }
                $extra['bound_applications'] = $bound;
            }
            return $this->render($app, $lang, $action, null, 200, $account, $extra);
        }

        if ($method !== 'POST') {
            if (($action === 'verify' || $action === 'reset') && array_key_exists('token', $_GET)) {
                $token = Credentials::token($_GET['token']);
                // Do not change pending session state on HEAD/link prefetch or consume a token on GET.
                if ($method === 'GET') {
                    $app->getAuthSession()->set('fonitas_pending_' . $action, $token);
                }
                return $this->redirect($lang, 'auth/' . $action);
            }
            if ($action === 'verify' || $action === 'reset') {
                $token = Credentials::token($app->getAuthSession()->data()['fonitas_pending_' . $action] ?? null);
                if ($token === null) {
                    return $this->render($app, $lang, $action, 'invalid_token', 400);
                }
            }
            return $this->render($app, $lang, $action);
        }

        $csrf = $_POST['csrf'] ?? null;
        if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
            return new Response('Invalid CSRF token', 403);
        }
        if ($action === 'logout') {
            $session->signOut();
            return $this->redirect($lang, 'auth/login');
        }
        if ($action === 'verify' || $action === 'reset') {
            $token = Credentials::token($app->getAuthSession()->data()['fonitas_pending_' . $action] ?? null);
            if (!$rate->allow($action)) {
                return $this->render($app, $lang, $action, 'rate', 429);
            }
            $password = $_POST['password'] ?? null;
            if ($token === null) {
                return $this->render($app, $lang, $action, 'invalid_token', 400);
            }
            if (!Credentials::validPassword($password) || $password !== ($_POST['confirmation'] ?? null)) {
                return $this->render($app, $lang, $action, 'password', 422);
            }
            if (!$repo->complete($token, $action, $password)) {
                $app->getAuthSession()->set('fonitas_pending_' . $action, null);
                return $this->render($app, $lang, $action, 'invalid_token', 400);
            }
            $session->signOut();
            return $this->render($app, $lang, 'login', 'password_saved');
        }

        $email = Credentials::email($_POST['email'] ?? null);
        if (!$rate->allow($action, $email)) {
            // Email-request throttles use the same response regardless of account existence.
            return $action === 'login' ? $this->render($app, $lang, $action, 'rate', 429)
                : $this->render($app, $lang, $action, 'sent');
        }
        if ($action === 'login') {
            $account = $service->authenticate($email ?? 'invalid@invalid.invalid', $_POST['password'] ?? null);
            if ($email === null || $account === null) {
                return $this->render($app, $lang, 'login', 'login_failed', 401);
            }
            $session->signIn($account);
            return $this->redirect($lang, 'account');
        }
        if ($email === null) {
            return $this->render($app, $lang, $action, 'email', 422);
        }
        $service->requestEmail($email, $lang, $action === 'register' ? 'verify' : 'reset');
        return $this->render($app, $lang, $action, 'sent');
    }
}
