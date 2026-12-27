<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\FonitasIntegration\{ContractError, Identifiers, RemoteConfig};
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Identity\{Account, AccountRepository, LocalSession, RateLimiter, Role};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Fonitas\Platform\PanelAuth\{PanelAuthContext, PanelPrincipal};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * Central Fonitas Workspace Bridge & Panel Staff Sign-In (/{lang}/admin/fonitas).
 * Lets the local Owner or any centrally assigned Fonitas Panel Staff member
 * sign in with their Fonitas credentials (including 2FA/TOTP), verifies and
 * caches the Ed25519 panel staff assertion via PanelAuthClient::issueAndCache(),
 * and reuses the authenticated bridge across M6-M10 workflows.
 */
final class DeveloperBridgeController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/admin/fonitas$#D', $path, $m)) {
            return [$m[1], 'dashboard'];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/(login|mfa|mfa-cancel|organization|disconnect)$#D', $path, $m)) {
            return [$m[1], str_replace('-', '_', $m[2])];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $r = self::route($path);
        return $r !== null && in_array($r[1], ['login', 'mfa', 'mfa_cancel', 'organization', 'disconnect'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action): Response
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
                return new Response('Developer bridge unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Developer bridge unavailable: ' . get_class($e));
            return new Response('Developer bridge unavailable', 503);
        }

        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $account = (new LocalSession($app->getAuthSession(), new AccountRepository($pdo)))->current();
        $panelCtx = new PanelAuthContext($this->root, $app->getAuthSession());
        $principal = $panelCtx->resolve($account);

        // Local customers cannot access the central staff/developer workspace.
        if ($account !== null && $account->role !== Role::Owner && $principal === null) {
            return PanelAuthContext::forbiddenResponse($app, $lang, $this->root, $pdo, $site, $account, null);
        }

        $ownerKey = $panelCtx->ownerKey($account);
        try {
            $config = RemoteConfig::load();
            $store = $panelCtx->centralSessionStore($account);
            $client = new CentralApiClient($config);
        } catch (ContractError|CentralBridgeError $e) {
            error_log('Developer bridge config error: ' . get_class($e));
            return $this->renderDashboard($app, $lang, $account, $principal, $site, $pdo, null, null, [], [], 'config_error');
        }

        if ($postOnly) {
            $post = $request->getPost();
            if (!$app->verifyCsrfToken(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=csrf_invalid');
            }
            $rate = new RateLimiter($pdo);
            return match ($action) {
                'login' => $this->handleLogin($account, $ownerKey, $panelCtx, $config, $store, $client, $rate, $post, $lang),
                'mfa' => $this->handleMfa($account, $ownerKey, $panelCtx, $config, $store, $client, $rate, $post, $lang),
                'mfa_cancel' => $this->handleMfaCancel($store, $lang),
                'organization' => $this->handleOrganization($account, $ownerKey, $panelCtx, $config, $store, $client, $post, $lang),
                'disconnect' => $this->handleDisconnect($account, $ownerKey, $panelCtx, $config, $store, $client, $lang),
                default => new Response('Not found', 404, ['Cache-Control' => 'no-store']),
            };
        }

        $notice = $this->sanitizeNotice($request->getQuery()['notice'] ?? null);
        $session = $store->load($ownerKey, $config->base);
        $pendingMfa = $session === null ? $store->loadPendingMfa($ownerKey, $config->base) : null;
        $organizations = [];
        $applications = [];

        if ($session !== null && ($principal === null || $principal->canManageSystem())) {
            try {
                $orgResult = $client->listOrganizations($session, $store);
                $session = $orgResult['session'];
                $organizations = $orgResult['items'];

                if ($session->organizationId === null && count($organizations) === 1) {
                    $session = $session->withOrganization($organizations[0]['id'], $organizations[0]['display_name']);
                    $store->save($session);
                }

                $appResult = $client->listApplications($session, $store);
                $session = $appResult['session'];
                $applications = $appResult['items'];
                if ($session->organizationId !== null) {
                    $selectedOrg = $session->organizationId;
                    $applications = array_values(array_filter(
                        $applications,
                        static fn (array $item): bool => $item['organization_id'] === '' || $item['organization_id'] === $selectedOrg,
                    ));
                }
            } catch (CentralBridgeError $e) {
                if ($e->errorCode === 'session_expired') {
                    $store->clear();
                    $session = null;
                    $notice = 'session_expired';
                } else {
                    $notice = $e->errorCode;
                }
            }
        }

        return $this->renderDashboard($app, $lang, $account, $principal, $site, $pdo, $session, $pendingMfa, $organizations, $applications, $notice);
    }

    /** @param array<string, mixed> $post */
    private function handleLogin(
        ?Account $account,
        int $ownerKey,
        PanelAuthContext $panelCtx,
        RemoteConfig $config,
        CentralSessionStore $store,
        CentralApiClient $client,
        RateLimiter $rate,
        array $post,
        string $lang,
    ): Response {
        $email = is_string($post['email'] ?? null) ? trim($post['email']) : '';
        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        $tenantSlug = is_string($post['tenant_slug'] ?? null) && trim($post['tenant_slug']) !== ''
            ? trim($post['tenant_slug'])
            : 'fonitas';

        $subject = $email !== '' ? strtolower($email) : 'owner:' . $ownerKey;
        if (!$rate->allow('central_login', $subject)) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=rate_limited');
        }

        try {
            $result = $client->login($ownerKey, $email, $password, $tenantSlug);
            if ($result->mfaRequired && $result->challengeToken !== null && $result->email !== null) {
                $store->savePendingMfa($ownerKey, $config->base, $result->email, $result->challengeToken);
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=mfa_required');
            }
            if ($result->session !== null) {
                return $this->completeCentralSignIn($account, $panelCtx, $store, $client, $result->session, $lang);
            }
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=unavailable');
        } catch (CentralBridgeError $e) {
            error_log('Central login error: ' . $e->errorCode . ' (HTTP ' . $e->statusCode . ')');
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=' . rawurlencode($e->errorCode));
        }
    }

    /** @param array<string, mixed> $post */
    private function handleMfa(
        ?Account $account,
        int $ownerKey,
        PanelAuthContext $panelCtx,
        RemoteConfig $config,
        CentralSessionStore $store,
        CentralApiClient $client,
        RateLimiter $rate,
        array $post,
        string $lang,
    ): Response {
        $pending = $store->loadPendingMfa($ownerKey, $config->base);
        if ($pending === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=mfa_expired');
        }
        if (!$rate->allow('central_mfa', strtolower($pending['email']))) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=rate_limited');
        }
        $code = is_string($post['code'] ?? null) ? trim($post['code']) : '';
        try {
            $session = $client->verifyMfa($ownerKey, $pending['email'], $pending['challenge_token'], $code);
            return $this->completeCentralSignIn($account, $panelCtx, $store, $client, $session, $lang);
        } catch (CentralBridgeError $e) {
            error_log('Central MFA error: ' . $e->errorCode . ' (HTTP ' . $e->statusCode . ')');
            if ($e->errorCode === 'mfa_expired') {
                $store->clear();
            }
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=' . rawurlencode($e->errorCode));
        }
    }

    private function handleMfaCancel(CentralSessionStore $store, string $lang): Response
    {
        $store->clear();
        return $this->redirect('/' . $lang . '/admin/fonitas?notice=mfa_cancelled');
    }

    /** @param array<string, mixed> $post */
    private function handleOrganization(
        ?Account $account,
        int $ownerKey,
        PanelAuthContext $panelCtx,
        RemoteConfig $config,
        CentralSessionStore $store,
        CentralApiClient $client,
        array $post,
        string $lang,
    ): Response {
        $session = $store->load($ownerKey, $config->base);
        if ($session === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
        }
        $orgId = is_string($post['organization_id'] ?? null) ? trim($post['organization_id']) : '';
        if (!Identifiers::uuid($orgId)) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=validation_failed');
        }
        try {
            $orgs = $client->listOrganizations($session, $store);
            $session = $orgs['session'];
            foreach ($orgs['items'] as $org) {
                if ($org['id'] === $orgId) {
                    $updated = $session->withOrganization($org['id'], $org['display_name']);
                    $store->save($updated);
                    $this->tryIssueStaffAssertion($account, $panelCtx, $store, $client, $updated, $org['id']);
                    return $this->redirect('/' . $lang . '/admin/fonitas?notice=org_updated');
                }
            }
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=not_found');
        } catch (CentralBridgeError $e) {
            if ($e->errorCode === 'session_expired') {
                $store->clear();
            }
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=' . rawurlencode($e->errorCode));
        }
    }

    private function handleDisconnect(
        ?Account $account,
        int $ownerKey,
        PanelAuthContext $panelCtx,
        RemoteConfig $config,
        CentralSessionStore $store,
        CentralApiClient $client,
        string $lang,
    ): Response {
        $session = $store->load($ownerKey, $config->base);
        if ($session !== null) {
            $client->logout($session);
        }
        $store->clear();
        $panelCtx->clearSlot($account);
        return $this->redirect('/' . $lang . '/admin/fonitas?notice=disconnected');
    }

    /**
     * Finalize central sign-in: select an organization, issue & cache the
     * Ed25519 panel staff assertion when configured, and enforce fail-closed
     * staff authorization for central-only (non-local-owner) sign-ins.
     */
    private function completeCentralSignIn(
        ?Account $account,
        PanelAuthContext $panelCtx,
        CentralSessionStore $store,
        CentralApiClient $client,
        CentralSession $session,
        string $lang,
    ): Response {
        $orgs = [];
        $diagNotes = [];
        try {
            $orgResult = $client->listOrganizations($session, $store);
            $session = $orgResult['session'];
            $orgs = $orgResult['items'];
            $diagNotes[] = 'orgs=' . count($orgs);
        } catch (CentralBridgeError $e) {
            error_log('Central listOrganizations error: ' . $e->errorCode . ' (HTTP ' . $e->statusCode . ')');
            $diagNotes[] = 'listOrganizations:' . $e->errorCode . '(HTTP ' . $e->statusCode . ')';
            // Keep session for local owner even if org list is temporarily unavailable.
        }

        if ($account === null) {
            // Central-only staff sign-in: require a verified Ed25519 panel staff assertion.
            $panelClient = $panelCtx->buildClient($client);
            if ($panelClient === null) {
                $store->clear();
                $panelCtx->clearSlot(null);
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=config_error');
            }
            $slotId = $panelCtx->ensureSlotId();
            foreach ($orgs as $org) {
                try {
                    $issued = $panelClient->issueAndCache($slotId, $session, $org['id'], $store);
                    $session = $issued['session']->withOrganization($org['id'], $org['display_name']);
                    $store->save($session);
                    $panelCtx->signInSlot($slotId, true);
                    return $this->redirect('/' . $lang . '/admin/fonitas?notice=connected');
                } catch (CentralBridgeError $e) {
                    error_log('Panel staff assertion failed for org ' . $org['id'] . ': ' . $e->errorCode . ' (HTTP ' . $e->statusCode . ') ' . $e->getMessage());
                    $diagNotes[] = 'org=' . $org['id'] . ':' . $e->errorCode . '(HTTP ' . $e->statusCode . ') ' . $e->getMessage();
                    continue;
                } catch (\RuntimeException $e) {
                    error_log('Panel staff assertion verification failed for org ' . $org['id'] . ': ' . $e->getMessage());
                    $diagNotes[] = 'org=' . $org['id'] . ':verify:' . $e->getMessage();
                    continue;
                }
            }
            $store->clear();
            $panelCtx->clearSlot(null);
            if (\Fonitas\Platform\Configuration\Environment::value('FONITAS_ENV', 'production') === 'development') {
                $_SESSION['_dev_sso_diag'] = implode(' | ', $diagNotes);
            }
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=not_assigned');
        }

        // Local Owner: preserve existing workspace bridge and also cache Ed25519 assertion if configured.
        if (count($orgs) >= 1) {
            $session = $session->withOrganization($orgs[0]['id'], $orgs[0]['display_name']);
        }
        $store->save($session);
        if ($session->organizationId !== null) {
            $this->tryIssueStaffAssertion($account, $panelCtx, $store, $client, $session, $session->organizationId);
        }
        return $this->redirect('/' . $lang . '/admin/fonitas?notice=connected');
    }

    private function tryIssueStaffAssertion(
        ?Account $account,
        PanelAuthContext $panelCtx,
        CentralSessionStore $store,
        CentralApiClient $client,
        CentralSession $session,
        string $organizationId,
    ): void {
        $panelClient = $panelCtx->buildClient($client);
        if ($panelClient === null) {
            return;
        }
        $slotId = $panelCtx->ensureSlotId();
        try {
            $issued = $panelClient->issueAndCache($slotId, $session, $organizationId, $store);
            $store->save($issued['session']);
            $panelCtx->signInSlot($slotId, $account === null);
        } catch (CentralBridgeError|\RuntimeException) {
            // Local Owner retains local fallback when panel-staff assignment is not configured.
        }
    }

    /**
     * @param array<string, mixed> $site
     * @param array{email: string, challenge_token: string}|null $pendingMfa
     * @param list<array<string, string>> $organizations
     * @param list<array<string, string>> $applications
     */
    private function renderDashboard(
        Application $app,
        string $lang,
        ?Account $account,
        ?PanelPrincipal $principal,
        array $site,
        \PDO $pdo,
        ?CentralSession $session,
        ?array $pendingMfa,
        array $organizations,
        array $applications,
        ?string $notice,
    ): Response {
        $viewAccount = $principal?->forView() ?? $account?->forView();
        $devDebug = null;
        if (\Fonitas\Platform\Configuration\Environment::value('FONITAS_ENV', 'production') === 'development') {
            $instId = trim(\Fonitas\Platform\Configuration\Environment::value('FONITAS_INSTALLATION_ID', ''));
            $devDebug = [
                'notice' => $notice ?? '(none)',
                'api_base' => \Fonitas\Platform\Configuration\Environment::value('API_BASE_URL', ''),
                'app_public_url' => \Fonitas\Platform\Configuration\Environment::value('APP_PUBLIC_URL', ''),
                'installation_id' => $instId !== '' ? $instId : '(missing — set FONITAS_INSTALLATION_ID in .env)',
                'db_driver' => \Fonitas\Platform\Installation\SqlDialect::driver($pdo),
                'has_local_account' => $account !== null,
                'has_pending_mfa' => $pendingMfa !== null,
                'has_central_session' => $session !== null,
                'has_panel_principal' => $principal !== null,
                'last_diag' => is_string($_SESSION['_dev_sso_diag'] ?? null) ? $_SESSION['_dev_sso_diag'] : '(none)',
            ];
        }
        return $this->html($app->getTemplateEngine()->render('developer_bridge/admin.twig', [
            'lang' => $lang,
            'section' => 'fonitas',
            'csrf' => $app->getCsrfToken(),
            'account' => $viewAccount,
            'panel_principal' => $principal?->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'central' => $session?->forView(),
            'pending_mfa' => $pendingMfa !== null ? ['email' => $pendingMfa['email']] : null,
            'organizations' => $organizations,
            'applications' => $applications,
            'notice' => $notice,
            'dev_debug' => $devDebug,
        ]));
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
