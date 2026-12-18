<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\DurationThreshold;
use CorrelateOps\LaravelPhp\EventCatalog;
use Illuminate\Contracts\Config\Repository;

/** @internal */
enum Collector: string
{
    case FailedJobs = 'failed_job';
    case SlowJobs = 'slow_job';
    case Requests = 'slow_request';
    case Failures = 'http_failure';
    case Transfers = 'slow_http';

    public static function forSection(string $section, mixed $view): self
    {
        return match ($section) {
            'jobs' => $view === 'slow' ? self::SlowJobs : self::FailedJobs,
            'slow-requests' => self::Requests,
            'outgoing-http' => $view === 'slow' ? self::Transfers : self::Failures,
        };
    }

    public function title(): string
    {
        $type = EventCatalog::TYPES[$this->value];

        return $type['title'] ?? $type['label'];
    }

    public function setting(): string
    {
        return EventCatalog::TYPES[$this->value]['capture'];
    }

    public function timed(): bool
    {
        return isset(EventCatalog::TYPES[$this->value]['duration']);
    }

    public function threshold(?Repository $capture = null): ?int
    {
        return $this->timed() ? DurationThreshold::forKind($capture ?? config(), $this->value) : null;
    }
}
