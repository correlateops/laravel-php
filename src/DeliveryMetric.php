<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal */
enum DeliveryMetric: string
{
    case Queued = 'queued';
    case Stored = 'stored';
    case StorageUnavailable = 'storage_unavailable';
    case Accepted = 'accepted';
    case SampledOut = 'sampled_out';
    case RateLimited = 'rate_limited';
    case LimitUnavailable = 'limit_unavailable';
    case RetryScheduled = 'retry_scheduled';
    case Expired = 'expired';
    case Exhausted = 'exhausted';
    case DestinationChanged = 'destination_changed';
    case Rejected = 'rejected';
    case InvalidConfiguration = 'invalid_configuration';
    case InvalidEvent = 'invalid_event';
    case EnqueueUnavailable = 'enqueue_unavailable';
    case WorkerFailure = 'worker_failure';
    case TransportFailure = 'transport_failure';

    public static function forOutcome(DeliveryOutcome $outcome): self
    {
        return match ($outcome) {
            DeliveryOutcome::Accepted => self::Accepted,
            DeliveryOutcome::DestinationChanged => self::DestinationChanged,
            DeliveryOutcome::InvalidConfiguration => self::InvalidConfiguration,
            DeliveryOutcome::NetworkFailure, DeliveryOutcome::TransportFailure => self::TransportFailure,
            default => self::Rejected,
        };
    }

    public function isLoss(): bool
    {
        return ! in_array($this, [self::Stored, self::Queued, self::Accepted, self::RetryScheduled, self::SampledOut, self::RateLimited], true);
    }
}
