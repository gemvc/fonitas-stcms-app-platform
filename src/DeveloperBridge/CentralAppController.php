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
 * Owner-only M6 Central App Management Controller (/{lang}/admin/fonitas/apps/...).
 * Manages central Fonitas application drafts/profiles, icon & cover uploads,
 * review submission, version & binary/screenshot artifacts, gallery opt-in,
 * and Fonitas sales-matrix offers/discounts via the M5 Developer Bridge session.
 */
final class CentralAppController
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
        if (preg_match('#^/(en|de)/admin/fonitas/apps/new$#D', $path, $m)) {
            return [$m[1], 'new', []];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/create$#D', $path, $m)) {
            return [$m[1], 'create', []];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')$#D', $path, $m)) {
            return [$m[1], 'detail', ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/(update|icon|cover|submit|resubmit|archive)$#D', $path, $m)) {
            return [$m[1], $m[3], ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/versions/create$#D', $path, $m)) {
            return [$m[1], 'version_create', ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/versions/(' . $uuid . ')/artifacts/upload$#D', $path, $m)) {
            return [$m[1], 'artifact_upload', ['app_id' => $m[2], 'version_id' => $m[3]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/versions/(' . $uuid . ')/artifacts/(' . $uuid . ')/delete$#D', $path, $m)) {
            return [$m[1], 'artifact_delete', ['app_id' => $m[2], 'version_id' => $m[3], 'artifact_id' => $m[4]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/versions/(' . $uuid . ')/submit-for-qa$#D', $path, $m)) {
            return [$m[1], 'version_submit_qa', ['app_id' => $m[2], 'version_id' => $m[3]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/qa/tester$#D', $path, $m)) {
            return [$m[1], 'qa_tester_create', ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/qa/assign$#D', $path, $m)) {
            return [$m[1], 'qa_assign', ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/gallery/opt-in$#D', $path, $m)) {
            return [$m[1], 'gallery_opt_in', ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/gallery/(' . $uuid . ')/close$#D', $path, $m)) {
            return [$m[1], 'gallery_close', ['app_id' => $m[2], 'listing_id' => $m[3]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/offers/activate$#D', $path, $m)) {
            return [$m[1], 'offer_activate', ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/offers/(' . $uuid . ')/deactivate$#D', $path, $m)) {
            return [$m[1], 'offer_deactivate', ['app_id' => $m[2], 'offer_id' => $m[3]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/publishing/create$#D', $path, $m)) {
            return [$m[1], 'publishing_create', ['app_id' => $m[2]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/publishing/(' . $uuid . ')/validate$#D', $path, $m)) {
            return [$m[1], 'publishing_validate', ['app_id' => $m[2], 'request_id' => $m[3]]];
        }
        if (preg_match('#^/(en|de)/admin/fonitas/apps/(' . $uuid . ')/publishing/(' . $uuid . ')/submit$#D', $path, $m)) {
            return [$m[1], 'publishing_submit', ['app_id' => $m[2], 'request_id' => $m[3]]];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $r = self::route($path);
        return $r !== null && !in_array($r[1], ['new', 'detail'], true);
    }

    /** @param array<string, string> $params */
    public function handle(Request $request, Application $app, string $lang, string $action, array $params): Response
    {
        $method = $request->getMethod();
        $postOnly = !in_array($action, ['new', 'detail'], true);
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
            error_log('Central app controller unavailable: ' . get_class($e));
            return new Response('Developer bridge unavailable', 503);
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
            $appsClient = new CentralAppsClient($api);
        } catch (ContractError|CentralBridgeError $e) {
            error_log('Central app config error: ' . get_class($e));
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=config_error');
        }

        $session = $store->load($panelCtx->ownerKey($auth['account']), $config->base);
        if ($session === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
        }
        $session = InstallationOrganization::pinSession($this->root, $session, $store, $auth['principal']);

        if ($postOnly) {
            $post = $request->getPost();
            $fallback = isset($params['app_id'])
                ? '/' . $lang . '/admin/fonitas/apps/' . $params['app_id']
                : '/' . $lang . '/admin/fonitas/apps/new';
            if (!$app->verifyCsrfToken(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
                return $this->redirect($fallback . '?notice=csrf_invalid');
            }
            return $this->handlePost($action, $params, $post, $session, $store, $appsClient, $lang);
        }

        $query = $request->getQuery();
        $notice = $this->sanitizeNotice($query['notice'] ?? null);
        if ($action === 'new') {
            return $this->renderNew($app, $lang, $account, $site, $pdo, $session, $notice);
        }
        return $this->renderDetail($app, $lang, $account, $site, $pdo, $session, $store, $appsClient, $params['app_id'], $notice, $query);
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
        CentralAppsClient $client,
        string $lang,
    ): Response {
        $appId = $params['app_id'] ?? '';
        $detailUrl = '/' . $lang . '/admin/fonitas/apps/' . $appId;

        try {
            return match ($action) {
                'create' => $this->handleCreate($session, $store, $client, $post, $lang),
                'update' => (function () use ($session, $store, $client, $appId, $post, $detailUrl): Response {
                    $client->updateApplication($session, $appId, $post, $store);
                    return $this->redirect($detailUrl . '?notice=app_updated');
                })(),
                'icon' => $this->handleMediaUpload($session, $store, $client, $appId, 'icon', $detailUrl),
                'cover' => $this->handleMediaUpload($session, $store, $client, $appId, 'cover', $detailUrl),
                'submit' => (function () use ($session, $store, $client, $appId, $detailUrl): Response {
                    $client->submitApplication($session, $appId, $store);
                    return $this->redirect($detailUrl . '?notice=app_submitted');
                })(),
                'resubmit' => (function () use ($session, $store, $client, $appId, $detailUrl): Response {
                    $client->resubmitApplication($session, $appId, $store);
                    return $this->redirect($detailUrl . '?notice=app_resubmitted');
                })(),
                'archive' => (function () use ($session, $store, $client, $appId, $detailUrl): Response {
                    $client->archiveApplication($session, $appId, $store);
                    return $this->redirect($detailUrl . '?notice=app_archived');
                })(),
                'version_create' => (function () use ($session, $store, $client, $appId, $post, $detailUrl): Response {
                    $versionNumber = is_string($post['version_number'] ?? null) ? $post['version_number'] : '';
                    $changelog = is_string($post['changelog'] ?? null) ? $post['changelog'] : '';
                    $client->createVersion($session, $appId, $versionNumber, $changelog, $store);
                    return $this->redirect($detailUrl . '?notice=version_created#versions');
                })(),
                'artifact_upload' => $this->handleArtifactUpload($session, $store, $client, $params['version_id'], $post, $detailUrl),
                'artifact_delete' => (function () use ($session, $store, $client, $params, $detailUrl): Response {
                    $client->deleteArtifact($session, $params['version_id'], $params['artifact_id'], $store);
                    return $this->redirect($detailUrl . '?notice=artifact_deleted#versions');
                })(),
                'version_submit_qa' => (function () use ($session, $store, $client, $params, $detailUrl): Response {
                    $client->submitVersionForQa($session, $params['version_id'], $store);
                    return $this->redirect($detailUrl . '?notice=version_submitted_qa#qa');
                })(),
                'qa_tester_create' => (function () use ($session, $store, $client, $detailUrl, $lang): Response {
                    if ($session->organizationId === null) {
                        return $this->redirect('/' . $lang . '/admin/fonitas?notice=no_organization');
                    }
                    $res = $client->createQaTesterProfile($session, $session->organizationId, $store);
                    return $this->redirect($detailUrl . '?notice=qa_tester_created&tester_id=' . rawurlencode($res['tester']['id']) . '#qa');
                })(),
                'qa_assign' => (function () use ($session, $store, $client, $appId, $post, $detailUrl): Response {
                    $testerProfileId = is_string($post['tester_profile_id'] ?? null) ? trim($post['tester_profile_id']) : '';
                    $versionId = is_string($post['application_version_id'] ?? null) ? trim($post['application_version_id']) : '';
                    $res = $client->assignQaTester($session, $testerProfileId, $appId, $versionId, $store);
                    return $this->redirect($detailUrl . '?notice=qa_assigned&assignment_id=' . rawurlencode($res['assignment']['id']) . '#qa');
                })(),
                'gallery_opt_in' => (function () use ($session, $store, $client, $appId, $detailUrl): Response {
                    $client->optInGallery($session, $appId, $store);
                    return $this->redirect($detailUrl . '?notice=gallery_opened#pricing');
                })(),
                'gallery_close' => (function () use ($session, $store, $client, $params, $detailUrl): Response {
                    $client->closeGalleryListing($session, $params['listing_id'], $store);
                    return $this->redirect($detailUrl . '?notice=gallery_closed#pricing');
                })(),
                'offer_activate' => (function () use ($session, $store, $client, $appId, $post, $detailUrl): Response {
                    $client->activateSalesOffer($session, $appId, $post, $store);
                    return $this->redirect($detailUrl . '?notice=offer_activated#pricing');
                })(),
                'offer_deactivate' => (function () use ($session, $store, $client, $params, $detailUrl): Response {
                    $client->deactivateSalesOffer($session, $params['offer_id'], $store);
                    return $this->redirect($detailUrl . '?notice=offer_deactivated#pricing');
                })(),
                'publishing_create' => (function () use ($session, $store, $client, $appId, $post, $detailUrl): Response {
                    $client->createPublishingRequest($session, $appId, $post, $store);
                    return $this->redirect($detailUrl . '?notice=publishing_created#publishing');
                })(),
                'publishing_validate' => (function () use ($session, $store, $client, $params, $post, $detailUrl): Response {
                    $keys = is_array($post['keys'] ?? null) ? array_values($post['keys']) : [];
                    $client->validatePublishingChecklist($session, $params['request_id'], $keys, $store);
                    return $this->redirect($detailUrl . '?notice=publishing_validated#publishing');
                })(),
                'publishing_submit' => (function () use ($session, $store, $client, $params, $post, $detailUrl): Response {
                    $extId = is_string($post['external_submission_id'] ?? null) ? $post['external_submission_id'] : '';
                    $client->submitPublishingRequest($session, $params['request_id'], $extId, $store);
                    return $this->redirect($detailUrl . '?notice=publishing_submitted#publishing');
                })(),
                default => new Response('Not found', 404, ['Cache-Control' => 'no-store']),
            };
        } catch (CentralBridgeError $e) {
            if ($e->errorCode === 'session_expired') {
                $store->clear();
                return $this->redirect('/' . $lang . '/admin/fonitas?notice=session_expired');
            }
            $target = $action === 'create' ? '/' . $lang . '/admin/fonitas/apps/new' : $detailUrl;
            return $this->redirect($target . '?notice=' . rawurlencode($e->errorCode));
        }
    }

    /** @param array<string, mixed> $post */
    private function handleCreate(
        CentralSession $session,
        CentralSessionStore $store,
        CentralAppsClient $client,
        array $post,
        string $lang,
    ): Response {
        if ($session->organizationId === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=no_organization');
        }
        $res = $client->createApplication($session, $session->organizationId, $post, $store);
        return $this->redirect('/' . $lang . '/admin/fonitas/apps/' . $res['application']['id'] . '?notice=app_created');
    }

    private function handleMediaUpload(
        CentralSession $session,
        CentralSessionStore $store,
        CentralAppsClient $client,
        string $appId,
        string $type,
        string $detailUrl,
    ): Response {
        $maxBytes = $type === 'icon' ? 5 * 1024 * 1024 : 15 * 1024 * 1024;
        $file = $this->validateUploadedFile('file', $maxBytes);
        if ($type === 'icon') {
            $client->uploadIconFile($session, $appId, $file['path'], $file['filename'], $file['content_type'], $store);
            return $this->redirect($detailUrl . '?notice=icon_uploaded#media');
        }
        $client->uploadCoverFile($session, $appId, $file['path'], $file['filename'], $file['content_type'], $store);
        return $this->redirect($detailUrl . '?notice=cover_uploaded#media');
    }

    /** @param array<string, mixed> $post */
    private function handleArtifactUpload(
        CentralSession $session,
        CentralSessionStore $store,
        CentralAppsClient $client,
        string $versionId,
        array $post,
        string $detailUrl,
    ): Response {
        $kind = strtoupper(trim(is_string($post['kind'] ?? null) ? $post['kind'] : 'BINARY'));
        if (!in_array($kind, ['BINARY', 'SCREENSHOT'], true)) {
            throw new CentralBridgeError('validation_failed', 'Invalid artifact kind.', 422);
        }
        $maxBytes = $kind === 'SCREENSHOT' ? 15 * 1024 * 1024 : 200 * 1024 * 1024;
        $file = $this->validateUploadedFile('file', $maxBytes);
        $client->uploadArtifactFile($session, $versionId, $kind, $file['path'], $file['filename'], $file['content_type'], $store);
        return $this->redirect($detailUrl . '?notice=artifact_uploaded#versions');
    }

    /**
     * Validate an uploaded file on disk without reading its contents into PHP RAM.
     *
     * @return array{path: string, filename: string, content_type: string, size: int}
     */
    private function validateUploadedFile(string $field, int $maxBytes): array
    {
        $entry = $_FILES[$field] ?? null;
        if (!is_array($entry) || ($entry['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new CentralBridgeError('upload_invalid', 'Please choose a valid file to upload.', 422);
        }
        $tmp = is_string($entry['tmp_name'] ?? null) ? $entry['tmp_name'] : '';
        if ($tmp === '' || is_link($tmp) || !is_uploaded_file($tmp) || !is_readable($tmp)) {
            throw new CentralBridgeError('upload_invalid', 'Uploaded file could not be verified.', 422);
        }
        $size = filesize($tmp);
        if ($size === false || $size <= 0 || $size > $maxBytes) {
            throw new CentralBridgeError('upload_too_large', 'Uploaded file is empty or exceeds the maximum size.', 422);
        }
        $filename = is_string($entry['name'] ?? null) && trim($entry['name']) !== ''
            ? basename(trim($entry['name']))
            : 'upload.bin';
        $mime = 'application/octet-stream';
        if (class_exists(\finfo::class)) {
            $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
            if (is_string($detected) && $detected !== '') {
                $mime = $detected;
            }
        }
        return ['path' => $tmp, 'filename' => $filename, 'content_type' => $mime, 'size' => $size];
    }

    /** @param array<string, mixed> $site */
    private function renderNew(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        \PDO $pdo,
        CentralSession $session,
        ?string $notice,
    ): Response {
        if ($session->organizationId === null) {
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=no_organization');
        }
        return $this->html($app->getTemplateEngine()->render('developer_bridge/app_new.twig', [
            'lang' => $lang,
            'section' => 'fonitas',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'central' => $session->forView(),
            'platforms' => CentralAppsClient::PLATFORMS,
            'risk_levels' => CentralAppsClient::RISK_LEVELS,
            'declaration_statuses' => CentralAppsClient::DECLARATION_STATUSES,
            'notice' => $notice,
        ]));
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $query
     */
    private function renderDetail(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        \PDO $pdo,
        CentralSession $session,
        CentralSessionStore $store,
        CentralAppsClient $client,
        string $appId,
        ?string $notice,
        array $query = [],
    ): Response {
        try {
            $appRes = $client->getApplication($session, $appId, $store);
            $session = $appRes['session'];
            $centralApp = $appRes['application'];

            $verRes = $client->listVersions($session, $appId, $store);
            $session = $verRes['session'];
            $versions = [];
            foreach ($verRes['items'] as $ver) {
                $artRes = $client->listArtifacts($session, $ver['id'], $store);
                $session = $artRes['session'];
                $ver['artifacts'] = $artRes['items'];
                $versions[] = $ver;
            }

            $historyRes = $client->listApplicationHistory($session, $appId, $store);
            $session = $historyRes['session'];
            $history = $historyRes['items'];

            $contractsRes = $client->listContracts($session, $appId, $store);
            $session = $contractsRes['session'];
            $contracts = $contractsRes['items'];

            $publishingRes = $client->listPublishingRequests($session, $appId, $store);
            $session = $publishingRes['session'];
            $publishingRequests = $publishingRes['items'];

            $matrixRes = $client->getSalesMatrix($session, $store);
            $session = $matrixRes['session'];
            $salesMatrix = $matrixRes['matrix'];

            $listingsRes = $client->listGalleryListings($session, $store);
            $session = $listingsRes['session'];
            $activeListing = null;
            foreach ($listingsRes['items'] as $listing) {
                if ($listing['application_id'] === $appId) {
                    if ($activeListing === null || $listing['status'] === 'OPEN') {
                        $activeListing = $listing;
                    }
                }
            }
        } catch (CentralBridgeError $e) {
            if ($e->errorCode === 'session_expired') {
                $store->clear();
            }
            return $this->redirect('/' . $lang . '/admin/fonitas?notice=' . rawurlencode($e->errorCode));
        }

        return $this->html($app->getTemplateEngine()->render('developer_bridge/app_detail.twig', [
            'lang' => $lang,
            'section' => 'fonitas',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => ThemeContext::load($this->root, $pdo),
            'central' => $session->forView(),
            'app' => $centralApp,
            'versions' => $versions,
            'history' => $history,
            'contracts' => $contracts,
            'publishing_requests' => $publishingRequests,
            'stores' => CentralAppsClient::STORES,
            'publishing_models' => CentralAppsClient::PUBLISHING_MODELS,
            'checklist_keys' => CentralAppsClient::CHECKLIST_KEYS,
            'qa_tester_id' => $this->sanitizeUuid($query['tester_id'] ?? null),
            'qa_assignment_id' => $this->sanitizeUuid($query['assignment_id'] ?? null),
            'sales_matrix' => $salesMatrix,
            'gallery_listing' => $activeListing,
            'platforms' => CentralAppsClient::PLATFORMS,
            'risk_levels' => CentralAppsClient::RISK_LEVELS,
            'declaration_statuses' => CentralAppsClient::DECLARATION_STATUSES,
            'license_types' => CentralAppsClient::LICENSE_TYPES,
            'notice' => $notice,
        ]));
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
