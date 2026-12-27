<?php

declare(strict_types=1);

namespace Fonitas\Platform\PanelAuth;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\DeveloperBridge\{CentralApiClient, CentralBridgeError, CentralSessionStore};
use Fonitas\Platform\FonitasIntegration\{ContractError, Identifiers, RemoteConfig};
use Fonitas\Platform\Frontend\ThemeContext;
use Fonitas\Platform\Identity\{Account, AccountRepository, LocalSession};
use Gemvc\Stcms\Auth\AuthSession;
use Gemvc\Stcms\Core\{Application, Response};
use PDO;
use RuntimeException;

/**
 * Bridges browser AuthSession state, PanelSessionStore (encrypted Ed25519
 * assertions), and backward-compatible LocalSession into a single authorization
 * entry point for all self-hosted admin/staff controllers.
 */
final class PanelAuthContext
{
    private const SESSION_KEY = 'fonitas_panel_staff';
    private const IDLE = 1800;
    private const MAX = 86400;

    public function __construct(
        private readonly string $root,
        private readonly AuthSession $authSession,
        private readonly ?PanelSessionStore $panelStore = null,
        private readonly ?PanelAuthClient $authClient = null,
    ) {
    }

    /** Return the active opaque 64-hex staff slot ID from the browser session, or null. */
    public function slotId(?int $now = null): ?string
    {
        $state = $this->authSession->data()[self::SESSION_KEY] ?? null;
        if ($state === null) {
            return null;
        }
        $ts = $now ?? time();
        if (!is_array($state)
            || !is_string($state['slot_id'] ?? null)
            || preg_match('/\A[0-9a-f]{32,64}\z/', $state['slot_id']) !== 1
            || !is_int($state['issued'] ?? null)
            || !is_int($state['seen'] ?? null)
            || $state['issued'] > $ts
            || $state['seen'] > $ts
            || ($ts - $state['issued']) >= self::MAX
            || ($ts - $state['seen']) >= self::IDLE) {
            $this->authSession->set(self::SESSION_KEY, null);
            return null;
        }
        $state['seen'] = $ts;
        $this->authSession->set(self::SESSION_KEY, $state);
        return $state['slot_id'];
    }

    /** Return existing valid slot ID or allocate a fresh cryptographically random one. */
    public function ensureSlotId(?int $now = null): string
    {
        $existing = $this->slotId($now);
        if ($existing !== null) {
            return $existing;
        }
        $slotId = bin2hex(random_bytes(32));
        $ts = $now ?? time();
        $this->authSession->set(self::SESSION_KEY, [
            'slot_id' => $slotId,
            'issued' => $ts,
            'seen' => $ts,
        ]);
        return $slotId;
    }

    /**
     * Persist $slotId into the browser session. When $rotateSession is true
     * (central-only staff login with no local Account), rotates the session ID
     * and CSRF token first to prevent session fixation.
     */
    public function signInSlot(string $slotId, bool $rotateSession = false, ?int $now = null): void
    {
        if (preg_match('/\A[0-9a-f]{32,64}\z/', $slotId) !== 1) {
            throw new RuntimeException('Invalid panel staff slot identifier.');
        }
        if ($rotateSession) {
            $this->authSession->signOut();
        }
        $ts = $now ?? time();
        $this->authSession->set(self::SESSION_KEY, [
            'slot_id' => $slotId,
            'issued' => $ts,
            'seen' => $ts,
        ]);
    }

    /** Clear cached Ed25519 assertion, per-slot central session file, and browser session key. */
    public function clearSlot(?Account $localAccount = null): void
    {
        $state = $this->authSession->data()[self::SESSION_KEY] ?? null;
        $slotId = is_array($state) && is_string($state['slot_id'] ?? null) ? $state['slot_id'] : null;
        if ($slotId !== null && preg_match('/\A[0-9a-f]{32,64}\z/', $slotId) === 1) {
            try {
                $this->store()->forget($slotId);
            } catch (RuntimeException) {
                // Best-effort cleanup.
            }
            $centralPath = $this->centralSlotPath($slotId);
            if ($centralPath !== null && is_file($centralPath) && !is_link($centralPath)) {
                @unlink($centralPath);
            }
        }
        if ($localAccount === null) {
            $this->authSession->signOut();
        } else {
            $this->authSession->set(self::SESSION_KEY, null);
        }
    }

    public function ownerKey(?Account $localAccount): int
    {
        return $localAccount?->id ?? 0;
    }

    /**
     * Local Owners keep the classic var/developer-central-session.json store;
     * central-only staff sessions get an isolated per-slot 0600 encrypted file
     * so multiple staff members can be signed in concurrently.
     */
    public function centralSessionStore(?Account $localAccount, ?string $slotId = null): CentralSessionStore
    {
        if ($localAccount !== null) {
            return new CentralSessionStore($this->root);
        }
        $slot = $slotId ?? $this->ensureSlotId();
        $path = $this->centralSlotPath($slot);
        if ($path === null) {
            throw new CentralBridgeError('storage_error', 'Panel staff central session directory unavailable.');
        }
        return new CentralSessionStore($this->root, $path);
    }

