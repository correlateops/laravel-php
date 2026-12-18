<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/** @internal */
final class StoreLocalEvents implements ShouldBeEncrypted, ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 4;

    public int $timeout = 10;

    public bool $afterCommit = false;

    /** @param list<array<string, mixed>> $events */
    public function __construct(private readonly array $events, private readonly string $destination) {}

    public function handle(Repository $config, LocalEventQueue $queue, LocalEventStore $store, DeliveryMetrics $metrics, QueueActivity $activity): void
    {
        // Allow already accepted work to drain after a switch back to synchronous capture.
        if ($config->get('correlateops.enabled') !== true || $store->configurationError() !== null
            || ! hash_equals($this->destination, $queue->destination())) {
            $this->fail(new RuntimeException('Local event storage is disabled or its destination changed.'));

            return;
        }

        if ($store->store($this->events) === DeliveryMetric::Stored) {
            $activity->stored();
            $metrics->record(DeliveryMetric::Stored);

            return;
        }

        $delay = [1 => 5, 2 => 30, 3 => 120][$this->attempts()] ?? null;
        if ($delay !== null) {
            $this->release($delay);
            $metrics->record(DeliveryMetric::RetryScheduled);
            $activity->count(DeliveryMetric::RetryScheduled);

            return;
        }

        $metrics->record(DeliveryMetric::StorageUnavailable);
        $this->fail(new LocalWriteFailure('Local event storage failed after four attempts.'));
    }
}
