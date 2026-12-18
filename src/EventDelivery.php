<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use LengthException;
use Throwable;

/** @internal */
final class EventDelivery
{
    private bool $reporting = false;

    private ?Job $deliveryJob = null;

    private ?array $collectorScope = null;

    private bool $queued = false;

    private bool $paused = false;

    private ?string $revision = null;

    private bool $polling = false;

    public function __construct(
        private readonly Application $app,
        private readonly LocalEventStore $local,
        private readonly EventClient $client,
        private readonly DeliveryQueue $queue,
        private readonly DeliveryMetrics $metrics,
        private readonly VolumeControl $volume,
    ) {}

    public function bindLocalCollectors(bool $queued = false, ?string $revision = null): void
    {
        $this->queued = $queued;
        $this->revision = $revision;
        $this->collectorScope = $this->local->scope();
    }

    public function pauseLocalCapture(): void
    {
        $this->paused = true;
    }

    public function settingsRevision(): ?string
    {
        return $this->collectorScope === $this->local->scope() ? $this->revision : null;
    }

    public function capturePaused(): bool
    {
        return $this->paused;
    }

    public function queuesLocally(): bool
    {
        return $this->queued;
    }

    public function localQueue(?string $connection, ?string $queue): bool
    {
        if ($this->collectorScope === null || $queue !== LocalEventQueue::NAME || $connection === null) {
            return false;
        }
        $config = $this->app['config'];

        return $connection === $config->get('queue.default')
            && ($config->get('queue.connections', [])[$connection]['queue'] ?? null) !== LocalEventQueue::NAME;
    }

    public function polling(?string $connection, ?string $queue): void
    {
        $this->polling = $this->queued && $this->localQueue($connection, $queue);
        if ($this->polling) {
            $this->app->make(QueueActivity::class)->heartbeat();
        }
    }

    public function processing(?string $connection, Job $job): void
    {
        $this->deliveryJob = $this->isDeliveryJob($connection, $job) ? $job : null;
        if ($this->deliveryJob !== null && ! $this->polling && $this->collectorScope !== null) {
            $this->app->make(QueueActivity::class)->heartbeat();
        }
        if ($this->deliveryJob === null) {
            $this->polling = false;
        }
    }

    public function processed(): void
    {
        // Keep suppressing the dedicated worker's restart and cache queries until the next loop.
        $this->deliveryJob = null;
    }

    public function finishDelivery(): void
    {
        $this->polling = false;
        $this->deliveryJob = null;
    }

    public function isDeliveryJob(?string $connection, Job $job): bool
    {
        try {
            if ($job === $this->deliveryJob || $this->queue->reserved($connection, $job->getQueue())) {
                return true;
            }
            if (! $this->localQueue($connection, $job->getQueue())) {
                return false;
            }
            $class = $job->resolveQueuedJobClass();

            return $class === StoreLocalEvents::class || ($this->queued && ! $class);
        } catch (Throwable) {
            return false;
        }
    }

    public function withoutReporting(Closure $operation): mixed
    {
        $previous = $this->reporting;
        $this->reporting = true;
        try {
            return $operation();
        } finally {
            $this->reporting = $previous;
        }
    }

    private function busy(): bool
    {
        return $this->reporting || $this->polling || $this->deliveryJob !== null;
    }

    /**
     * @param  Closure(): (array<string, mixed>|list<array<string, mixed>>|null)  $build
     * @param  (Closure(): array<string, mixed>)|null  $querySource  Optional source for an admitted local slow query.
     */
    public function capture(
        Closure $build,
        bool $custom = false,
        ?LocalEventReceipt $receipt = null,
        ?Closure $querySource = null,
    ): ?DeliveryMetric {
        if ($this->paused || $this->busy()) {
            return null;
        }
        $this->reporting = true;
        try {
            // Workers may temporarily change application or tenant configuration between jobs.
            if ((! $custom || $this->queued) && $this->collectorScope !== null
                && ($this->app['config']->get('correlateops.driver') !== 'local' || $this->collectorScope !== $this->local->scope())) {
                return null;
            }
            // RequestHandled runs after route middleware, including on denied requests.
            if ($this->app['config']->get('correlateops.dashboard_enabled') === true
                && $this->app->bound('request') && $this->app['request']->routeIs('correlateops.dashboard.*')) {
                return null;
            }
            $data = $build();
            if ($data === null) {
                return null;
            }
            $batch = array_is_list($data);
            $count = $batch ? count($data) : 1;
            $driver = $this->app['config']->get('correlateops.driver', 'local');
            $kind = $batch ? 'custom' : ($data['attributes']['sdk_kind'] ?? null);
            if ($kind === null && $driver === 'local') {
                $kind = EventPayload::kind($data['attributes']);
            }
            if (is_string($kind)) {
                $drop = $this->volume->dropReason($kind, $count);
                if ($drop !== null) {
                    $this->metrics->record($drop, $count);

                    return $drop;
                }
            }
            $metric = match ($driver) {
                'local' => $this->queued
                    ? $this->app->make(LocalEventQueue::class)->capture($batch ? $data : [$data], $receipt, $querySource)
                    : $this->local->capture($batch ? $data : [$data], $receipt, $querySource),
                'remote' => $this->remote($data, $batch),
                default => DeliveryMetric::InvalidConfiguration,
            };
            if ($this->queued && $metric->isLoss()) {
                $this->app->make(QueueActivity::class)->count($metric);
            }
            $this->metrics->record($metric);

            return $metric;
        } catch (LengthException) {
            $this->metrics->record(DeliveryMetric::InvalidEvent, $count ?? 1);

            return DeliveryMetric::InvalidEvent;
        } catch (Throwable) {
            $this->metrics->record(DeliveryMetric::InvalidConfiguration);

            return DeliveryMetric::InvalidConfiguration;
        } finally {
            $this->reporting = false;
        }
    }

    /** @param array<string, mixed>|list<array<string, mixed>> $data */
    private function remote(array $data, bool $batch): DeliveryMetric
    {
        $report = $batch ? $this->client->prepareBatch($data) : $this->client->prepare($data);
        if ($this->queue->synchronous()) {
            return DeliveryMetric::forOutcome($this->client->deliver($report));
        }
        try {
            return $this->queue->push($report);
        } catch (Throwable) {
            return DeliveryMetric::EnqueueUnavailable;
        }
    }
}