    public function buildClient(?CentralApiClient $api = null): ?PanelAuthClient
    {
        if ($this->authClient !== null) {
            return $this->authClient;
        }
        try {
            $config = RemoteConfig::load();
        } catch (ContractError) {
            return null;
        }
        $origin = self::normalizeOrigin(Environment::value('APP_PUBLIC_URL', ''));
        $installationId = trim(Environment::value('FONITAS_INSTALLATION_ID', ''));
        if ($origin === null || !Identifiers::uuid($installationId)) {
            return null;
        }
        $issuer = self::normalizeOrigin(Environment::value('FONITAS_PANEL_ISSUER', ''))
            ?? self::normalizeOrigin($config->base);
        if ($issuer === null) {
            return null;
        }
        try {
            $store = $this->store();
        } catch (RuntimeException) {
            return null;
        }
        return new PanelAuthClient(
            $api ?? new CentralApiClient($config),
            $store,
            $issuer,
            $origin,
            $installationId,
        );
    }

    /**
     * Resolve the effective PanelPrincipal from either a verified Ed25519
     * central staff assertion (with 5m online recheck + 24h offline grace) or
     * a backward-compatible local Owner/Support Account.
     */
    public function resolve(?Account $localAccount, ?int $now = null): ?PanelPrincipal
    {
        $ts = $now ?? time();
        $centralPrincipal = null;
        $slotId = $this->slotId($ts);
        if ($slotId !== null) {
            $hasCachedAssertion = false;
            try {
                $hasCachedAssertion = $this->store()->load($slotId) !== null;
            } catch (RuntimeException) {
                $hasCachedAssertion = false;
            }
            if ($hasCachedAssertion) {
                $client = $this->buildClient();
                if ($client !== null) {
                    $centralSession = null;
                    $centralStore = null;
                    try {
                        $config = RemoteConfig::load();
                        $centralStore = $this->centralSessionStore($localAccount, $slotId);
                        $centralSession = $centralStore->load($this->ownerKey($localAccount), $config->base);
                    } catch (ContractError|CentralBridgeError) {
                        // Offline or unconfigured central session still allows verified 24h Ed25519 grace.
                    }
                    $centralPrincipal = $client->resolve($slotId, $centralSession, $centralStore, $ts);
                    if ($centralPrincipal === null) {
                        $this->clearSlot($localAccount);
                    }
                }
            }
        }
        return PanelGuard::resolve($centralPrincipal, $localAccount, $ts);
    }

    /**
     * Unified controller authorization helper.
     *
     * @return array{account: ?Account, principal: ?PanelPrincipal, allowed: bool}
     */
    public static function authorize(
        string $root,
        Application $app,
        PDO $pdo,
        string $capability,
        ?string $applicationId = null,
    ): array {
        $account = (new LocalSession($app->getAuthSession(), new AccountRepository($pdo)))->current();
        $ctx = new self($root, $app->getAuthSession());
        $principal = $ctx->resolve($account);
        return [
            'account' => $account,
            'principal' => $principal,
            'allowed' => PanelGuard::allows($principal, $capability, $applicationId),
        ];
    }

    /**
     * Render a consistent HTTP 403 Forbidden response for both local accounts
     * and central staff principals lacking a required capability.
     *
     * @param array<string, mixed> $site
     */
    public static function forbiddenResponse(
        Application $app,
        string $lang,
        string $root,
        PDO $pdo,
        array $site,
        ?Account $account,
        ?PanelPrincipal $principal,
    ): Response {
        $viewAccount = $principal?->forView() ?? $account?->forView() ?? ['email' => '', 'role' => 'customer'];
        $body = $app->getTemplateEngine()->render('identity/form.twig', [
            'lang' => $lang,
            'action' => 'account',
            'csrf' => $app->getCsrfToken(),
            'notice' => 'forbidden',
            'account' => $viewAccount,
            'site' => $site,
            'theme' => ThemeContext::load($root, $pdo),
        ]);
        return new Response($body, 403, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public static function staffLoginRedirect(string $lang): Response
    {
        return new Response('', 303, [
            'Location' => '/' . $lang . '/admin/fonitas',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function store(): PanelSessionStore
    {
        return $this->panelStore ?? new PanelSessionStore($this->root);
    }

    private function centralSlotPath(string $slotId): ?string
    {
        if (preg_match('/\A[0-9a-f]{32,64}\z/', $slotId) !== 1) {
            return null;
        }
        $varDir = realpath($this->root . '/var');
        if ($varDir === false || !is_dir($varDir)) {
            return null;
        }
        return $varDir . '/panel-central-' . $slotId . '.json';
    }

    private static function normalizeOrigin(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }
        $parts = parse_url($trimmed);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return null;
        }
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return $scheme . '://' . $host . $port;
    }
}
