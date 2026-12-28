<?php

declare(strict_types=1);

namespace Fonitas\WebLicense;

use Fonitas\WebLicense\Exception\LicenseDeniedException;
use Fonitas\WebLicense\Exception\LicenseException;
use Fonitas\WebLicense\Exception\TransportException;
use Fonitas\WebLicense\Storage\FileStateStore;
use Fonitas\WebLicense\Storage\StateStoreInterface;
use Fonitas\WebLicense\Transport\AuthorityInterface;
use Fonitas\WebLicense\Transport\HttpAuthority;

/**
 * Main entry point for Fonitas Web License v1.0.0 in PHP applications.
 *
 * Manages activation, cached verification, scheduled/on-demand refresh,
 * 24-hour bounded offline grace, key rotation, and clean deactivation.
 */
final class WebLicense
{
    private const int RETRY_BACKOFF_SECONDS = 60;
    private const int STATE_VERSION = 1;

    private readonly StateStoreInterface $store;
    private readonly AuthorityInterface $authority;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock Optional UTC epoch clock for deterministic testing
     */
    public function __construct(
        private readonly Config $config,
        StateStoreInterface $store,
        ?AuthorityInterface $authority = null,
        ?\Closure $clock = null,
    ) {
        if (!extension_loaded('sodium')) {
            throw new LicenseException('ext-sodium is required.');
        }
        $this->store = $store;
        $this->authority = $authority ?? new HttpAuthority($config);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Quick factory for developer web applications (WEB_APPLICATION profile).
     */
    public static function forApplication(
        string $origin,
        string $installationId,
        string $applicationId,
        string $stateDir,
        string $issuer = Config::DEFAULT_ISSUER,
        string $apiBaseUrl = Config::DEFAULT_API_BASE_URL,
    ): self {
        $config = new Config(
            profile: Profile::WebApplication,
            origin: $origin,
            installationId: $installationId,
            applicationId: $applicationId,
            issuer: $issuer,
            apiBaseUrl: $apiBaseUrl,
        );
        return new self($config, new FileStateStore($stateDir, $config));
    }

    /**
     * Quick factory for standalone self-hosted platforms (SELFHOSTED_PLATFORM profile).
     */
    public static function forPlatform(
        string $origin,
        string $installationId,
        string $stateDir,
        string $issuer = Config::DEFAULT_ISSUER,
        string $apiBaseUrl = Config::DEFAULT_API_BASE_URL,
    ): self {
        $config = new Config(
            profile: Profile::SelfhostedPlatform,
            origin: $origin,
            installationId: $installationId,
            applicationId: null,
            issuer: $issuer,
            apiBaseUrl: $apiBaseUrl,
        );
        return new self($config, new FileStateStore($stateDir, $config));
    }

    /**
     * Verify that the incoming HTTP Host header matches the configured canonical origin.
     * Never derive the license origin from client headers.
     */
    public function assertHttpHost(?string $httpHost = null): void
    {
        $host = strtolower(trim($httpHost ?? (string) ($_SERVER['HTTP_HOST'] ?? '')));
        if ($host !== $this->config->expectedHost()) {
            throw new LicenseDeniedException('HTTP Host does not match configured license origin.', Decision::Scope);
        }
    }

    /**
     * Activate this installation with a one-time enrollment key.
     * Persists a fresh 32-byte unpadded base64url runtime credential before consuming the key.
     */
    public function activate(#[\SensitiveParameter] string $enrollmentKey, bool $rotate = false): Claims
    {
        if (trim($enrollmentKey) === '' || strlen($enrollmentKey) > 256) {
            throw new LicenseException('Invalid enrollment key.');
        }

        return $this->store->locked(function () use ($enrollmentKey, $rotate): Claims {
            $now = ($this->clock)();
            $old = $this->store->read();
            if ($old !== null && !$this->matchesConfig($old, $now)) {
                throw new LicenseDeniedException('Stored license state does not match configuration or clock rolled back.');
            }
            if ($old !== null && !($old['pending'] ?? false) && !$rotate) {
                throw new LicenseException('Installation is already activated. Pass rotate: true to rotate credentials.');
            }

            // Reuse pending credential on retry after interrupted activation.
            if ($old !== null && ($old['pending'] ?? false) === true && is_string($old['credential'] ?? null)) {
                $state = $old;
            } else {
                $state = [
                    'version' => self::STATE_VERSION,
                    'profile' => $this->config->profile->value,
                    'issuer' => $this->config->issuer,
                    'origin' => $this->config->origin,
                    'installation_id' => $this->config->installationId,
                    'application_id' => $this->config->applicationId,
                    'credential' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
                    'pending' => true,
                    'denied' => true,
                    'deactivating' => false,
                    'subject' => $old['subject'] ?? null,
                    'generation' => is_int($old['generation'] ?? null) ? $old['generation'] : 0,
                    'last_iat' => is_int($old['last_iat'] ?? null) ? $old['last_iat'] : 0,
                    'certificate' => null,
                    'jwk' => null,
                    'last_seen' => $now,
                    'next_attempt' => 0,
                ];
            }

            $state['last_seen'] = $now;
            $state['next_attempt'] = $now + self::RETRY_BACKOFF_SECONDS;
            $this->store->write($state);

            $credential = (string) $state['credential'];
            try {
                $token = $this->authority->activate($enrollmentKey, $credential);
                $finished = $this->advanceClock($state, $now);
                [$state, $claims] = $this->acceptToken($state, $token, $finished);
                $this->store->write($state);
                return $claims;
            } catch (TransportException $firstError) {
                // If the server consumed the one-time enrollment key but the reply was lost,
                // recover using refresh() with the already persisted runtime credential.
                try {
                    $token = $this->authority->refresh($credential);
                    $finished = $this->advanceClock($state, $now);
                    [$state, $claims] = $this->acceptToken($state, $token, $finished);
                    $this->store->write($state);
                    return $claims;
                } catch (\Throwable) {
                    throw new LicenseDeniedException('License activation failed: ' . $firstError->getMessage());
                }
            }
        });
    }

    /**
     * Check whether this installation currently holds a valid license.
     * Refreshes automatically when at or past refresh_after (or when $forceRefresh is true).
     */
    public function check(bool $forceRefresh = false): bool
    {
        return $this->claims($forceRefresh) !== null;
    }

    /**
     * Assert that the license is valid and return its verified Claims, or throw LicenseDeniedException.
     */
    public function assertAllowed(bool $forceRefresh = false): Claims
    {
        $claims = $this->claims($forceRefresh);
        if ($claims === null) {
            throw new LicenseDeniedException('License is not valid or has expired.');
        }
        return $claims;
    }

    /**
     * Return verified Claims if currently authorized, or null otherwise.
     */
    public function claims(bool $forceRefresh = false): ?Claims
    {
        return $this->store->locked(function () use ($forceRefresh): ?Claims {
            $now = ($this->clock)();
            $state = $this->store->read();
            if ($state === null || !$this->matchesConfig($state, $now)) {
                return null;
            }
            if (!is_string($state['credential'] ?? null) || ($state['deactivating'] ?? false) === true) {
                return null;
            }

            $changed = ($state['last_seen'] ?? 0) !== $now;
            $state['last_seen'] = $now;

            $cached = $this->verifyCached($state, $now);
            $allowed = ($state['denied'] ?? true) === false
                && ($state['pending'] ?? true) === false
                && $cached !== null
                && $cached->isAllowed();

            if (!$forceRefresh && $now < (int) ($state['next_attempt'] ?? 0)) {
                if ($changed) {
                    $this->store->write($state);
                }
                return $allowed ? $cached->claims : null;
            }

            // Persist retry window under lock before network access so crashes cannot reset backoff.
            $state['next_attempt'] = $now + self::RETRY_BACKOFF_SECONDS;
            $this->store->write($state);

            try {
                $token = $this->authority->refresh($state['credential']);
            } catch (TransportException $e) {
                $finished = ($this->clock)();
                if ($finished < $now || $finished < (int) $state['last_seen'] || !$e->transient) {
                    $state['denied'] = true;
                    $this->store->write($state);
                    return null;
                }
                $state['last_seen'] = $finished;
                $this->store->write($state);
                if (!$allowed) {
                    return null;
                }
                // Recheck cached expiry against post-network time (never extend past signed exp).
                $rechecked = $this->verifyCached($state, $finished);
                return $rechecked !== null && $rechecked->isAllowed() ? $rechecked->claims : null;
            }

            try {
                $finished = $this->advanceClock($state, $now);
                [$state, $claims] = $this->acceptToken($state, $token, $finished);
                $this->store->write($state);
                return $claims;
            } catch (LicenseException) {
                // Received an unverifiable or policy-violating certificate: fail closed immediately.
                $state['denied'] = true;
                $this->store->write($state);
                return null;
            }
        });
    }

    /**
     * Check whether the active valid license grants a specific feature identifier.
     * Unknown features default to denied.
     */
    public function hasFeature(string $feature): bool
    {
        $claims = $this->claims();
        return $claims !== null && $claims->hasFeature($feature);
    }

    /**
     * Return the active license tier, or null if not currently licensed.
     */
    public function tier(): ?string
    {
        return $this->claims()?->tier;
    }

    /**
     * Deactivate this installation: disable local use first, then revoke upstream,
     * and erase the runtime credential once confirmed (204).
     */
    public function deactivate(): bool
    {
        return $this->store->locked(function (): bool {
            $now = ($this->clock)();
            $state = $this->store->read();
            if ($state === null || !$this->matchesConfig($state, $now) || !is_string($state['credential'] ?? null)) {
                return false;
            }

            // Disable local use before making the network revocation call.
            $state['denied'] = true;
            $state['deactivating'] = true;
            $state['certificate'] = null;
            $state['last_seen'] = $now;
            $this->store->write($state);

            try {
                $this->authority->deactivate($state['credential']);
            } catch (TransportException) {
                return false;
            }

            $state['credential'] = null;
            $state['deactivating'] = false;
            $this->store->write($state);
            return true;
        });
    }

    /** @param array<string, mixed> $state */
    private function advanceClock(array &$state, int $started): int
    {
        $finished = ($this->clock)();
        if ($finished < $started || $finished < (int) ($state['last_seen'] ?? 0)) {
            throw new LicenseDeniedException('System clock rollback detected.', Decision::Rollback);
        }
        $state['last_seen'] = $finished;
        return $finished;
    }

    /** @param array<string, mixed> $state */
    private function matchesConfig(array $state, int $now): bool
    {
        return ($state['version'] ?? null) === self::STATE_VERSION
            && ($state['profile'] ?? null) === $this->config->profile->value
            && ($state['issuer'] ?? null) === $this->config->issuer
            && ($state['origin'] ?? null) === $this->config->origin
            && ($state['installation_id'] ?? null) === $this->config->installationId
            && ($state['application_id'] ?? null) === $this->config->applicationId
            && is_int($state['last_seen'] ?? null)
            && $now >= $state['last_seen'];
    }

    /** @param array<string, mixed> $state */
    private function verifyCached(array $state, int $now): ?VerificationResult
    {
        if (!is_string($state['certificate'] ?? null)
            || !is_array($state['jwk'] ?? null)
            || !is_array($state['subject'] ?? null)
            || !is_int($state['generation'] ?? null)
            || !is_int($state['last_iat'] ?? null)) {
            return null;
        }

        $result = CertificateVerifier::verify(
            token: $state['certificate'],
            jwk: $state['jwk'],
            profile: $this->config->profile,
            expectedScope: $this->expectedScope($state['subject']),
            now: $now,
            expectedGeneration: $state['generation'],
            lastIat: $state['last_iat'],
            lastSeen: (int) $state['last_seen'],
        );

        if (!$result->isAllowed() || $result->claims === null) {
            return null;
        }
        if ($result->claims->iat !== $state['last_iat'] || $result->claims->generation !== $state['generation']) {
            return null;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $state
     * @return array{0: array<string, mixed>, 1: Claims}
     */
    private function acceptToken(array $state, #[\SensitiveParameter] string $token, int $now): array
    {
        $kid = CertificateVerifier::extractKid($token);
        if ($kid === null) {
            throw new LicenseDeniedException('Invalid certificate header.', Decision::Header);
        }

        $cachedJwk = is_array($state['jwk'] ?? null) ? $state['jwk'] : null;
        $jwk = ($cachedJwk !== null && ($cachedJwk['kid'] ?? null) === $kid)
            ? $cachedJwk
            : $this->authority->fetchJwk($kid);

        $now = $this->advanceClock($state, $now);
        $pending = ($state['pending'] ?? false) === true;
        $prevGeneration = is_int($state['generation'] ?? null) ? $state['generation'] : 0;
        $prevIat = is_int($state['last_iat'] ?? null) ? $state['last_iat'] : 0;
        $expectedGeneration = (!$pending && $prevGeneration > 0) ? $prevGeneration : null;

        $result = CertificateVerifier::verify(
            token: $token,
            jwk: $jwk,
            profile: $this->config->profile,
            expectedScope: $this->expectedScope(is_array($state['subject'] ?? null) ? $state['subject'] : null),
            now: $now,
            expectedGeneration: $expectedGeneration,
            lastIat: $prevIat,
            lastSeen: (int) $state['last_seen'],
        );

        if (!$result->isAllowed() || $result->claims === null) {
            throw new LicenseDeniedException('Certificate verification rejected: ' . $result->decision->value, $result->decision);
        }

        $claims = $result->claims;
        if ($pending && $prevGeneration > 0 && $claims->generation <= $prevGeneration) {
            throw new LicenseDeniedException('Rotation must advance certificate generation.', Decision::Rollback);
        }

        $state['subject'] = $claims->subjectScope();
        $state['certificate'] = $token;
        $state['jwk'] = $jwk;
        $state['generation'] = $claims->generation;
        $state['last_iat'] = $claims->iat;
        $state['pending'] = false;
        $state['denied'] = false;
        $state['deactivating'] = false;
        $state['next_attempt'] = $claims->refreshAfter;

        return [$state, $claims];
    }

    /**
     * @param array<string, mixed>|null $subject
     * @return array<string, string>
     */
    private function expectedScope(?array $subject): array
    {
        $scope = [
            'iss' => $this->config->issuer,
            'origin' => $this->config->origin,
            'installation_id' => $this->config->installationId,
        ];
        if ($this->config->applicationId !== null) {
            $scope['application_id'] = $this->config->applicationId;
        }
        if ($subject !== null) {
            foreach (['sub', 'organization_id'] as $key) {
                if (is_string($subject[$key] ?? null)) {
                    $scope[$key] = $subject[$key];
                }
            }
        }
        return $scope;
    }
}
