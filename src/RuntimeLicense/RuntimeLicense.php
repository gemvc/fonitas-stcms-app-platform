<?php

declare(strict_types=1);

namespace Fonitas\Platform\RuntimeLicense;

use Fonitas\Platform\FonitasIntegration\Identifiers;

final readonly class RuntimeLicense
{
    public const PROTOCOL_LEGACY = 'legacy';
    public const PROTOCOL_WEB_V1 = 'web_v1';

    /** Minimum interval (seconds) between non-blocking last_seen heartbeat writes during valid operation. */
    public const HEARTBEAT_INTERVAL_SECONDS = 300;

    public function __construct(
        private StateStore $store,
        private Authority $authority,
        private string $issuer,
        private string $origin,
        private ?\Closure $clock = null,
        private string $protocol = self::PROTOCOL_LEGACY,
        private ?string $installationId = null,
    ) {
        if (!in_array($protocol, [self::PROTOCOL_LEGACY, self::PROTOCOL_WEB_V1], true)) {
            throw new LicenseFailure();
        }
        if ($protocol === self::PROTOCOL_WEB_V1 && !Identifiers::uuid($installationId)) {
            throw new LicenseFailure();
        }
    }

    public function protocol(): string
    {
        return $this->protocol;
    }

    /**
     * Read-only cached certificate claims for dashboard display.
     * Does not refresh, heartbeat, or contact the license authority.
     *
     * @return array<string, mixed>|null
     */
    public function snapshot(int $now): ?array
    {
        try {
            $state = $this->store->read();
        } catch (LicenseFailure) {
            return null;
        }
        if ($state === null || !$this->matches($state, $now) || ($state['deactivating'] ?? false) === true) {
            return null;
        }

        return $this->cached($state, $now);
    }

    /** Production use supplies wall-clock time; tests supply deterministic times. */
    public function check(int $now, bool $force = false): bool
    {
        // Fast path: lock-free atomic read + Ed25519 verification when no refresh or state transition is due.
        // StateStore::write() uses atomic rename(), so concurrent readers always observe a complete state snapshot.
        if (!$force) {
            $observed = $this->clock === null ? $now : ($this->clock)();
            if ($observed < $now) {
                return false;
            }
            $state = $this->store->read();
            if ($state !== null
                && $this->matches($state, $observed)
                && $state['credential'] !== null
                && ($state['deactivating'] ?? false) !== true
                && !$state['denied']
                && !$state['pending']
                && $observed < $state['next_attempt']) {
                $claims = $this->cached($state, $observed);
                if ($claims !== null && $this->isValid($claims, $observed)) {
                    if ($observed - $state['last_seen'] >= self::HEARTBEAT_INTERVAL_SECONDS) {
                        $this->persistHeartbeat($observed);
                    }
                    return true;
                }
            }
        }

        // Slow path: blocking LOCK_EX for forced checks, refreshes, expiry/denial persistence, or clock-rollback guards.
        return $this->store->locked(function () use ($now, $force): bool {
            $observed = $this->clock === null ? $now : ($this->clock)();
            if ($observed < $now) {
                return false;
            }
            $now = $observed;
            $state = $this->store->read();
            if ($state === null || !$this->matches($state, $now)) {
                return false;
            }
            if ($state['credential'] === null || ($state['deactivating'] ?? false) === true) {
                return false;
            }
            $changed = $state['last_seen'] !== $now;
            $state['last_seen'] = $now;
            $claims = $this->cached($state, $now);
            $allowed = !$state['denied'] && !$state['pending'] && $claims !== null && $this->isValid($claims, $now);
            if (!$force && $now < $state['next_attempt']) {
                if ($changed) {
                    $this->store->write($state);
                }
                return $allowed;
            }
            // Record the attempt under lock before network access; crash/restart cannot reset the retry clock.
            $state['next_attempt'] = $now + 60;
            $this->store->write($state);
            try {
                $token = $this->authority->refresh($state['credential']);
            } catch (LicenseFailure $failure) {
                $finished = $this->finishedAt($state, $now);
                if ($finished === null || !$failure->transient) {
                    $state['denied'] = true;
                    $this->store->write($state);
                    return false;
                }
                $this->store->write($state);
                return $allowed && $claims !== null && $this->isValid($claims, $finished);
            }
            try {
                $finished = $this->finishedAt($state, $now) ?? throw new LicenseFailure();
                $state = $this->accept($state, $token, $finished);
                $this->store->write($state);
                return true;
            } catch (LicenseFailure) {
                // A received but unverifiable certificate is not a communication outage.
                $state['denied'] = true;
                $this->store->write($state);
                return false;
            }
        });
    }

    /** Persist the client-generated credential before consuming the one-time key. */
    public function enroll(#[\SensitiveParameter] string $key, int $now, bool $rotate = false): bool
    {
        if ($this->protocol === self::PROTOCOL_LEGACY) {
            if (!preg_match('/\Afsh_e_[0-9a-f]{64}\z/', $key)) {
                throw new LicenseFailure();
            }
        } else {
            if (trim($key) === '' || strlen($key) > 256) {
                throw new LicenseFailure();
            }
        }

        return $this->store->locked(function () use ($key, $now, $rotate): bool {
            $observed = $this->clock === null ? $now : ($this->clock)();
            if ($observed < $now) {
                throw new LicenseFailure();
            }
            $now = $observed;
            $old = $this->store->read();
            if ($old !== null && !$this->matches($old, $now)) {
                throw new LicenseFailure();
            }
            if ($old !== null && !$old['pending'] && !$rotate) {
                throw new LicenseFailure();
            }
            // An interrupted enrollment reuses the already persisted credential rather than consuming another key.
            if ($old !== null && $old['pending'] && is_string($old['credential'])) {
                $state = $old;
            } elseif ($this->protocol === self::PROTOCOL_WEB_V1) {
                $state = [
                    'version' => 2,
                    'protocol' => self::PROTOCOL_WEB_V1,
                    'installation_id' => $this->installationId,
                    'origin' => $this->origin,
                    'issuer' => $this->issuer,
                    'credential' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
                    'pending' => true,
                    'denied' => true,
                    'deactivating' => false,
                    'subject' => $old['subject'] ?? null,
                    'generation' => $old['generation'] ?? 0,
                    'last_iat' => $old['last_iat'] ?? 0,
                    'certificate' => null,
                    'jwk' => null,
                    'last_seen' => $now,
                    'next_attempt' => 0,
                ];
            } else {
                $state = [
                    'version' => 1,
                    'origin' => $this->origin,
                    'issuer' => $this->issuer,
                    'credential' => 'fsh_r_' . bin2hex(random_bytes(32)),
                    'pending' => true,
                    'denied' => true,
                    'subject' => $old['subject'] ?? null,
                    'generation' => $old['generation'] ?? 0,
                    'last_iat' => $old['last_iat'] ?? 0,
                    'certificate' => null,
                    'jwk' => null,
                    'last_seen' => $now,
                    'next_attempt' => 0,
                ];
            }
            $state['last_seen'] = $now;
            $state['next_attempt'] = $now + 60;
            $this->store->write($state);
            try {
                $token = $this->authority->enroll($key, $state['credential']);
                $finished = $this->finishedAt($state, $now) ?? throw new LicenseFailure();
                $this->store->write($this->accept($state, $token, $finished));
                return true;
            } catch (LicenseFailure) {
                // If the server consumed the key but the response was lost, refresh with the same credential.
                try {
                    $token = $this->authority->refresh($state['credential']);
                    $finished = $this->finishedAt($state, $now) ?? throw new LicenseFailure();
                    $this->store->write($this->accept($state, $token, $finished));
                    return true;
                } catch (LicenseFailure) {
                    return false;
                }
            }
        });
    }

    /**
     * Deactivate a `web_v1` runtime credential: disable local use first,
     * retain credential only for pending revocation, erase after confirmation.
     */
    public function deactivate(int $now): bool
    {
        if ($this->protocol !== self::PROTOCOL_WEB_V1 || !method_exists($this->authority, 'deactivate')) {
            throw new LicenseFailure();
        }
        return $this->store->locked(function () use ($now): bool {
            $observed = $this->clock === null ? $now : ($this->clock)();
            if ($observed < $now) {
                throw new LicenseFailure();
            }
            $now = $observed;
            $state = $this->store->read();
            if ($state === null || !$this->matches($state, $now) || !is_string($state['credential'])) {
                return false;
            }
            // Disable local use before network revocation.
            $state['denied'] = true;
            $state['deactivating'] = true;
            $state['certificate'] = null;
            $state['last_seen'] = $now;
            $this->store->write($state);

            try {
                $this->authority->deactivate($state['credential']);
            } catch (LicenseFailure) {
                return false;
            }

            $state['credential'] = null;
            $state['deactivating'] = false;
            $this->store->write($state);
            return true;
        });
    }

    /**
     * Advance last_seen under a non-blocking lock; skips silently if another worker holds the lock.
     */
    private function persistHeartbeat(int $observed): void
    {
        $this->store->tryLocked(function () use ($observed): void {
            $latest = $this->store->read();
            if ($latest !== null
                && $this->matches($latest, $observed)
                && $observed - $latest['last_seen'] >= self::HEARTBEAT_INTERVAL_SECONDS) {
                $latest['last_seen'] = $observed;
                $this->store->write($latest);
            }
        });
    }

    private function finishedAt(array &$state, int $started): ?int
    {
        $finished = $this->clock === null ? $started : ($this->clock)();
        if ($finished < $started || $finished < $state['last_seen']) {
            return null;
        }
        $state['last_seen'] = $finished;
        return $finished;
    }

    private function matches(array $state, int $now): bool
    {
        if ($state['origin'] !== $this->origin || $state['issuer'] !== $this->issuer || $now < $state['last_seen']) {
            return false;
        }
        if ($this->protocol === self::PROTOCOL_WEB_V1) {
            return ($state['version'] ?? null) === 2
                && ($state['protocol'] ?? null) === self::PROTOCOL_WEB_V1
                && ($state['installation_id'] ?? null) === $this->installationId;
        }
        return ($state['version'] ?? null) === 1;
    }

    private function cached(array $state, int $now): ?array
    {
        if ($state['certificate'] === null || $state['jwk'] === null || $state['subject'] === null) {
            return null;
        }
        try {
            $claims = $this->verifyToken($state['certificate'], $state['jwk'], $now, $state['subject']);
            if ($claims['generation'] !== $state['generation'] || $claims['iat'] !== $state['last_iat']) {
                return null;
            }
            return $claims;
        } catch (LicenseFailure) {
            return null;
        }
    }

    private function accept(array $state, #[\SensitiveParameter] string $token, int $now): array
    {
        $kid = $this->protocol === self::PROTOCOL_WEB_V1
            ? WebLicenseCertificate::kid($token)
            : Certificate::kid($token);
        $jwk = $state['jwk'] !== null && ($state['jwk']['kid'] ?? null) === $kid ? $state['jwk'] : $this->authority->jwk($kid);
        $now = $this->finishedAt($state, $now) ?? throw new LicenseFailure();
        $expectedSubject = $state['subject'];
        if ($this->protocol === self::PROTOCOL_WEB_V1 && $expectedSubject === null) {
            $expectedSubject = ['installation_id' => (string) $this->installationId];
        }
        $claims = $this->verifyToken($token, $jwk, $now, $expectedSubject);
        if (!$this->isValid($claims, $now) || $claims['iat'] < $state['last_iat']
            || $claims['generation'] < $state['generation']
            || (!$state['pending'] && $claims['generation'] !== $state['generation'])
            || ($state['pending'] && $state['generation'] !== 0 && $claims['generation'] <= $state['generation'])) {
            throw new LicenseFailure();
        }
        $state['subject'] = $this->protocol === self::PROTOCOL_WEB_V1
            ? WebLicenseCertificate::subject($claims)
            : Certificate::subject($claims);
        $state['certificate'] = $token;
        $state['jwk'] = $jwk;
        $state['generation'] = $claims['generation'];
        $state['last_iat'] = $claims['iat'];
        $state['pending'] = false;
        $state['denied'] = false;
        if ($this->protocol === self::PROTOCOL_WEB_V1) {
            $state['deactivating'] = false;
        }
        $state['next_attempt'] = $claims['refresh_after'];
        return $state;
    }

    /** @param array<string, mixed> $jwk @param array<string, string>|null $subject @return array<string, mixed> */
    private function verifyToken(#[\SensitiveParameter] string $token, array $jwk, int $now, ?array $subject): array
    {
        return $this->protocol === self::PROTOCOL_WEB_V1
            ? WebLicenseCertificate::verify($token, $jwk, $this->issuer, $this->origin, $now, $subject)
            : Certificate::verify($token, $jwk, $this->issuer, $this->origin, $now, $subject);
    }

    /** @param array<string, mixed> $claims */
    private function isValid(array $claims, int $now): bool
    {
        return $this->protocol === self::PROTOCOL_WEB_V1
            ? WebLicenseCertificate::valid($claims, $now)
            : Certificate::valid($claims, $now);
    }
}
