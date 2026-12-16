<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

use Fonitas\Platform\Configuration\Environment;

final class BindingStore
{
    private readonly string $path;

    public function __construct(string $root)
    {
        $path = Environment::value('FONITAS_BINDING_FILE', $root . '/var/fonitas-binding.json');
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw new ContractError('Binding file must have an absolute private path.');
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
    }

    public function load(RemoteConfig $config): ?Binding
    {
        clearstatcache(true, $this->path);
        if (!file_exists($this->path)) {
            return null;
        }
        $mode = fileperms($this->path);
        if (is_link($this->path) || !is_file($this->path) || $mode === false
            || ($mode & 0007) !== 0 || ($mode & 0020) !== 0 || !is_readable($this->path)
            || filesize($this->path) > 4096) {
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
        if (!is_array($data) || !is_string($data['application_id'] ?? null)
            || !is_string($data['token'] ?? null) || ($data['origin'] ?? null) !== $config->origin
            || ($data['api_base'] ?? null) !== $config->base) {
            throw new ContractError('Installation binding does not match server configuration.');
        }
        return new Binding($data['application_id'], $config->origin, $config->base, $data['token']);
    }

    /** Only the CLI operator may replace this credential; not a web use case. */
    public function assertWritable(): void
    {
        if (!is_writable(dirname($this->path)) || is_link($this->path)
            || (file_exists($this->path) && !is_writable($this->path))) {
            throw new ContractError('Binding directory unavailable for operator.');
        }
    }

    public function save(Binding $binding): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new ContractError('Installation binding is CLI-only.');
        }
        $this->assertWritable();
        $temp = tempnam(dirname($this->path), '.binding-');
        if ($temp === false || dirname($temp) !== dirname($this->path)) {
            if (is_string($temp)) {
                @unlink($temp);
            }
            throw new ContractError('Could not allocate binding file.');
        }
        try {
            if (!chmod($temp, 0600) || file_put_contents($temp, json_encode([
                'application_id' => $binding->applicationId,
                'origin' => $binding->origin,
                'api_base' => $binding->base,
                'token' => $binding->token,
            ], JSON_THROW_ON_ERROR) . "\n") === false || !rename($temp, $this->path)) {
                throw new ContractError('Could not persist installation binding.');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
