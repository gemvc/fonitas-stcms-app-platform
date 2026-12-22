<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\FonitasIntegration\{ContractError, Identifiers, RemoteConfig};
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Identity\{Account, AccountRepository, LocalSession, RateLimiter, Role};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * Owner-only Central Fonitas Workspace Bridge (/{lang}/admin/fonitas).
 * Lets the developer sign into their Fonitas account (including 2FA/TOTP),
 * choose their active central Organization, inspect central Applications,
 * and reuse the authenticated bridge across M6-M10 workflows.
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
        if ($account === null) {
            return new Response('', 303, ['Location' => '/' . $lang . '/auth/login', 'Cache-Control' => 'no-store']);
        }
        if ($account->role !== Role::Owner) {
            return $this->html($app->getTemplateEngine()->render('identity/form.twig', [
                'lang' => $lang,
                'action' => 'account',
                'csrf' => $app->getCsrfToken(),
                'notice' => 'forbidden',
                'account' => $account->forView(),
                'site' => $site,
                'theme' => ThemeContext::load($this->root, $pdo),
            ]), 403);
        }

        try {
            $config = RemoteConfig::load();
            $store = new CentralSessionStore($this->root);
            $client = new CentralApiClient($config);
        } catch (ContractError|CentralBridgeError $e) {
            error_log('Developer bridge config error: ' . get_class($e));
            return $this->renderDashboard($app, $lang, $account, $site, $pdo, null, null, [], [], 'config_error');
        }

        if ($postOnly) {
            $post = $request->getPost();
            if (!$app->verifyCsrfToken(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=csrf_invalid');
            }
            $rate = new RateLimiter($pdo);
            return match ($action) {
                'login' => $this->handleLogin($account, $config, $store, $client, $rate, $post, $lang),
                'mfa' => $this->handleMfa($account, $config, $store, $client, $rate, $post, $lang),
                'mfa_cancel' => $this->handleMfaCancel($store, $lang),
                'organization' => $this->handleOrganization($account, $config, $store, $client, $post, $lang),
                'disconnect' => $this->handleDisconnect($account, $config, $store, $client, $lang),
                default => new Response('Not found', 404, ['Cache-Control' => 'no-store']),
            };
        }

        $notice = $this->sanitizeNotice($request->getQuery()['notice'] ?? null);
        $session = $store->load($account->id, $config->base);
        $pendingMfa = $session === null ? $store->loadPendingMfa($account->id, $config->base) : null;
        $organizations = [];
        $applications = [];

        if ($session !== null) {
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

        return $this->renderDashboard($app, $lang, $account, $site, $pdo, $session, $pendingMfa, $organizations, $applications, $notice);
    }

    /** @param array<string, mixed> $post */
    private function handleLogin(
        Account $account,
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

        $subject = $email !== '' ? strtolower($email) : 'owner:' . $account->id;
        if (!$rate->allow('central_login', $subject)) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=rate_limited');
        }

        try {
            $result = $client->login($account->id, $email, $password, $tenantSlug);
            if ($result->mfaRequired && $result->challengeToken !== null && $result->email !== null) {
                $store->savePendingMfa($account->id, $config->base, $result->email, $result->challengeToken);
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=mfa_required');
            }
            if ($result->session !== null) {
                $session = $this->autoSelectOrganization($client, $store, $result->session);
                $store->save($session);
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=connected');
            }
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=unavailable');
        } catch (CentralBridgeError $e) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=' . rawurlencode($e->errorCode));
        }
    }

    /** @param array<string, mixed> $post */
    private function handleMfa(
        Account $account,
        RemoteConfig $config,
        CentralSessionStore $store,
        CentralApiClient $client,
        RateLimiter $rate,
        array $post,
        string $lang,
    ): Response {
        $pending = $store->loadPendingMfa($account->id, $config->base);
        if ($pending === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=mfa_expired');
        }
        if (!$rate->allow('central_mfa', strtolower($pending['email']))) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=rate_limited');
        }
        $code = is_string($post['code'] ?? null) ? trim($post['code']) : '';
        try {
            $session = $client->verifyMfa($account->id, $pending['email'], $pending['challenge_token'], $code);
            $session = $this->autoSelectOrganization($client, $store, $session);
            $store->save($session);
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=connected');
        } catch (CentralBridgeError $e) {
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
        Account $account,
        RemoteConfig $config,
        CentralSessionStore $store,
        CentralApiClient $client,
        array $post,
        string $lang,
    ): Response {
        $session = $store->load($account->id, $config->base);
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
                    $store->save($session->withOrganization($org['id'], $org['display_name']));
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
        Account $account,
        RemoteConfig $config,
        CentralSessionStore $store,
        CentralApiClient $client,
        string $lang,
    ): Response {
        $session = $store->load($account->id, $config->base);
        if ($session !== null) {
            $client->logout($session);
        }
        $store->clear();
        return $this->redirect('/' . $lang . '/admin/fonitas?notice=disconnected');
    }

    private function autoSelectOrganization(CentralApiClient $client, CentralSessionStore $store, CentralSession $session): CentralSession
    {
        try {
            $orgs = $client->listOrganizations($session, $store);
            $session = $orgs['session'];
            if (count($orgs['items']) >= 1) {
                return $session->withOrganization($orgs['items'][0]['id'], $orgs['items'][0]['display_name']);
            }
        } catch (CentralBridgeError) {
            // Keep session connected even if org list is temporarily empty or unavailable.
        }
        return $session;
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
        Account $account,
        array $site,
        \PDO $pdo,
        ?CentralSession $session,
        ?array $pendingMfa,
        array $organizations,
        array $applications,
        ?string $notice,
    ): Response {
        return $this->html($app->getTemplateEngine()->render('developer_bridge/admin.twig', [
            'lang' => $lang,
            'section' => 'fonitas',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'central' => $session?->forView(),
            'pending_mfa' => $pendingMfa !== null ? ['email' => $pendingMfa['email']] : null,
            'organizations' => $organizations,
            'applications' => $applications,
            'notice' => $notice,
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
