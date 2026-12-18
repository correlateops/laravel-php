<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use CorrelateOps\LaravelPhp\Installation\ActivitySnapshot;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** @internal Best-effort worker activity. No job IDs, payloads or exception messages. */
final class QueueActivity
{
    private int $lastBeat = 0;

    private int $lastStore = 0;

    public function __construct(
        private readonly LocalEventQueue $queue,
        private readonly Repository $config,
        private readonly EventDelivery $delivery,
    ) {}

    private function cache(): CacheRepository
    {
        $cache = Cache::store();
        $store = $cache->getStore();
        if ($store instanceof ArrayStore || $store instanceof NullStore) {
            throw new RuntimeException('Worker activity needs persistent cache storage.');
        }
        if ($store instanceof RedisStore) {
            MonitoringConnections::checkRedis($store->connection()->client());
        }
        if ($store instanceof DatabaseStore) {
            $isolated = clone $store;
            $isolated->setConnection(app(MonitoringConnections::class)->writer($store->getConnection()));

            return new \Illuminate\Cache\Repository($isolated);
        }

        return $cache;
    }

    public function heartbeat(): void
    {
        try {
            $time = now()->timestamp;
            if ($time - $this->lastBeat >= 30) {
                $this->lastBeat = $time;
                $cache = $this->cache();
                $prefix = $this->prefix();
                // Polling and storage are independent observations. A busy queue can have stale writes.
                $cache->put($prefix.'heartbeat', $time, 7 * 86400);
                $cache->put($prefix.'settings', ['time' => $time, 'revision' => $this->delivery->settingsRevision()], 180);
            }
        } catch (Throwable) {
            // A cache outage must never interrupt the queue worker.
        }
    }

    public function stored(): void
    {
        try {
            $time = now()->timestamp;
            if ($time - $this->lastStore >= 30) {
                $this->lastStore = $time;
                $this->cache()->put($this->prefix().'stored', $time, 7 * 86400);
            }
        } catch (Throwable) {
            // Confirmed storage must never be retried because of a cache failure.
        }
    }

    public function count(DeliveryMetric $metric): void
    {
        try {
            $counter = match ($metric) {
                DeliveryMetric::RetryScheduled => 'retries',
                DeliveryMetric::WorkerFailure => 'failed',
                default => 'rejected',
            };
            $cache = $this->cache();
            $key = $this->prefix().now()->toDateString().':'.$counter;
            $cache->add($key, 0, 2 * 86400);
            $cache->increment($key);
        } catch (Throwable) {
            // Cache failures do not change the result of dispatch or a reservation.
        }
    }

    public function read(bool $inspect = false): array
    {
        $check = $this->queue->check();
        // An unreadable policy pauses new capture without blocking already accepted work.
        $check['workerEnabled'] = $this->config->get('correlateops.enabled') === true;
        $check['producer'] = $this->delivery->capturePaused() || ! $check['workerEnabled']
            ? 'paused' : ($this->delivery->queuesLocally() ? 'queue' : 'sync');
        $check['destination'] = $check['queueId'] = null;
        try {
            $destination = $this->queue->destination();
            $check['destination'] = substr($destination, 0, 12);
            $queueId = $this->queue->queueId();
            $check['queueId'] = substr($queueId, 0, 12);
            $prefix = $this->prefix($destination, $queueId);
            $today = $prefix.now()->toDateString().':';
            $keys = [$prefix.'heartbeat', $today.'failed', $today.'retries', $today.'rejected', $prefix.'settings', $prefix.'stored'];
            $cache = $this->cache();
            $values = $inspect ? ActivitySnapshot::read($cache, $keys) : $cache->many($keys);
            $last = self::observedTime($values[$keys[0]] ?? null);
            $stored = self::observedTime($values[$keys[5]] ?? null);
            $worker = match (true) {
                $last === null => 'unknown',
                now()->timestamp - $last >= 180 => 'stale',
                default => 'recent',
            };

            $settings = $values[$keys[4]] ?? null;
            $revision = $worker === 'recent' && ($settings['time'] ?? null) === $last
                ? MonitoringSettings::observedRevision($settings['revision'] ?? null) : null;

            return $check + compact('last', 'worker', 'revision', 'stored') + [
                'failed' => (int) ($values[$keys[1]] ?? 0),
                'retries' => (int) ($values[$keys[2]] ?? 0),
                'rejected' => (int) ($values[$keys[3]] ?? 0),
            ];
        } catch (Throwable) {
            return $check + ['worker' => 'unavailable', 'last' => null, 'stored' => null, 'revision' => null, 'failed' => null, 'retries' => null, 'rejected' => null];
        }
    }

    private static function observedTime(mixed $value): ?int
    {
        $now = now()->timestamp;

        return is_numeric($value) && $value <= $now && $value > $now - 7 * 86400 ? (int) $value : null;
    }

    private function prefix(?string $destination = null, ?string $queueId = null): string
    {
        return 'correlateops:queue:'.hash('sha256', ($destination ?? $this->queue->destination()).($queueId ?? $this->queue->queueId())).':';
    }
}
