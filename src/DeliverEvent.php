<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/** @internal */
final class DeliverEvent implements ShouldBeEncrypted, ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = DeliveryResult::MAX_ATTEMPTS;

    public int $maxExceptions = 1;

    public int $timeout = 5;

    public function __construct(
        private readonly PreparedEvent|PreparedBatch $report,
        private readonly int $expiresAt,
        private readonly int $version = 1,
    ) {}

    public function handle(EventClient $client, Repository $config, DeliveryQueue $queue, DeliveryMetrics $metrics): ?DeliveryOutcome
    {
        if ($config->get('correlateops.enabled') !== true || $queue->synchronous()
            || $config->get('correlateops.driver', 'local') !== 'remote') {
            return null;
        }
        $attempt = $this->attempts();
        if ($attempt < 1 || $attempt > $this->tries) {
            $metrics->record(DeliveryMetric::Exhausted);

            return null;
        }
        if ($this->currentTime() >= $this->expiresAt) {
            $metrics->record(DeliveryMetric::Expired);

            return null;
        }
        if ($queue->configurationError() !== null) {
            $metrics->record(DeliveryMetric::InvalidConfiguration);

            return null;
        }
        if ($this->version !== 1 || ! $this->report->isValid()) {
            $metrics->record(DeliveryMetric::Rejected);

            return null;
        }

        $result = $client->attempt($this->report);
        if (! $result->outcome->retryable()) {
            $metrics->record(DeliveryMetric::forOutcome($result->outcome));
        } elseif ($attempt >= $this->tries) {
            $metrics->record(DeliveryMetric::Exhausted);
        } else {
            $delay = $result->retryDelay($attempt, $this->currentTime(), $this->expiresAt, random_int(...));
            if ($delay === null) {
                $metrics->record(DeliveryMetric::Expired);
            } else {
                $this->release($delay);
                $metrics->record(DeliveryMetric::RetryScheduled);
            }
        }

        return $result->outcome;
    }
}
