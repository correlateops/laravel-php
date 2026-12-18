<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Throwable;
use WeakMap;

/** @internal */
final readonly class SlowJobCapture
{
    /** @var WeakMap<Job, int|float> */
    private WeakMap $starts;

    /** @param Closure(): (int|float) $nanoseconds */
    public function __construct(
        private EventDelivery $delivery,
        private int $threshold,
        private Closure $nanoseconds,
    ) {
        $this->starts = new WeakMap;
    }

    public function started(JobProcessing $event): void
    {
        try {
            if (! $this->delivery->isDeliveryJob($event->connectionName, $event->job)) {
                $this->starts[$event->job] = ($this->nanoseconds)();
            }
        } catch (Throwable) {
            // Skip jobs whose queue cannot be identified safely.
        }
    }

    public function finished(JobProcessed|JobFailed|JobAttempted $event): void
    {
        $job = $event->job;
        $start = $this->starts[$job] ?? null;
        if ($start === null) {
            return;
        }
        unset($this->starts[$job]);

        $this->delivery->capture(function () use ($event, $job, $start): ?array {
            $elapsed = (int) ((($this->nanoseconds)() - $start) / 1_000_000);
            if ($elapsed < $this->threshold) {
                return null;
            }

            $class = PhpSymbol::jobClass($job);
            if ($class === DeliverEvent::class) {
                return null;
            }

            $outcome = match (true) {
                $event instanceof JobFailed, $job->hasFailed() => 'failed',
                $job->isReleased() => 'released',
                $event instanceof JobAttempted && ! $event->successful() => 'failed',
                default => 'succeeded',
            };

            return [
                'event_type' => 'custom.operational_event',
                'attributes' => ['sdk_kind' => 'slow_job', 'job_class' => $class],
                'payload' => ['duration_ms' => $elapsed, 'outcome' => $outcome],
            ];
        });
    }
}
