<?php
declare(strict_types=1);

namespace Fonitas\Platform\CustomerDashboard;

use Fonitas\Platform\FonitasIntegration\{BindingStore, FonitasClient, Identifiers, RemoteConfig};
use Fonitas\Platform\Identity\{AccountRepository, LocalSession, RateLimiter};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Stcms\Core\{Application, Request, Response};

final class CommerceController
{
    public function __construct(private readonly string $root) {}

    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/(shop|shop/checkout|account/commerce)$#D', $path, $parts)) {
            return [$parts[1], $parts[2]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        return (self::route($path)[1] ?? null) === 'shop/checkout';
    }

    private function render(Application $app, string $lang, string $view, array $data = [], int $status = 200): Response
    {
        return new Response($app->getTemplateEngine()->render('commerce/view.twig', [
            'lang' => $lang, 'view' => $view, 'csrf' => $app->getCsrfToken(),
        ] + $data), $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function handle(Request $request, Application $app, string $lang, string $action): Response
    {
        $checkout = $action === 'shop/checkout';
        $method = $request->getMethod();
        if ($checkout ? $method !== 'POST' : !in_array($method, ['GET','HEAD'], true)) {
            return new Response('Method not allowed', 405, ['Allow' => $checkout ? 'POST' : 'GET, HEAD']);
        }
        try {
            $pdo = MySqlConnection::open();
            if (!(new Schema($pdo, $this->root))->isReady()) {
                return $this->render($app, $lang, 'unavailable', [], 503);
            }
            $account = (new LocalSession($app->getAuthSession(), new AccountRepository($pdo)))->current();
            if ($action !== 'shop' && $account === null) {
                return new Response('', 303, ['Location' => '/' . $lang . '/auth/login', 'Cache-Control' => 'no-store']);
            }
            if ($checkout) {
                $csrf = $_POST['csrf'] ?? null;
                if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                    return new Response('Invalid CSRF token', 403);
                }
                $offerId = $_POST['offer_id'] ?? null;
                if (!Identifiers::uuid($offerId)) {
                    return $this->render($app, $lang, 'not_found', [], 404);
                }
                if (!(new RateLimiter($pdo))->allow('checkout', $account->email)) {
                    return $this->render($app, $lang, 'rate', [], 429);
                }
            }
            $config = RemoteConfig::load();
            $binding = (new BindingStore($this->root))->load($config);
            if ($binding === null) {
                return $this->render($app, $lang, 'unavailable', [], 503);
            }
            $attempts = new CheckoutAttempts($pdo);
            if ($action === 'account/commerce') {
                return $this->render($app, $lang, 'history', ['attempts' => $attempts->history($account->id, $binding->applicationId)]);
            }
            $client = new FonitasClient($config);
            $catalogue = $client->catalogue($binding);
            if ($action === 'shop') {
                return $this->render($app, $lang, 'catalogue', [
                    'application' => $catalogue->application->name,
                    'signed_in' => $account !== null,
                    'offers' => array_map(static fn ($offer) => $offer->forView($lang), $catalogue->offers),
                ]);
            }
            $offer = $catalogue->find($offerId);
            if ($offer === null) {
                return $this->render($app, $lang, 'not_found', [], 404);
            }
            // Persist first. A timeout/retry must never generate a second logical purchase.
            $attempt = $attempts->reserve($account, $binding->applicationId, $offer->id);
            $receipt = $client->checkout($binding, $offer, $account->email, $attempt['idempotency_key']);
            $attempts->record((int) $attempt['id'], $receipt);
            return $this->render($app, $lang, 'receipt', ['reference' => $receipt->id, 'checkout_url' => $receipt->url]);
        } catch (\Throwable $e) {
            // Do not log request data, upstream bodies, raw URLs, or installation secrets.
            error_log('Commerce unavailable: ' . get_class($e));
            return $this->render($app, $lang, 'unavailable', [], 503);
        }
    }
}
