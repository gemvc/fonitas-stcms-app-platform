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
 * Owner-only M10 Central Fonitas Marketing Campaigns & Developer-to-Fonitas Support Controller.
 * Routes:
 * - /{lang}/admin/fonitas/marketing (requests, campaigns, channels, promotions, discount codes, influencer attributions)
 * - /{lang}/admin/fonitas/support (direct Developer -> Fonitas workspaces, tickets, and messages)
 */
final class CentralGrowthSupportController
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
        if (preg_match('#^/(en|de)/admin/fonitas/marketing$#D', $path, $m)) {
            return [$m[1], 'marketing_dashboard', []];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/marketing/requests/create$#D', $path, $m)) {
            return [$m[1], 'request_create', []];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/marketing/requests/(' . $uuid . ')/submit$#D', $path, $m)) {
            return [$m[1], 'request_submit', ['request_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/marketing/campaigns/create$#D', $path, $m)) {
            return [$m[1], 'campaign_create', []];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/marketing/campaigns/(' . $uuid . ')/(channels|promotions|discount-codes)$#D', $path, $m)) {
            return [$m[1], 'campaign_' . str_replace('-', '_', $m[3]), ['campaign_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/support$#D', $path, $m)) {
            return [$m[1], 'support_dashboard', []];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/support/workspaces/(' . $uuid . ')/tickets/create$#D', $path, $m)) {
            return [$m[1], 'ticket_create', ['workspace_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/support/tickets/(' . $uuid . ')/messages$#D', $path, $m)) {
            return [$m[1], 'ticket_message', ['ticket_id' => $m[2]]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $r = self::route($path);
        return $r !== null && !in_array($r[1], ['marketing_dashboard', 'support_dashboard'], true);
    }

    /** @param array<string, string> $params */
    public function handle(Request $request, Application $app, string $lang, string $action, array $params): Response
    {
        $method = $request->getMethod();
        $postOnly = !in_array($action, ['marketing_dashboard', 'support_dashboard'], true);
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)
            || ($postOnly && $method !== 'POST')
            || (!$postOnly && $method === 'POST')) {
            return new Response('Method not allowed', 405, ['Allow' => $postOnly ? 'POST' : 'GET, HEAD']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Central workspace unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Central growth/support controller unavailable: ' . get_class($e));
            return new Response('Central workspace unavailable', 503);
        }

        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $auth = \Fonitas\Platform\PanelAuth\PanelAuthContext::authorize($this->root, $app, $pdo, 'system');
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
            $client = new CentralGrowthSupportClient($api);
        } catch (ContractError|CentralBridgeError $e) {
            error_log('Central growth/support config error: ' . get_class($e));
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=config_error');
        }

        $session = $store->load($panelCtx->ownerKey($auth['account']), $config->base);
        if ($session === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
        }
        $session = InstallationOrganization::pinSession($this->root, $session, $store, $auth['principal']);

        $isSupport = in_array($action, ['support_dashboard', 'ticket_create', 'ticket_message'], true);
        $baseUrl = '/' . $lang . '/admin/fonitas/' . ($isSupport ? 'support' : 'marketing');

        if ($postOnly) {
            $post = $request->getPost();
            if (!$app->verifyCsrfToken(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
                return $this->redirect($baseUrl . '?notice=csrf_invalid');
            }
            return $this->handlePost($action, $params, $post, $session, $store, $client, $lang, $baseUrl);
        }

        $query = $request->getQuery();
        $notice = $this->sanitizeNotice($query['notice'] ?? null);
        if ($action === 'marketing_dashboard') {
            return $this->renderMarketing($app, $lang, $account, $site, $pdo, $session, $store, $api, $client, $notice);
        }
        return $this->renderSupport($app, $lang, $account, $site, $pdo, $session, $store, $api, $client, $query, $notice);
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
        CentralGrowthSupportClient $client,
        string $lang,
        string $baseUrl,
    ): Response {
        try {
            return match ($action) {
                'request_create' => (function () use ($session, $store, $client, $post, $baseUrl): Response {
                    $client->createMarketingRequest($session, $post, $store);
                    return $this->redirect($baseUrl . '?notice=request_created#requests');
                })(),
                'request_submit' => (function () use ($session, $store, $client, $params, $baseUrl): Response {
                    $client->submitMarketingRequest($session, $params['request_id'], $store);
                    return $this->redirect($baseUrl . '?notice=request_submitted#requests');
                })(),
                'campaign_create' => (function () use ($session, $store, $client, $post, $baseUrl): Response {
                    $client->createMarketingCampaign($session, $post, $store);
                    return $this->redirect($baseUrl . '?notice=campaign_created#campaigns');
                })(),
                'campaign_channels' => (function () use ($session, $store, $client, $params, $post, $baseUrl): Response {
                    $ch = is_string($post['channel'] ?? null) ? $post['channel'] : '';
                    $client->addCampaignChannel($session, $params['campaign_id'], $ch, $store);
                    return $this->redirect($baseUrl . '?notice=channel_added#campaigns');
                })(),
                'campaign_promotions' => (function () use ($session, $store, $client, $params, $post, $baseUrl): Response {
                    $client->addCampaignPromotion($session, $params['campaign_id'], $post, $store);
                    return $this->redirect($baseUrl . '?notice=promotion_added#campaigns');
                })(),
                'campaign_discount_codes' => (function () use ($session, $store, $client, $params, $post, $baseUrl): Response {
                    $client->addCampaignDiscountCode($session, $params['campaign_id'], $post, $store);
                    return $this->redirect($baseUrl . '?notice=discount_code_added#campaigns');
                })(),
                'ticket_create' => (function () use ($session, $store, $client, $params, $post, $baseUrl): Response {
                    $res = $client->createSupportTicket($session, $params['workspace_id'], $post, $store);
                    return $this->redirect(
                        $baseUrl . '?workspace_id=' . rawurlencode($params['workspace_id'])
                        . '&ticket_id=' . rawurlencode($res['ticket_id'])
                        . '&notice=ticket_created'
                    );
                })(),
                'ticket_message' => (function () use ($session, $store, $client, $params, $post, $baseUrl): Response {
                    $msg = is_string($post['message'] ?? null) ? $post['message'] : '';
                    $client->addTicketMessage($session, $params['ticket_id'], $msg, $store);
                    $ws = $this->sanitizeUuid($post['workspace_id'] ?? null);
                    $qs = ($ws !== null ? 'workspace_id=' . rawurlencode($ws) . '&' : '')
                        . 'ticket_id=' . rawurlencode($params['ticket_id'])
                        . '&notice=message_sent';
                    return $this->redirect($baseUrl . '?' . $qs . '#thread');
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

    /** @param array<string, mixed> $site */
    private function renderMarketing(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        \PDO $pdo,
        CentralSession $session,
        CentralSessionStore $store,
        CentralApiClient $api,
        CentralGrowthSupportClient $client,
        ?string $notice,
    ): Response {
        $applications = [];
        $requests = [];
        $campaigns = [];
        $attributions = [];

        try {
            $appsRes = $api->listApplications($session, $store);
            $session = $appsRes['session'];
            $applications = $this->filterByOrg($appsRes['items'], $session->organizationId);

            $reqRes = $client->listMarketingRequests($session, $store);
            $session = $reqRes['session'];
            $requests = $this->filterByOrg($reqRes['items'], $session->organizationId);

            $campRes = $client->listMarketingCampaigns($session, $store);
            $session = $campRes['session'];
            $campaigns = $this->filterByOrg($campRes['items'], $session->organizationId);

            try {
                $attrRes = $client->listInfluencerAttributions($session, $store);
                $session = $attrRes['session'];
                $attributions = $attrRes['items'];
            } catch (CentralBridgeError) {
                // Influencer attributions are optional when no influencer profile exists.
            }
        } catch (CentralBridgeError $e) {
            if ($e->errorCode === 'session_expired') {
                $store->clear();
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
            }
            $notice = $e->errorCode;
        }

        return $this->html($app->getTemplateEngine()->render('developer_bridge/central_marketing.twig', [
            'lang' => $lang,
            'section' => 'fonitas_marketing',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'central' => $session->forView(),
            'applications' => $applications,
            'requests' => $requests,
            'campaigns' => $campaigns,
            'attributions' => $attributions,
            'request_types' => CentralGrowthSupportClient::REQUEST_TYPES,
            'channels' => CentralGrowthSupportClient::CHANNELS,
            'promotion_types' => CentralGrowthSupportClient::PROMOTION_TYPES,
            'notice' => $notice,
        ]));
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $query
     */
    private function renderSupport(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        \PDO $pdo,
        CentralSession $session,
        CentralSessionStore $store,
        CentralApiClient $api,
        CentralGrowthSupportClient $client,
        array $query,
        ?string $notice,
    ): Response {
        $applications = [];
        $workspaces = [];
        $tickets = [];
        $messages = [];
        $selectedWorkspaceId = $this->sanitizeUuid($query['workspace_id'] ?? null);
        $selectedTicketId = $this->sanitizeUuid($query['ticket_id'] ?? null);
        $selectedTicket = null;

        try {
            $appsRes = $api->listApplications($session, $store);
            $session = $appsRes['session'];
            $applications = $this->filterByOrg($appsRes['items'], $session->organizationId);

            $wsRes = $client->listSupportWorkspaces($session, $store);
            $session = $wsRes['session'];
            $workspaces = $wsRes['items'];

            if ($selectedWorkspaceId === null && count($workspaces) > 0) {
                $selectedWorkspaceId = $workspaces[0]['id'];
            }
            if ($selectedWorkspaceId !== null) {
                $tRes = $client->listSupportTickets($session, $selectedWorkspaceId, $store);
                $session = $tRes['session'];
                $tickets = $tRes['items'];
            }
            if ($selectedTicketId !== null) {
                foreach ($tickets as $t) {
                    if ($t['id'] === $selectedTicketId) {
                        $selectedTicket = $t;
                        break;
                    }
                }
                $mRes = $client->listTicketMessages($session, $selectedTicketId, $store);
                $session = $mRes['session'];
                $messages = $mRes['items'];
            }
        } catch (CentralBridgeError $e) {
            if ($e->errorCode === 'session_expired') {
                $store->clear();
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
            }
            $notice = $e->errorCode;
        }

        return $this->html($app->getTemplateEngine()->render('developer_bridge/central_support.twig', [
            'lang' => $lang,
            'section' => 'fonitas_support',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'central' => $session->forView(),
            'applications' => $applications,
            'workspaces' => $workspaces,
            'selected_workspace_id' => $selectedWorkspaceId,
            'tickets' => $tickets,
            'selected_ticket_id' => $selectedTicketId,
            'selected_ticket' => $selectedTicket,
            'messages' => $messages,
            'priorities' => CentralGrowthSupportClient::TICKET_PRIORITIES,
            'notice' => $notice,
        ]));
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function filterByOrg(array $items, ?string $orgId): array
    {
        if ($orgId === null) {
            return $items;
        }
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['organization_id'] ?? '') === '' || $item['organization_id'] === $orgId,
        ));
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
