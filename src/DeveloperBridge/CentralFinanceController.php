<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\FonitasIntegration\{ContractError, RemoteConfig};
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Identity\{Account, AccountRepository, LocalSession, Role};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * Owner-only M9 Finance, Sales Analytics & Fonitas Payouts Dashboard (/{lang}/admin/finance).
 * Consumes /finance/revenue, /finance/refunds, /finance/calculations, /settlements,
 * /settlements/{id}/generate-statement, /request-payment, and /retry-payment via the M5 Bridge.
 */
final class CentralFinanceController
{
    private const UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string, 2: array<string, string>}|null */
    public static function route(string $path): ?array
    {
        $uuid = self::UUID;
        if (preg_match('#^/(en|de)/admin/finance$#D', $path, $m)) {
            return [$m[1], 'dashboard', []];
        }
        if (preg_match('#^/(en|de)/admin/finance/calculations/create$#D', $path, $m)) {
            return [$m[1], 'calculation_create', []];
        }
        if (preg_match('#^/(en|de)/admin/finance/refunds/create$#D', $path, $m)) {
            return [$m[1], 'refund_create', []];
        }
        if (preg_match('#^/(en|de)/admin/finance/settlements/calculate$#D', $path, $m)) {
            return [$m[1], 'settlement_calculate', []];
        }
        if (preg_match('#^/(en|de)/admin/finance/settlements/(' . $uuid . ')/generate-statement$#D', $path, $m)) {
            return [$m[1], 'statement_generate', ['settlement_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/finance/settlements/(' . $uuid . ')/request-payment$#D', $path, $m)) {
            return [$m[1], 'payment_request', ['settlement_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/finance/settlements/(' . $uuid . ')/retry-payment$#D', $path, $m)) {
            return [$m[1], 'payment_retry', ['settlement_id' => $m[2]]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $r = self::route($path);
        return $r !== null && $r[1] !== 'dashboard';
    }

    /** @param array<string, string> $params */
    public function handle(Request $request, Application $app, string $lang, string $action, array $params): Response
    {
        $method = $request->getMethod();
        $postOnly = $action !== 'dashboard';
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)
            || ($postOnly && $method !== 'POST')
            || (!$postOnly && $method === 'POST')) {
            return new Response('Method not allowed', 405, ['Allow' => $postOnly ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Finance dashboard unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Central finance controller unavailable: ' . get_class($e));
            return new Response('Finance dashboard unavailable', 503);
        }

        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $auth = \Fonitas\Platform\PanelAuth\PanelAuthContext::authorize($this->root, $app, $pdo, 'finance');
        if ($auth['principal'] === null && $auth['account'] === null) {
            return \Fonitas\Platform\PanelAuth\PanelAuthContext::staffLoginRedirect($lang);
        }
        if (!$auth['allowed'] || $auth['principal'] === null) {
            return \Fonitas\Platform\PanelAuth\PanelAuthContext::forbiddenResponse($app, $lang, $this->root, $pdo, $site, $auth['account'], $auth['principal']);
        }
        $panelCtx = new \Fonitas\Platform\PanelAuth\PanelAuthContext($this->root, $app->getAuthSession());
        $account = $auth['account'] ?? $auth['principal']->toCompatAccount();

        try {
            $config = RemoteConfig::load();
            $store = $panelCtx->centralSessionStore($auth['account']);
            $api = new CentralApiClient($config);
            $finance = new CentralFinanceClient($api);
        } catch (ContractError|CentralBridgeError $e) {
            error_log('Central finance config error: ' . get_class($e));
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=config_error');
        }

        $session = $store->load($panelCtx->ownerKey($auth['account']), $config->base);
        if ($session === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
        }
        $session = InstallationOrganization::pinSession($this->root, $session, $store, $auth['principal']);

        $baseUrl = '/' . $lang . '/admin/finance';
        if ($postOnly) {
            $post = $request->getPost();
            if (!$app->verifyCsrfToken(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
                return $this->redirect($baseUrl . '?notice=csrf_invalid');
            }
            return $this->handlePost($action, $params, $post, $session, $store, $finance, $lang, $baseUrl);
        }

        $query = $request->getQuery();
        $notice = $this->sanitizeNotice($query['notice'] ?? null);
        $filterAppId = $this->sanitizeUuid($query['application_id'] ?? null);
        $calculationId = $this->sanitizeUuid($query['calculation_id'] ?? null);

        $applications = [];
        $revenues = [];
        $settlements = [];

        try {
            $appsRes = $api->listApplications($session, $store);
            $session = $appsRes['session'];
            $applications = $appsRes['items'];
            if ($session->organizationId !== null) {
                $selectedOrg = $session->organizationId;
                $applications = array_values(array_filter(
                    $applications,
                    static fn (array $item): bool => $item['organization_id'] === '' || $item['organization_id'] === $selectedOrg,
                ));
            }

            $revRes = $finance->listRevenue($session, $filterAppId, $store);
            $session = $revRes['session'];
            $revenues = $revRes['items'];

            $setRes = $finance->listSettlements($session, $store);
            $session = $setRes['session'];
            $settlements = $setRes['items'];
            if ($session->organizationId !== null) {
                $selectedOrg = $session->organizationId;
                $settlements = array_values(array_filter(
                    $settlements,
                    static fn (array $item): bool => $item['organization_id'] === '' || $item['organization_id'] === $selectedOrg,
                ));
            }
        } catch (CentralBridgeError $e) {
            if ($e->errorCode === 'session_expired') {
                $store->clear();
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
            }
            $notice = $e->errorCode;
        }

        return $this->html($app->getTemplateEngine()->render('developer_bridge/finance.twig', [
            'lang' => $lang,
            'section' => 'finance',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'central' => $session->forView(),
            'applications' => $applications,
            'filter_app_id' => $filterAppId,
            'calculation_id' => $calculationId,
            'revenues' => $revenues,
            'settlements' => $settlements,
            'summaries' => CentralFinanceClient::summarizeSettlements($settlements),
            'payment_methods' => CentralFinanceClient::PAYMENT_METHODS,
            'notice' => $notice,
        ]));
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $post
     */
    private function handlePost(
        string $action,
        array $params,
        array $post,
        CentralSession $session,
        CentralSessionStore $store,
        CentralFinanceClient $finance,
        string $lang,
        string $baseUrl,
    ): Response {
        try {
            return match ($action) {
                'calculation_create' => (function () use ($session, $store, $finance, $post, $baseUrl): Response {
                    $res = $finance->calculateRevenue($session, $post, $store);
                    return $this->redirect($baseUrl . '?notice=calculation_created&calculation_id=' . rawurlencode($res['calculation']['id']) . '#settlements');
                })(),
                'refund_create' => (function () use ($session, $store, $finance, $post, $baseUrl): Response {
                    $finance->recordRefund($session, $post, $store);
                    return $this->redirect($baseUrl . '?notice=refund_recorded#revenue');
                })(),
                'settlement_calculate' => (function () use ($session, $store, $finance, $post, $baseUrl): Response {
                    $calcId = is_string($post['calculation_id'] ?? null) ? trim($post['calculation_id']) : '';
                    $finance->calculateSettlement($session, $calcId, $store);
                    return $this->redirect($baseUrl . '?notice=settlement_calculated#settlements');
                })(),
                'statement_generate' => (function () use ($session, $store, $finance, $params, $baseUrl): Response {
                    $finance->generateStatement($session, $params['settlement_id'], $store);
                    return $this->redirect($baseUrl . '?notice=statement_generated#settlements');
                })(),
                'payment_request' => (function () use ($session, $store, $finance, $params, $post, $baseUrl): Response {
                    $method = is_string($post['payment_method'] ?? null) ? $post['payment_method'] : 'BANK_TRANSFER';
                    $finance->requestPayment($session, $params['settlement_id'], $method, $store);
                    return $this->redirect($baseUrl . '?notice=payment_requested#settlements');
                })(),
                'payment_retry' => (function () use ($session, $store, $finance, $params, $baseUrl): Response {
                    $finance->retryPayment($session, $params['settlement_id'], $store);
                    return $this->redirect($baseUrl . '?notice=payment_retried#settlements');
                })(),
                default => new Response('Not found', 404, ['Cache-Control' => 'no-store']),
            };
        } catch (CentralBridgeError $e) {
            if ($e->errorCode === 'session_expired') {
                $store->clear();
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
            }
            return $this->redirect($baseUrl . '?notice=' . rawurlencode($e->errorCode));
        }
    }

    private function sanitizeUuid(mixed $raw): ?string
    {
        if (!is_string($raw) || preg_match('#^' . self::UUID . '$#D', $raw) !== 1) {
            return null;
        }
        return $raw;
    }

    private function sanitizeNotice(mixed $raw): ?string
    {
        if (!is_string($raw) || !preg_match('/^[a-z0-9_]{1,40}$/D', $raw)) {
            return null;
        }
        return $raw;
    }

    private function redirect(string $location): Response
    {
        return new Response('', 303, ['Location' => $location, 'Cache-Control' => 'no-store, private']);
    }

    private function html(string $body, int $status = 200): Response
    {
        return new Response($body, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
