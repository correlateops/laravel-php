<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\DatabaseQueue;
use Throwable;

/** @internal */
final readonly class DeliveryQueue
{
    public function __construct(private Application $app) {}

    public function synchronous(): bool
    {
        return $this->app['config']->get('correlateops.delivery', 'sync') === 'sync';
    }

    public function reserved(?string $connection, ?string $queue): bool
    {
        $config = $this->app['config'];

        return $connection !== null && $connection === $config->get('correlateops.queue_connection')
            && $queue === $config->get('correlateops.queue', 'correlateops');
    }

    public function databaseConnection(): ?string
    {
        $config = $this->app['config'];
        $name = $config->get('correlateops.queue_connection');
        $settings = is_string($name) ? ($config->get('queue.connections', [])[$name] ?? []) : [];
        $database = $settings['connection'] ?? null;

        return ($settings['driver'] ?? null) === 'database' && is_string($database) && $database !== '' ? $database : null;
    }

    public function configurationError(): ?string
    {
        if ($this->synchronous()) {
            return null;
        }
        $config = $this->app['config'];
        if ($config->get('correlateops.delivery') !== 'queue') {
            return 'Set CORRELATEOPS_DELIVERY to sync or queue.';
        }
        $name = $config->get('correlateops.queue_connection');
        $queue = $config->get('correlateops.queue');
        if (! is_string($queue) || ! preg_match('/\A[\w-]+\z/', $queue)) {
            return 'Set CORRELATEOPS_QUEUE to a single reserved queue name.';
        }
        $settings = is_string($name) ? ($config->get('queue.connections', [])[$name] ?? []) : [];
        $database = $this->databaseConnection();
        if (! is_string($name) || ! preg_match('/\A[\w-]+\z/', $name) || $name === $config->get('queue.default')
            || ($settings['after_commit'] ?? false) !== false
            || ! is_int($settings['retry_after'] ?? null) || $settings['retry_after'] < 30
            || $database === null || $database === $config->get('database.default')
            || ! isset($config->get('database.connections', [])[$database])) {
            return 'Set CORRELATEOPS_QUEUE_CONNECTION to a dedicated database queue with a separate database connection, after_commit false and retry_after of at least 30 seconds.';
        }

        return $this->encryptionError();
    }

    public function encryptionError(): ?string
    {
        try {
            if ($this->app->bound(Encrypter::class)) {
                $this->app->make(Encrypter::class);

                return null;
            }
        } catch (Throwable) {
            // Keep key material and framework diagnostics out of console output.
        }

        return 'Configure Laravel encryption before enabling queued delivery.';
    }

    public function push(PreparedEvent|PreparedBatch $report): DeliveryMetric
    {
        if ($this->synchronous() || $this->configurationError() !== null) {
            return DeliveryMetric::InvalidConfiguration;
        }

        $config = $this->app['config'];
        $queue = $this->app['queue']->connection($config->get('correlateops.queue_connection'));
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase()->transactionLevel() !== 0) {
            return DeliveryMetric::EnqueueUnavailable;
        }

        $this->dispatch($queue, new DeliverEvent($report, time() + 600), $config->get('correlateops.queue'));

        return DeliveryMetric::Queued;
    }

    public function dispatch(Queue $queue, DeliverEvent|StoreLocalEvents $job, string $name): void
    {
        $context = $this->app->make(Repository::class);
        $context->scope(static function () use ($context, $queue, $job, $name): void {
            $context->flush();
            $queue->push($job, '', $name);
        });
    }
}
