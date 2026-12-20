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
        if (preg_match('#^/(en|de)/(shop|shop/checkout|account/commerce|account/commerce/reconcile|account/commerce/replace)$#D', $path, $parts)) {
            return [$parts[1], $parts[2], null];
        }
        if (preg_match('#^/(en|de)/shop/([0-9a-f-]{36})(?:/(checkout))?$#D', $path, $parts)
            && Identifiers::uuid($parts[2])) {
            return [$parts[1], isset($parts[3]) ? 'shop/checkout' : 'shop', $parts[2]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        return in_array(self::route($path)[1] ?? null, ['shop/checkout','account/commerce/reconcile','account/commerce/replace'], true);
    }

    private function render(Application $app, string $lang, string $view, array $data = [], int $status = 200): Response
    {
        return new Response($app->getTemplateEngine()->render('commerce/view.twig', [
            'lang' => $lang, 'view' => $view, 'csrf' => $app->getCsrfToken(),
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root),
            'site' => \Fonitas\Platform\Administration\SiteSettingsRepository::loadForView($lang),
        ] + $data), $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** @param array<string, \Fonitas\Platform\FonitasIntegration\Binding> $byId */
    private static function resolveBinding(array $byId, ?string $routeApplicationId, mixed $postApplicationId): ?\Fonitas\Platform\FonitasIntegration\Binding
    {
        if ($routeApplicationId !== null) {
            return $byId[$routeApplicationId] ?? null;
        }
        if (count($byId) === 1) {
            // Single-app installation: never let browser input override the sole bound application.
            return array_values($byId)[0];
        }
        if (!Identifiers::uuid($postApplicationId)) {
            return null;
        }
        return $byId[$postApplicationId] ?? null;
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?string $applicationId = null): Response
    {
        $checkout = $action === 'shop/checkout';
        $reconcile = $action === 'account/commerce/reconcile';
        $replace = $action === 'account/commerce/replace';
        $post = $checkout || $reconcile || $replace;
        $method = $request->getMethod();
        if ($post ? $method !== 'POST' : !in_array($method, ['GET','HEAD'], true)) {
            return new Response('Method not allowed', 405, ['Allow' => $post ? 'POST' : 'GET, HEAD']);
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
            if ($post) {
                $csrf = $_POST['csrf'] ?? null;
                if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                    return new Response('Invalid CSRF token', 403);
                }
                $offerId = $_POST['offer_id'] ?? null;
                if (!Identifiers::uuid($offerId)) {
                    return $this->render($app, $lang, 'not_found', [], 404);
                }
                $rateBucket = $reconcile ? 'checkout_reconcile' : ($replace ? 'checkout_replace' : 'checkout');
                if (!(new RateLimiter($pdo))->allow($rateBucket, $account->email)) {
                    return $this->render($app, $lang, 'rate', [], 429);
                }
            }
            $config = RemoteConfig::load();
            $bindings = (new BindingStore($this->root))->loadAll($config);
            if ($bindings === []) {
                return $this->render($app, $lang, 'unavailable', [], 503);
            }
            $byId = [];
            foreach ($bindings as $entry) {
                $byId[$entry->applicationId] = $entry;
            }
            $boundIds = array_keys($byId);
            $multiApp = count($byId) > 1;
            $attempts = new CheckoutAttempts($pdo);
            if ($action === 'account/commerce') {
                return $this->render($app, $lang, 'history', [
                    'attempts' => $attempts->historyForApplications($account->id, $boundIds),
                    'multi_app' => $multiApp,
                ]);
            }
            $client = new FonitasClient($config);
            if ($reconcile || $replace) {
                $binding = self::resolveBinding($byId, null, $_POST['application_id'] ?? null);
                if ($binding === null) {
                    return $this->render($app, $lang, 'not_found', [], 404);
                }
                // A server-side journal row is required: no browser-supplied key, email or checkout ID.
                $attempt = $attempts->find($account, $binding->applicationId, $offerId);
                if ($attempt === null) {
                    return $this->render($app, $lang, 'not_found', [], 404);
                }
                if ($replace) {
                    $replacementKey = bin2hex(random_bytes(32));
                    $receipt = $client->replaceCheckout($binding, $offerId, $account->email, $attempt['idempotency_key'], $replacementKey);
                    if ($receipt === null) {
                        return $this->render($app, $lang, 'replace_unavailable', [], 409);
                    }
                    $attempts->replaceAttempt((int) $attempt['id'], $replacementKey, $receipt);
                    return $this->render($app, $lang, 'receipt', ['reference' => $receipt->id, 'checkout_url' => $receipt->url]);
                }
                $state = $client->reconcile($binding, $offerId, $account->email, $attempt['idempotency_key']);
                if ($state === null) {
                    return $this->render($app, $lang, 'reconcile_missing', [], 404);
                }
                // Compare-and-record rejects a changed checkout ID or provider; never overwrite a conflict.
                $attempts->record((int) $attempt['id'], $state->receipt);
                return $this->render($app, $lang, 'reconciled', [
                    'reference' => $state->receipt->id, 'checkout_url' => $state->receipt->url,
                    'checkout_status' => $state->status, 'paid_at' => $state->paidAt,
                    'application_id' => $binding->applicationId, 'offer_id' => $offerId,
                ]);
            }
            if ($action === 'shop' && $applicationId === null && $multiApp) {
                $catalogues = [];
                foreach ($bindings as $entry) {
                    $catalogue = $client->catalogue($entry, $boundIds);
                    $catalogues[] = [
                        'application_id' => $catalogue->application->id,
                        'application' => $catalogue->application->name,
                        'offers' => array_map(static fn ($offer) => $offer->forView($lang), $catalogue->offers),
                    ];
                }
                return $this->render($app, $lang, 'multi_catalogue', [
                    'signed_in' => $account !== null,
                    'catalogues' => $catalogues,
                ]);
            }
            $binding = self::resolveBinding($byId, $applicationId, $_POST['application_id'] ?? null);
            if ($binding === null) {
                return $this->render($app, $lang, 'not_found', [], 404);
            }
            $catalogue = $client->catalogue($binding, $boundIds);
            if ($action === 'shop') {
                return $this->render($app, $lang, 'catalogue', [
                    'application_id' => $catalogue->application->id,
                    'application' => $catalogue->application->name,
                    'signed_in' => $account !== null,
                    'multi_app' => $multiApp,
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
