<?php

namespace App\Support;

use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Str;

/**
 * Cache entries scoped to one workspace and invalidated together.
 *
 * Every key embeds the workspace's current version token, so flush() drops
 * all of a workspace's entries with a single write. This works on every cache
 * store (Redis, database, array), unlike cache tags.
 */
class WorkspaceCache
{
    public function __construct(private Repository $cache) {}

    /**
     * Stale-while-revalidate: the value is fresh for $ttl[0] seconds, then served
     * for up to $ttl[1] seconds while a deferred callback refreshes it.
     *
     * @template TValue
     *
     * @param  array{0: int, 1: int}  $ttl
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public function remember(int $workspaceId, string $name, array $ttl, Closure $callback): mixed
    {
        $key = $this->key($workspaceId, $name);

        if ($this->cache->has($key)) {
            return $this->cache->flexible($key, $ttl, $callback);
        }

        // A ticket change makes every open dashboard reload at once. Only one
        // request computes the missing entry; the others wait and read it.
        try {
            return $this->cache->withoutOverlapping(
                "{$key}:compute",
                fn () => $this->cache->flexible($key, $ttl, $callback),
                lockFor: 30,
                waitFor: 10,
            );
        } catch (LockTimeoutException) {
            return $callback();
        }
    }

    /** Invalidate every entry cached for the workspace. */
    public function flush(int $workspaceId): void
    {
        $this->cache->forever($this->versionKey($workspaceId), Str::random(16));
    }

    private function key(int $workspaceId, string $name): string
    {
        return "desk:workspace:{$workspaceId}:{$this->version($workspaceId)}:{$name}";
    }

    private function version(int $workspaceId): string
    {
        return $this->cache->rememberForever($this->versionKey($workspaceId), fn () => Str::random(16));
    }

    private function versionKey(int $workspaceId): string
    {
        return "desk:workspace:{$workspaceId}:version";
    }
}
