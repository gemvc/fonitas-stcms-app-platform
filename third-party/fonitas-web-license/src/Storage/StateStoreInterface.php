<?php

declare(strict_types=1);

namespace Fonitas\WebLicense\Storage;

/**
 * Pluggable durable state storage for runtime credentials, cached certificates,
 * and clock high-water marks. Implementations MUST serialize concurrent access.
 */
interface StateStoreInterface
{
    /**
     * Execute $callback while holding an exclusive lock for this installation's state.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function locked(callable $callback): mixed;

    /** @return array<string, mixed>|null */
    public function read(): ?array;

    /** @param array<string, mixed> $state */
    public function write(array $state): void;
}
