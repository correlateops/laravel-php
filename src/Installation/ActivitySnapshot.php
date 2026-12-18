<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository;
use RuntimeException;

/** @internal Laravel normally deletes expired cache entries during a read. Never do so in a deployment check. */
final class ActivitySnapshot
{
    public static function read(Repository $cache, array $keys): array
    {
        $store = $cache->getStore();
        if ($store instanceof ArrayStore) {
            $store = clone $store;
        } elseif ($store instanceof FileStore) {
            $store = new class($store->getFilesystem(), $store->getDirectory(), null, false) extends FileStore
            {
                public function forget($key): bool
                {
                    return false;
                }
            };
        } elseif ($store instanceof DatabaseStore) {
            $table = config('cache.stores')[config('cache.default')]['table'];
            // Only integers and arrays of scalars are recorded. Exclude expired rows in SQL.
            $prefix = $store->getPrefix();
            $values = $store->getConnection()->table($table)->useWritePdo()
                ->whereIn('key', array_map(static fn ($key) => $prefix.$key, $keys))
                ->where('expiration', '>', now()->timestamp)->pluck('value', 'key');
            $snapshot = [];
            foreach ($keys as $key) {
                if (isset($values[$prefix.$key])) {
                    $snapshot[$key] = unserialize($values[$prefix.$key], ['allowed_classes' => false, 'max_depth' => 3]);
                }
            }

            return $snapshot;
        } elseif (! $store instanceof RedisStore && ! $store instanceof MemcachedStore) {
            throw new RuntimeException('No supported persistent activity cache.');
        }

        return $store->many($keys);
    }
}
