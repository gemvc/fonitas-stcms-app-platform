<?php

declare(strict_types=1);

namespace Fonitas\Platform\Marketing;

use Fonitas\Platform\Administration\SiteSettingsRepository;
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Identity\{Account, AccountRepository, LocalSession, Role};
use Fonitas\Platform\Installation\{MySqlConnection, Schema};
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Stcms\Core\{Application, Request, Response};
use Throwable;

/**
 * Host-side Email Template Designer, Campaign Broadcaster (/{lang}/admin/marketing),
 * and public one-click Unsubscribe endpoint (/{lang}/unsubscribe).
 */
final class MarketingController
{
    public function __construct(
        private readonly string $root,
        private readonly ?ConnectionManagerInterface $db = null,
    ) {
    }

    /** @return array{0: string, 1: string}|null */
    public static function route(string $path): ?array
    {
        if (preg_match('#^/(en|de)/unsubscribe$#D', $path, $m)) {
            return [$m[1], 'unsubscribe'];
        }
        if (preg_match('#^/(en|de)/admin/marketing$#D', $path, $m)) {
            return [$m[1], 'admin_manage'];
        }
        if (preg_match('#^/(en|de)/admin/marketing/seed$#D', $path, $m)) {
            return [$m[1], 'admin_seed'];
        }
        if (preg_match('#^/(en|de)/admin/marketing/template/delete$#D', $path, $m)) {
            return [$m[1], 'admin_template_delete'];
        }
        if (preg_match('#^/(en|de)/admin/marketing/campaign/send$#D', $path, $m)) {
            return [$m[1], 'admin_campaign_send'];
        }
        return null;
    }

    public static function allowsPost(string $path): bool
    {
        $r = self::route($path);
        return $r !== null && in_array($r[1], ['unsubscribe', 'admin_manage', 'admin_seed', 'admin_template_delete', 'admin_campaign_send'], true);
    }

    public function handle(Request $request, Application $app, string $lang, string $action): Response
    {
        $method = $request->getMethod();
        $postOnly = in_array($action, ['admin_seed', 'admin_template_delete', 'admin_campaign_send'], true);
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true) || ($postOnly && $method !== 'POST')) {
            return new Response('Method not allowed', 405, ['Allow' => $postOnly ? 'POST' : 'GET, HEAD, POST']);
        }

        try {
            $pdo = MySqlConnection::open($this->db);
            if (!(new Schema($pdo, $this->root))->isRuntimeReady()) {
                return new Response('Marketing unavailable', 503);
            }
        } catch (Throwable $e) {
            error_log('Marketing unavailable: ' . get_class($e));
            return new Response('Marketing unavailable', 503);
        }

        $repo = new MarketingRepository($pdo);
        $site = SiteSettingsRepository::loadForView($lang, $pdo);
        $theme = ThemeContext::load($this->root, $pdo);

        if ($action === 'unsubscribe') {
            $token = is_string($_POST['token'] ?? $_GET['token'] ?? null) ? trim((string) ($_POST['token'] ?? $_GET['token'])) : '';
            $done = false;
            $invalid = false;
            if ($method === 'POST') {
                $csrf = $_POST['csrf'] ?? null;
                if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                    return new Response('Invalid CSRF token', 403);
                }
                $done = $repo->unsubscribeByToken($token);
                $invalid = !$done;
            } elseif ($token === '' || preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
                $invalid = true;
            }
            return $this->html($app->getTemplateEngine()->render('marketing/unsubscribe.twig', [
                'lang' => $lang,
                'csrf' => $app->getCsrfToken(),
                'site' => $site,
                'theme' => $theme,
                'token' => $token,
                'done' => $done,
                'invalid' => $invalid,
            ]), $invalid && $method === 'POST' ? 404 : 200);
        }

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
                'theme' => $theme,
            ]), 403);
        }

        if ($method === 'POST') {
            $csrf = $_POST['csrf'] ?? null;
            if (!is_string($csrf) || !$app->verifyCsrfToken($csrf)) {
                return new Response('Invalid CSRF token', 403);
            }
            if ($action === 'admin_seed') {
                $origin = (string) ($_ENV['APP_PUBLIC_URL'] ?? 'https://example.com');
                $added = $repo->seedStarterPresets($origin, $account->id);
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, $added > 0 ? 'presets_seeded' : 'presets_exist', 'success');
            }
            if ($action === 'admin_manage') {
                $id = self::positiveInt($_POST['template_id'] ?? null);
                $parsed = EmailTemplate::fromInput($_POST, $id);
                if ($parsed === null) {
                    return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'invalid_template', 'error', 422);
                }
                if ($repo->slugExists($parsed->slug, $id)) {
                    return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'duplicate_slug', 'error', 422);
                }
                if ($id > 0) {
                    $repo->updateTemplate($parsed, $account->id);
                } else {
                    $repo->createTemplate($parsed, $account->id);
                }
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'template_saved', 'success');
            }
            if ($action === 'admin_template_delete') {
                $id = self::positiveInt($_POST['template_id'] ?? null);
                $ok = $id > 0 && $repo->deleteTemplate($id);
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, $ok ? 'template_deleted' : 'not_found', $ok ? 'success' : 'error', $ok ? 200 : 404);
            }
            if ($action === 'admin_campaign_send') {
                $templateId = self::positiveInt($_POST['template_id'] ?? null);
                $template = $templateId > 0 ? $repo->findTemplate($templateId) : null;
                $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
                $campLang = (($_POST['campaign_lang'] ?? 'en') === 'de') ? 'de' : 'en';
                if ($template === null || $title === '' || mb_strlen($title, 'UTF-8') > 160 || preg_match('/[\x00-\x1F\x7F]/u', $title) === 1) {
                    return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'invalid_campaign', 'error', 422);
                }
                $repo->launchCampaignFromTemplate($template, $campLang, $title, $account->id);
                return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, 'campaign_queued', 'success');
            }
        }

        $editId = self::positiveInt($_GET['edit'] ?? null);
        $editing = $editId > 0 ? $repo->findTemplate($editId) : null;
        return $this->renderAdmin($app, $lang, $account, $site, $theme, $repo, null, 'info', 200, $editing);
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $theme */
    private function renderAdmin(
        Application $app,
        string $lang,
        Account $account,
        array $site,
        array $theme,
        MarketingRepository $repo,
        ?string $notice = null,
        string $noticeKind = 'info',
        int $status = 200,
        ?EmailTemplate $editing = null,
    ): Response {
        $templates = array_map(static fn (EmailTemplate $t) => $t->forView($lang), $repo->listTemplates());
        return $this->html($app->getTemplateEngine()->render('marketing/admin.twig', [
            'lang' => $lang,
            'section' => 'marketing',
            'csrf' => $app->getCsrfToken(),
            'account' => $account->forView(),
            'site' => $site,
            'theme' => $theme,
            'templates' => $templates,
            'editing' => $editing?->forView($lang),
            'categories' => EmailTemplate::CATEGORIES,
            'campaigns' => $repo->listCampaigns(),
            'eligible_count' => $repo->eligibleRecipientCount(),
            'unsubscribed_count' => $repo->unsubscribedCount(),
            'notice' => $notice,
            'notice_kind' => $noticeKind,
        ]), $status);
    }

    private static function positiveInt(mixed $raw): int
    {
        return is_string($raw) && ctype_digit($raw) ? (int) $raw : 0;
    }

    private function html(string $content, int $status): Response
    {
        return new Response($content, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
