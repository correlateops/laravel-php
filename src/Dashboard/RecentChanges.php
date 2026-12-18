<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Installation\ActivitySnapshot;
use CorrelateOps\LaravelPhp\LocalEventQueue;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** @internal Best-effort operator history. Only server-defined actions and references enter the cache. */
final readonly class RecentChanges
{
    private const LIMIT = 20;

    private const SECONDS = 7 * 86400;

    public const ACTIONS = [
        'admin.create' => 'Create admin', 'admin.rotate' => 'Rotate password', 'admin.revoke' => 'Revoke admin',
        'rule.create' => 'Create rule', 'rule.save' => 'Edit rule', 'rule.enable' => 'Enable rule',
        'rule.disable' => 'Disable rule', 'rule.delete' => 'Delete rule',
        'settings.save' => 'Save settings', 'settings.reset' => 'Restore defaults',
    ];

    public function __construct(private LocalEventQueue $queue) {}

    public function record(string $action, ?int $actor, int|string|null $target = null, bool $saved = true): void
    {
        try {
            $key = $this->key();
            $cache = Cache::store();
            $time = now()->timestamp;
            $entry = self::entry(compact('time', 'action', 'actor', 'target', 'saved'), $time);
            if ($entry === null) {
                return;
            }
            $cache->lock($key.':lock', 5)->get(function () use ($key, $cache, $entry): void {
                $rows = self::rows($cache, $key);
                array_unshift($rows, $entry);
                $cache->put($key, array_slice($rows, 0, self::LIMIT), self::SECONDS);
            });
        } catch (Throwable) {
            // The change already happened. Cache loss must never prevent account recovery.
        }
    }

    public function read(): ?array
    {
        try {
            return self::rows(Cache::store(), $this->key());
        } catch (Throwable) {
            return null;
        }
    }

    private function key(): string
    {
        return 'correlateops:changes:'.$this->queue->destination();
    }

    private static function rows(Repository $cache, string $key): array
    {
        $rows = ActivitySnapshot::read($cache, [$key])[$key] ?? [];
        $entries = [];
        $now = now()->timestamp;
        foreach (array_slice(is_array($rows) ? $rows : [], 0, self::LIMIT) as $row) {
            if (is_array($row) && ($entry = self::entry($row, $now)) !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    private static function entry(array $row, int $now): ?array
    {
        $time = $row['time'] ?? null;
        $action = $row['action'] ?? null;
        $actor = $row['actor'] ?? null;
        $target = $row['target'] ?? null;
        $saved = $row['saved'] ?? null;
        if (! is_int($time) || $time <= $now - self::SECONDS || $time > $now
            || ! is_string($action) || ! isset(self::ACTIONS[$action]) || ! is_bool($saved)) {
            return null;
        }

        $valid = str_starts_with($action, 'admin.')
            ? $actor === null && is_int($target) && $target > 0
            : is_int($actor) && $actor > 0 && (str_starts_with($action, 'rule.')
                ? is_string($target) && Str::isUuid($target) : $target === null);

        return $valid ? compact('time', 'action', 'actor', 'target', 'saved') : null;
    }
}
