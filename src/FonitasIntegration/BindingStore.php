<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

use Fonitas\Platform\Configuration\Environment;
use Fonitas\Platform\Security\DataCipher;

final class BindingStore
{
    public const MAX_APPLICATIONS = 100;
    private const MAX_BYTES = 65536;
    private readonly string $path;
    private readonly DataCipher $cipher;

    public function __construct(string $root, ?DataCipher $cipher = null)
    {
        $rawPath = Environment::value('FONITAS_BINDING_FILE', 'var/fonitas-binding.json');
        try {
            $path = Environment::resolvePath($root, $rawPath !== '' ? $rawPath : 'var/fonitas-binding.json');
        } catch (\RuntimeException) {
            throw new ContractError('Binding file must have a valid private path.');
        }
        $parent = realpath(dirname($path));
        $public = realpath($root . '/public');
        $name = basename($path);
        if ($parent === false || $public === false || $parent === $public
            || str_starts_with($parent, $public . '/') || in_array($name, ['.', '..', ''], true)) {
            throw new ContractError('Binding directory must exist outside public root.');
        }
        $this->path = $parent . '/' . $name;
        if (is_link($this->path)) {
            throw new ContractError('Binding file cannot be a symbolic link.');
        }
        $this->cipher = $cipher ?? DataCipher::fromEnvironment();
    }

    /** @return list<Binding> */
    public function loadAll(RemoteConfig $config): array
    {
        clearstatcache(true, $this->path);
        if (!file_exists($this->path)) {
            return [];
        }
        $mode = fileperms($this->path);
        if (is_link($this->path) || !is_file($this->path) || $mode === false
            || ($mode & 0007) !== 0 || ($mode & 0020) !== 0 || !is_readable($this->path)
            || filesize($this->path) > self::MAX_BYTES) {
            throw new ContractError('Unsafe installation binding file.');
        }
        $raw = file_get_contents($this->path);
        if ($raw === false) {
            throw new ContractError('Installation binding unreadable.');
        }
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ContractError('Invalid installation binding.');
        }
        if (!is_array($data) || ($data['origin'] ?? null) !== $config->origin
            || ($data['api_base'] ?? null) !== $config->base) {
            throw new ContractError('Installation binding does not match server configuration.');
        }
        // Backward-compatible v1 single-application format.
        if (!array_key_exists('version', $data) && array_key_exists('application_id', $data)) {
            if (!is_string($data['application_id'] ?? null) || !is_string($data['token'] ?? null)) {
                throw new ContractError('Invalid installation binding.');
            }
            $token = $this->decryptToken($data['token'], $data['application_id'], $config->origin);
            return [new Binding($data['application_id'], $config->origin, $config->base, $token)];
        }
        // Multi-application v2 format.
        if (($data['version'] ?? null) !== 2 || !is_array($data['applications'] ?? null)
            || !array_is_list($data['applications']) || count($data['applications']) > self::MAX_APPLICATIONS) {
            throw new ContractError('Invalid installation binding.');
        }
        $bindings = [];
        $seen = [];
        foreach ($data['applications'] as $entry) {
            if (!is_array($entry) || !is_string($entry['application_id'] ?? null)
                || !is_string($entry['token'] ?? null) || isset($seen[$entry['application_id']])) {
                throw new ContractError('Invalid installation binding.');
            }
            $seen[$entry['application_id']] = true;
            $token = $this->decryptToken($entry['token'], $entry['application_id'], $config->origin);
            $bindings[] = new Binding($entry['application_id'], $config->origin, $config->base, $token);
        }
        return $bindings;
    }

    /** Load one binding by application ID, or the sole binding when only one app is connected. */
    public function load(RemoteConfig $config, ?string $applicationId = null): ?Binding
    {
        $bindings = $this->loadAll($config);
        if ($applicationId !== null) {
            foreach ($bindings as $binding) {
                if ($binding->applicationId === $applicationId) {
                    return $binding;
                }
            }
            return null;
        }
        return count($bindings) === 1 ? $bindings[0] : null;
    }

    /** Only the CLI operator may replace this credential; not a web use case. */
    public function assertWritable(): void
    {
        if (!is_writable(dirname($this->path)) || is_link($this->path)
            || (file_exists($this->path) && !is_writable($this->path))) {
            throw new ContractError('Binding directory unavailable for operator.');
        }
    }

    /** @param list<Binding> $bindings */
    public function saveAll(RemoteConfig $config, array $bindings): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new ContractError('Installation binding is CLI-only.');
        }
        if (count($bindings) > self::MAX_APPLICATIONS) {
            throw new ContractError('Too many bound applications.');
        }
        $applications = [];
        $seen = [];
        foreach ($bindings as $binding) {
            if (!$binding instanceof Binding || $binding->origin !== $config->origin
                || $binding->base !== $config->base || isset($seen[$binding->applicationId])) {
                throw new ContractError('Invalid installation binding.');
            }
            $seen[$binding->applicationId] = true;
            $applications[] = [
                'application_id' => $binding->applicationId,
                'token' => $this->cipher->encrypt($binding->token, 'binding:' . $binding->applicationId . ':' . $config->origin),
            ];
        }
        $this->writePayload([
            'version' => 2,
            'origin' => $config->origin,
            'api_base' => $config->base,
            'applications' => $applications,
        ]);
    }

    /** Add a new bound application or rotate the token for an existing one. */
    public function upsert(RemoteConfig $config, Binding $binding): void
    {
        $existing = $this->loadAll($config);
        $updated = [];
        $replaced = false;
        foreach ($existing as $current) {
            if ($current->applicationId === $binding->applicationId) {
                $updated[] = $binding;
                $replaced = true;
            } else {
                $updated[] = $current;
            }
        }
        if (!$replaced) {
            $updated[] = $binding;
        }
        $this->saveAll($config, $updated);
    }

    /** Remove one bound application by UUID; returns false if it was not bound. */
    public function remove(RemoteConfig $config, string $applicationId): bool
    {
        if (!Identifiers::uuid($applicationId)) {
            throw new ContractError('Invalid application identifier.');
        }
        $existing = $this->loadAll($config);
        $remaining = array_values(array_filter(
            $existing,
            static fn (Binding $b): bool => $b->applicationId !== $applicationId,
        ));
        if (count($remaining) === count($existing)) {
            return false;
        }
        $this->saveAll($config, $remaining);
        return true;
    }

    public function save(Binding $binding): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new ContractError('Installation binding is CLI-only.');
        }
        $this->writePayload([
            'version' => 2,
            'origin' => $binding->origin,
            'api_base' => $binding->base,
            'applications' => [[
                'application_id' => $binding->applicationId,
                'token' => $binding->token,
            ]],
        ]);
    }

    private function writePayload(#[\SensitiveParameter] array $payload): void
    {
        $this->assertWritable();
        $temp = tempnam(dirname($this->path), '.binding-');
        if ($temp === false || dirname($temp) !== dirname($this->path)) {
            if (is_string($temp)) {
                @unlink($temp);
            }
            throw new ContractError('Could not allocate binding file.');
        }
        try {
            if (!chmod($temp, 0600) || file_put_contents($temp, json_encode($payload, JSON_THROW_ON_ERROR) . "\n") === false
                || !rename($temp, $this->path)) {
                throw new ContractError('Could not persist installation binding.');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    private function decryptToken(string $stored, string $applicationId, string $origin): string
    {
        try {
            return $this->cipher->decrypt($stored, 'binding:' . $applicationId . ':' . $origin);
        } catch (\RuntimeException) {
            throw new ContractError('Unable to decrypt installation binding token.');
        }
    }
}
