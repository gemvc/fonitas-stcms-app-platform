<?php

declare(strict_types=1);

namespace Fonitas\Platform\DeveloperBridge;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Security\DataCipher;

/**
 * Private server-side storage (0600, outside public/) for the Owner's central
 * Fonitas session and short-lived MFA login challenge.
 */
final class CentralSessionStore
{
    private const MAX_BYTES = 65536;
    private const MFA_TTL_SECONDS = 300;
    private readonly string $path;
    private readonly DataCipher $cipher;
    private int $lockDepth = 0;

    public function __construct(string $root, ?string $overridePath = null, ?DataCipher $cipher = null)
    {
        $path = $overridePath ?? Environment::value('FONITAS_DEVELOPER_SESSION_FILE', $root . '/var/developer-central-session.json');
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw new CentralBridgeError('storage_error', 'Developer session path must be an absolute private path.');
        }
        $parent = realpath(dirname($path));
        $public = realpath($root . '/public');
        $name = basename($path);
        if ($parent === false || in_array($name, ['.', '..', ''], true)
            || ($public !== false && ($parent === $public || str_starts_with($parent, $public . '/')))) {
            throw new CentralBridgeError('storage_error', 'Developer session directory must exist outside public root.');
        }
        $this->path = $parent . '/' . $name;
        if (is_link($this->path) || is_link($this->path . '.lock')) {
            throw new CentralBridgeError('storage_error', 'Developer session file cannot be a symbolic link.');
        }
        $this->cipher = $cipher ?? DataCipher::fromEnvironment();
    }

    /**
     * Execute $operation under a re-entrant exclusive file lock (LOCK_EX) on a
     * private sidecar lock file so concurrent requests cannot race on rotating
     * central refresh tokens or session writes.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function locked(callable $operation): mixed
    {
        if ($this->lockDepth > 0) {
            return $operation();
        }
        $lockPath = $this->path . '.lock';
        if (is_link($lockPath)) {
            throw new CentralBridgeError('storage_error', 'Developer session lock cannot be a symbolic link.');
        }
        $oldUmask = umask(0077);
        try {
            $handle = @fopen($lockPath, 'c+b');
        } finally {
            umask($oldUmask);
        }
        if ($handle === false) {
            throw new CentralBridgeError('storage_error', 'Unable to open developer session lock.');
        }
        $this->lockDepth++;
        try {
            $stat = fstat($handle);
            if (!is_array($stat) || ($stat['mode'] & 0170077) !== 0100000) {
                throw new CentralBridgeError('storage_error', 'Unsafe developer session lock permissions.');
            }
            if (!flock($handle, LOCK_EX)) {
                throw new CentralBridgeError('storage_error', 'Unable to acquire developer session lock.');
            }
            return $operation();
        } finally {
            $this->lockDepth--;
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function load(int $ownerAccountId, string $apiBase): ?CentralSession
    {
        $data = $this->readRaw();
        if ($data === null || !is_array($data['session'] ?? null)) {
            return null;
        }
        $s = $data['session'];
        if (($s['owner_account_id'] ?? null) !== $ownerAccountId
            || ($s['api_base'] ?? null) !== $apiBase
            || !is_string($s['access_token'] ?? null)
            || !is_string($s['refresh_token'] ?? null)
            || !is_string($s['user_id'] ?? null)
            || !is_string($s['email'] ?? null)
            || !is_string($s['display_name'] ?? null)
            || !is_string($s['connected_at'] ?? null)) {
            return null;
        }
        $orgId = is_string($s['organization_id'] ?? null) && $s['organization_id'] !== '' ? $s['organization_id'] : null;
        $orgName = is_string($s['organization_name'] ?? null) && $s['organization_name'] !== '' ? $s['organization_name'] : null;
        try {
            $accessToken = $this->cipher->decrypt($s['access_token'], 'central_session:access_token:' . $ownerAccountId);
            $refreshToken = $this->cipher->decrypt($s['refresh_token'], 'central_session:refresh_token:' . $ownerAccountId);
            return new CentralSession(
                $ownerAccountId,
                $apiBase,
                $accessToken,
                $refreshToken,
                $s['user_id'],
                $s['email'],
                $s['display_name'],
                $orgId,
                $orgName,
                $s['connected_at'],
            );
        } catch (CentralBridgeError|\RuntimeException) {
            return null;
        }
    }

    public function save(CentralSession $session): void
    {
        $payload = [
            'version' => 1,
            'session' => [
                'owner_account_id' => $session->ownerAccountId,
                'api_base' => $session->apiBase,
                'access_token' => $this->cipher->encrypt($session->accessToken, 'central_session:access_token:' . $session->ownerAccountId),
                'refresh_token' => $this->cipher->encrypt($session->refreshToken, 'central_session:refresh_token:' . $session->ownerAccountId),
                'user_id' => $session->userId,
                'email' => $session->email,
                'display_name' => $session->displayName,
                'organization_id' => $session->organizationId,
                'organization_name' => $session->organizationName,
                'connected_at' => $session->connectedAt,
            ],
        ];
        $this->locked(function () use ($payload): void {
            $this->writeRaw($payload);
        });
    }

    public function savePendingMfa(int $ownerAccountId, string $apiBase, string $email, #[\SensitiveParameter] string $challengeToken): void
    {
        $payload = [
            'version' => 1,
            'pending_mfa' => [
                'owner_account_id' => $ownerAccountId,
                'api_base' => $apiBase,
                'email' => $email,
                'challenge_token' => $this->cipher->encrypt($challengeToken, 'central_session:challenge_token:' . $ownerAccountId),
                'expires_at' => time() + self::MFA_TTL_SECONDS,
            ],
        ];
        $this->locked(function () use ($payload): void {
            $this->writeRaw($payload);
        });
    }

    /** @return array{email: string, challenge_token: string}|null */
    public function loadPendingMfa(int $ownerAccountId, string $apiBase): ?array
    {
        $data = $this->readRaw();
        if ($data === null || !is_array($data['pending_mfa'] ?? null)) {
            return null;
        }
        $m = $data['pending_mfa'];
        if (($m['owner_account_id'] ?? null) !== $ownerAccountId
            || ($m['api_base'] ?? null) !== $apiBase
            || !is_string($m['email'] ?? null)
            || !is_string($m['challenge_token'] ?? null)
            || !is_int($m['expires_at'] ?? null)
            || $m['expires_at'] < time()) {
            return null;
        }
        try {
            $challenge = $this->cipher->decrypt($m['challenge_token'], 'central_session:challenge_token:' . $ownerAccountId);
        } catch (\RuntimeException) {
            return null;
        }
        return [
            'email' => $m['email'],
            'challenge_token' => $challenge,
        ];
    }

    public function clear(): void
    {
        $this->locked(function (): void {
            clearstatcache(true, $this->path);
            if (file_exists($this->path) && !is_link($this->path)) {
                @unlink($this->path);
            }
        });
    }

    /** @return array<string, mixed>|null */
    private function readRaw(): ?array
    {
        clearstatcache(true, $this->path);
        if (!file_exists($this->path)) {
            return null;
        }
        $mode = fileperms($this->path);
        if (is_link($this->path) || !is_file($this->path) || $mode === false
            || ($mode & 0007) !== 0 || ($mode & 0020) !== 0 || !is_readable($this->path)
            || filesize($this->path) > self::MAX_BYTES) {
            throw new CentralBridgeError('storage_error', 'Unsafe developer session file permissions.');
        }
        $raw = file_get_contents($this->path);
        if ($raw === false) {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $payload */
    private function writeRaw(array $payload): void
    {
        $dir = dirname($this->path);
        if (!is_writable($dir) || is_link($this->path)) {
            throw new CentralBridgeError('storage_error', 'Developer session directory is not writable.');
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = tempnam($dir, '.devsess_');
        if ($tmp === false || dirname($tmp) !== $dir) {
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            throw new CentralBridgeError('storage_error', 'Unable to allocate temporary session file.');
        }
        try {
            if (@chmod($tmp, 0600) === false) {
                throw new CentralBridgeError('storage_error', 'Unable to secure temporary session file.');
            }
            $handle = @fopen($tmp, 'wb');
            if ($handle === false) {
                throw new CentralBridgeError('storage_error', 'Unable to open temporary session file.');
            }
            try {
                if (fwrite($handle, $json) !== strlen($json) || !fflush($handle) || !fsync($handle)) {
                    throw new CentralBridgeError('storage_error', 'Unable to flush developer session.');
                }
            } finally {
                fclose($handle);
            }
            if (!@rename($tmp, $this->path)) {
                throw new CentralBridgeError('storage_error', 'Unable to persist developer session.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
