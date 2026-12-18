<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\ConfigurationUrlParser;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class LocalEventQueue
{
    public const NAME = 'correlateops';

    public const MAX_JOBS = 10000;

    public function __construct(
        private Application $app,
        private LocalEventStore $store,
        private DeliveryQueue $delivery,
    ) {}

    public function destination(): string
    {
        $scope = $this->store->scope();

        return hash('sha256', json_encode([$scope, $this->databaseTargets($scope[2])], JSON_THROW_ON_ERROR));
    }

    /** A configuration reference for comparing producers and workers, never a credential or a job identifier. */
    public function queueId(): string
    {
        $config = $this->app['config'];
        $name = $config->get('queue.default');
        $settings = $config->get('queue.connections', [])[$name] ?? [];
        $driver = $settings['driver'] ?? null;
        if ($driver === 'database') {
            $targets = [$this->databaseTargets($settings['connection'] ?? $config->get('database.default')), $settings['table'] ?? 'jobs'];
        } elseif ($driver === 'redis') {
            $redis = $config->get('database.redis', []);
            $server = (new ConfigurationUrlParser)->parseConfiguration($redis[$settings['connection'] ?? 'default'] ?? []);
            $targets = [
                $server['host'] ?? null, $server['port'] ?? null, $server['path'] ?? null, $server['database'] ?? null,
                $server['options']['prefix'] ?? $server['prefix'] ?? $redis['options']['prefix'] ?? null,
            ];
        } else {
            throw new RuntimeException('Unsupported queue.');
        }

        return hash('sha256', json_encode([$driver, $targets, self::NAME], JSON_THROW_ON_ERROR));
    }

    private function databaseTargets(string $alias): array
    {
        $settings = $this->app['config']->get('database.connections', [])[$alias] ?? [];
        $connection = (new ConfigurationUrlParser)->parseConfiguration($settings);
        $fields = array_flip(['driver', 'database', 'host', 'port', 'unix_socket', 'prefix', 'schema', 'search_path']);
        $write = $connection['write'] ?? [];
        $targets = [];
        foreach (array_is_list($write) && $write ? $write : [$write] as $override) {
            $target = array_intersect_key($override + $connection, $fields);
            ksort($target);
            $targets[] = $target;
        }

        return $targets;
    }

    public function configurationError(): ?string
    {
        $config = $this->app['config'];
        $name = $config->get('queue.default');
        $settings = is_string($name) ? ($config->get('queue.connections', [])[$name] ?? []) : [];
        if (! in_array($settings['driver'] ?? null, ['database', 'redis'], true)) {
            return 'Set Laravel’s default queue connection (QUEUE_CONNECTION) to database or Redis.';
        }
        if (($settings['queue'] ?? null) === self::NAME) {
            return 'Reserve the correlateops queue for event storage. Choose a different default queue name for the application.';
        }
        if (! is_int($settings['retry_after'] ?? null) || $settings['retry_after'] < 30) {
            return 'Set retry_after on the default queue connection to at least 30 seconds.';
        }
        if ($settings['driver'] === 'redis' && isset($settings['block_for'])
            && (! is_int($settings['block_for']) || $settings['block_for'] < 1 || $settings['block_for'] > 60)) {
            return 'Set Redis block_for to null or 1–60 seconds so workers can report activity.';
        }

        return $this->delivery->encryptionError();
    }

    private function connection(): DatabaseQueue|RedisQueue
    {
        $queue = $this->app['queue']->connection();
        if (! $queue instanceof DatabaseQueue && ! $queue instanceof RedisQueue) {
            throw new RuntimeException('Unsupported queue connection.');
        }
        $reserved = $queue instanceof RedisQueue ? 'queues:'.self::NAME : self::NAME;
        if ($queue->getQueue(self::NAME) !== $reserved || $queue->getQueue(null) === $reserved) {
            throw new RuntimeException('The reserved queue is redirected.');
        }

        if ($queue instanceof RedisQueue) {
            MonitoringConnections::checkRedis($queue->getConnection()->client());

            return $queue;
        }

        $writer = $this->app->make(MonitoringConnections::class)->writer($queue->getDatabase());
        $settings = $this->app['config']->get('queue.connections')[$queue->getConnectionName()];
        $producer = new DatabaseQueue($writer, $settings['table'], $settings['queue'] ?? 'default', $settings['retry_after']);
        $producer->setContainer($this->app);
        $producer->setConnectionName($queue->getConnectionName());

        return $producer;
    }

    private function size(DatabaseQueue|RedisQueue $queue): int
    {
        $size = $queue->size(self::NAME);
        if (! is_int($size) || $size < 0) {
            throw new RuntimeException('Queue size is unavailable.');
        }

        return $size;
    }

    /** @return array{pending: ?int, error: ?string} */
    public function check(): array
    {
        try {
            if ($error = $this->configurationError()) {
                return ['pending' => null, 'error' => $error];
            }

            return ['pending' => $this->size($this->connection()), 'error' => null];
        } catch (Throwable) {
            return ['pending' => null, 'error' => 'Cannot read the default queue. Check the jobs table, Redis connection and queue forwarding.'];
        }
    }

    /** @param list<array<string, mixed>> $events */
    public function capture(array $events, ?LocalEventReceipt $receipt = null, ?Closure $querySource = null): DeliveryMetric
    {
        if ($this->store->configurationError() !== null || $this->configurationError() !== null) {
            return DeliveryMetric::InvalidConfiguration;
        }
        $prepared = $this->store->prepare($events);
        try {
            $queue = $this->connection();
            // The limit is advisory under concurrent producers. A stopped worker must not fill the host's queue.
            if ($this->size($queue) >= self::MAX_JOBS) {
                return DeliveryMetric::EnqueueUnavailable;
            }
            $destination = $this->destination();
            if ($querySource !== null) {
                SlowQuerySource::attach($prepared[0], $querySource);
            }
            $this->delivery->dispatch($queue, new StoreLocalEvents($prepared, $destination), self::NAME);
            $receipt?->accepted($prepared);

            return DeliveryMetric::Queued;
        } catch (Throwable) {
            return DeliveryMetric::EnqueueUnavailable;
        }
    }
}
