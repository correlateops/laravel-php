<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal */
enum DeliveryOutcome
{
    case Accepted;
    case AccessDenied;
    case RateLimited;
    case TemporaryRejection;
    case Rejected;
    case NetworkFailure;
    case TransportFailure;
    case InvalidConfiguration;
    case DestinationChanged;

    public static function fromStatus(int $status): self
    {
        return match ($status) {
            202 => self::Accepted,
            401, 403 => self::AccessDenied,
            429 => self::RateLimited,
            408, 500, 502, 503, 504 => self::TemporaryRejection,
            default => self::Rejected,
        };
    }

    public static function fromCurlError(?int $error): self
    {
        return match ($error) {
            CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEOUTED,
            CURLE_PARTIAL_FILE, CURLE_GOT_NOTHING, CURLE_SEND_ERROR, CURLE_RECV_ERROR => self::NetworkFailure,
            default => self::TransportFailure,
        };
    }

    public function retryable(): bool
    {
        return match ($this) {
            self::RateLimited, self::TemporaryRejection, self::NetworkFailure => true,
            default => false,
        };
    }

    public function diagnostic(): ?string
    {
        return match ($this) {
            self::Accepted => null,
            self::AccessDenied => 'Check the Event Source credential and its access.',
            self::RateLimited => 'Rate limit reached. Try again later.',
            self::NetworkFailure, self::TransportFailure => 'Delivery failed. Check connectivity and TLS configuration.',
            self::TemporaryRejection, self::Rejected, self::InvalidConfiguration, self::DestinationChanged => 'Event rejected. Check the endpoint and Event Source configuration.',
        };
    }
}
