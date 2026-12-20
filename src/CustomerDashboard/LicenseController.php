<?php
declare(strict_types=1);

namespace Fonitas\Platform\CustomerDashboard;

use Fonitas\Platform\FonitasIntegration\{BindingStore, Identifiers, PurchaseAccessClient, PurchaseLink, RemoteConfig};
use Fonitas\Platform\Identity\{AccountRepository, LocalSession, RateLimiter};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Stcms\Core\{Application, Request, Response};

final class LicenseController
{
    public function __construct(private readonly string $root) {}

    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/account/licenses/([0-9a-f-]{36})/subscription/(cancel|resume|change-plan)$#D', $path, $parts)
            && Identifiers::uuid($parts[2])) {
            return [$parts[1], 'subscription/'.$parts[3], $parts[2]];
        }
        if (!preg_match('#^/(en|de)/account/licenses(?:/(attach|[0-9a-f-]{36})(?:/(revoke|billing|invoice|subscription))?)?$#D', $path, $parts)) {
            return null;
        }
        $segment = $parts[2] ?? '';
        $subroute = $parts[3] ?? '';
        if ($segment === '' || $segment === 'attach') {
            return $subroute !== '' ? null : [$parts[1], $segment === '' ? 'list' : 'attach', null];
        }
        return Identifiers::uuid($segment) ? [$parts[1], $subroute !== '' ? $subroute : 'detail', $segment] : null;
    }

    public static function allowsPost(string $path): bool
    {
        return in_array(self::route($path)[1] ?? null, ['attach','revoke','invoice','subscription/cancel','subscription/resume','subscription/change-plan'], true);
    }

    private function render(Application $app, string $lang, string $view, array $data = [], int $status = 200): Response
    {
        return new Response($app->getTemplateEngine()->render('commerce/licenses.twig', [
            'lang' => $lang, 'view' => $view, 'csrf' => $app->getCsrfToken(),
            'theme' => \Fonitas\Platform\Frontend\ThemeContext::load($this->root),
            'site' => \Fonitas\Platform\Administration\SiteSettingsRepository::loadForView($lang),
        ] + $data), $status, [
            'Content-Type'=>'text/html; charset=utf-8','Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer',
        ]);
    }

    public function handle(Request $request, Application $app, string $lang, string $action, ?string $license): Response
    {
        $subMutation = in_array($action, ['subscription/cancel','subscription/resume','subscription/change-plan'], true);
        $mutation = in_array($action, ['attach','revoke','invoice'], true) || $subMutation;
        $method = $request->getMethod();
        if ($mutation ? $method !== 'POST' : !in_array($method, ['GET','HEAD'], true)) {
            return new Response('Method not allowed', 405, ['Allow'=>$mutation ? 'POST' : 'GET, HEAD']);
        }
        try {
            $pdo = MySqlConnection::open();
            if (!(new Schema($pdo,$this->root))->isReady()) {
                return $this->render($app,$lang,'unavailable',[],503);
            }
            $account = (new LocalSession($app->getAuthSession(),new AccountRepository($pdo)))->current();
            if ($account === null) {
                return new Response('',303,['Location'=>'/'.$lang.'/auth/login','Cache-Control'=>'no-store']);
            }
            if ($mutation) {
                $csrf = $_POST['csrf'] ?? null;
                if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                    return new Response('Invalid CSRF token',403);
                }
                if (!(new RateLimiter($pdo))->allow('purchase_grant',$account->email)) {
                    return $this->render($app,$lang,'rate',[],429);
                }
            }
            $config = RemoteConfig::load();
            $bindings = (new BindingStore($this->root))->loadAll($config);
            if ($bindings === []) {
                return $this->render($app,$lang,'unavailable',[],503);
            }
            $byId = [];
            foreach ($bindings as $entry) {
                $byId[$entry->applicationId] = $entry;
            }
            $boundIds = array_keys($byId);
            $multiApp = count($byId) > 1;
            $grants = new PurchaseGrants($pdo);
            if ($action === 'list') {
                return $this->render($app,$lang,'list',[
                    'grants'=>$grants->listForApplications($account->id,$boundIds),
                    'applications'=>$boundIds,
                    'multi_app'=>$multiApp,
                ]);
            }
            $client = new PurchaseAccessClient($config);
            if ($action === 'attach') {
                $link = PurchaseLink::parse($config,$_POST['signed_url'] ?? null);
                if ($link === null) {
                    return $this->render($app,$lang,'invalid',[],400);
                }
                if ($multiApp) {
                    $selectedApp = $_POST['application_id'] ?? null;
                    $binding = Identifiers::uuid($selectedApp) ? ($byId[$selectedApp] ?? null) : null;
                    if ($binding === null) {
                        return $this->render($app,$lang,'invalid',[],400);
                    }
                } else {
                    $binding = $bindings[0];
                }
                // A failed/timed-out attempt cannot lock the purchase against
                // another local customer; uniqueness is customer + app + license.
                $row = $grants->reserve($account->id,$binding->applicationId,$link->licenseId);
                $allowManage = ($_POST['allow_subscription_management'] ?? '') === '1';
                if (!$client->attach($binding,$link,$account->email,$row['grant_token'],$allowManage)) {
                    return $this->render($app,$lang,'not_found',[],404);
                }
                $grants->markAttached($account->id,$binding->applicationId,$link->licenseId,$row['grant_token']);
                return new Response('',303,['Location'=>'/'.$lang.'/account/licenses/'.$link->licenseId,'Cache-Control'=>'no-store','Referrer-Policy'=>'no-referrer']);
            }
            $row = $grants->findForApplications($account->id,$boundIds,$license);
            if ($row === null || !isset($byId[$row['application_id']])) {
                return $this->render($app,$lang,'not_found',[],404);
            }
            $binding = $byId[$row['application_id']];
            if ($action === 'revoke') {
                if (!$client->revoke($binding,$license,$row['grant_token'])) {
                    return $this->render($app,$lang,'unavailable',[],503);
                }
                $grants->forget($account->id,$binding->applicationId,$license,$row['grant_token']);
                return new Response('',303,['Location'=>'/'.$lang.'/account/licenses','Cache-Control'=>'no-store']);
            }
            // HEAD must not change local state or query the remote service.
            if ($method === 'HEAD') {
                return new Response('',200,['Cache-Control'=>'private, no-store']);
            }
            if ($subMutation) {
                $flash = null;
                if ($action === 'subscription/cancel') {
                    $data = $client->cancelSubscription($binding,$license,$row['grant_token']);
                    $flash = 'sub_canceled';
                } elseif ($action === 'subscription/resume') {
                    $data = $client->resumeSubscription($binding,$license,$row['grant_token']);
                    $flash = 'sub_resumed';
                } else {
                    $targetOffer = $_POST['target_offer_id'] ?? null;
                    if (!Identifiers::uuid($targetOffer)) {
                        return $this->render($app,$lang,'invalid',[],400);
                    }
                    $data = $client->changeSubscriptionPlan($binding,$license,$targetOffer,$row['grant_token']);
                    $flash = 'sub_changed';
                }
                if ($data === null) {
                    return $this->render($app,$lang,'billing_not_found',[],404);
                }
                return $this->render($app,$lang,'subscription',[
                    'billing'=>$data,
                    'flash'=>$flash,
                    'plan_offers'=>$this->recurringOffers($config,$binding,$boundIds,$lang),
                ]);
            }
            if (in_array($action, ['billing','invoice','subscription'], true)) {
                if ($action === 'invoice') {
                    $invoice = $_POST['invoice_id'] ?? null;
                    if (!PurchaseAccessClient::validInvoiceId($invoice)) {
                        return $this->render($app,$lang,'invalid_invoice',[],400);
                    }
                    $data = $client->invoice($binding,$license,$invoice,$row['grant_token']);
                } else {
                    $data = $action === 'billing' ? $client->billing($binding,$license,$row['grant_token']) : $client->subscription($binding,$license,$row['grant_token']);
                }
                if ($data === null) {
                    return $this->render($app,$lang,'billing_not_found',[],404);
                }
                $extra = [];
                if ($action === 'subscription' && ($data['can_manage'] ?? false) === true) {
                    $extra['plan_offers'] = $this->recurringOffers($config,$binding,$boundIds,$lang);
                }
                return $this->render($app,$lang,$action,['billing'=>$data] + $extra);
            }
            $data = $client->view($binding,$license,$row['grant_token']);
            if ($data === null) {
                return $this->render($app,$lang,'not_found',['license_id'=>$license],404);
            }
            $grants->markAttached($account->id,$binding->applicationId,$license,$row['grant_token']);
            return $this->render($app,$lang,'detail',['purchase'=>$data]);
        } catch (\Throwable $e) {
            error_log('Purchase access unavailable: '.get_class($e));
            return $this->render($app,$lang,'unavailable',[],503);
        }
    }

    /** @param list<string> $boundIds */
    private function recurringOffers(RemoteConfig $config, \Fonitas\Platform\FonitasIntegration\Binding $binding, array $boundIds, string $lang): array
    {
        try {
            $catalogue = (new \Fonitas\Platform\FonitasIntegration\FonitasClient($config))->catalogue($binding, $boundIds);
            $offers = [];
            foreach ($catalogue->offers as $offer) {
                if ($offer->amountMinor > 0 && $offer->period !== 'ONE_TIME') {
                    $offers[] = $offer->forView($lang);
                }
            }
            return $offers;
        } catch (\Throwable) {
            return [];
        }
    }
}
