<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\AlertManager;
use CorrelateOps\LaravelPhp\HttpMethod;
use CorrelateOps\LaravelPhp\LocalEventStore;
use CorrelateOps\LaravelPhp\SlowQueryCapture;

/** @internal Read-only starting point for the regular monitor editor. */
final readonly class ReportRule
{
    public function __construct(
        private LocalEventStore $store,
        private CollectorData $collectors,
        private AlertManager $manager,
    ) {}

    /** A filter discarded by the report reader must not turn into a wider rule. */
    public static function lostScope(string $section, array $query, array $location): bool
    {
        $keys = match ($section) {
            'slow-requests' => ['hours', 'method', 'group'],
            'slow-queries' => ['hours', 'driver', 'source'],
            'outgoing-http' => ['hours', 'view', 'method', 'group'],
            'jobs' => ['hours', 'view', 'group'],
            'alert-rules' => isset($location['rule']) || isset($location['example']) ? [] : ['report'],
            default => [],
        };
        foreach ($keys as $key) {
            if (array_key_exists($key, $query) && ! isset($location[$key])) {
                return true;
            }
        }

        return false;
    }

    public static function fromReport(string $section, array $query, array $location, array $rows): ?array
    {
        if (! $rows || self::lostScope($section, $query, $location)) {
            return null;
        }
        $period = ['hours' => $location['hours'] ?? '24'];
        if ($section === 'slow-queries') {
            return $period + ['driver' => $location['driver'] ?? 'all'];
        }
        if (! in_array($section, ['slow-requests', 'outgoing-http', 'jobs'], true)) {
            return null;
        }
        $kind = Collector::forSection($section, $location['view'] ?? null)->value;
        if (isset($location['group'])) {
            $row = $rows[0];
            if (! EventInvestigation::validEvent($row['id'] ?? null) || self::groupConditions($kind, $row) === null) {
                return null;
            }

            return $period + [($kind === 'slow_request' ? 'request' : $kind) => $row['id']];
        }

        return $period + [($kind === 'slow_request' ? 'method' : $kind) => $location['method'] ?? 'all'];
    }

    /** Only the dimensions shared by every member of this group. */
    private static function groupConditions(string $kind, array $row): ?array
    {
        return match ($kind) {
            'slow_request' => isset($row['route']) ? ['method' => $row['method'], 'route' => $row['route']] : null,
            'http_failure', 'slow_http' => isset($row['status']) ? ['method' => $row['method'], 'status' => $row['status']] : null,
            'failed_job', 'slow_job' => isset($row['job_class']) ? ['job_class' => $row['job_class']] : null,
            default => null,
        };
    }

    public static function selection(mixed $value): ?array
    {
        return self::parse($value) ? $value : null;
    }

    /**
     * Only an explicit "all" may produce an unfiltered monitor.
     *
     * @return array{string, string, string}|null Monitor, target and preview period.
     */
    private static function parse(mixed $value): ?array
    {
        if (! is_array($value) || count($value) !== 2 || ! in_array($value['hours'] ?? null, ['1', '24', '168'], true)) {
            return null;
        }

        $hours = $value['hours'];
        unset($value['hours']);
        $key = array_key_first($value);
        $target = $value[$key];
        $event = EventInvestigation::validEvent($target);
        $method = in_array($target, [...HttpMethod::ALL, 'OTHER', 'all'], true);
        $kind = match ($key) {
            'driver' => in_array($target, [...SlowQueryCapture::DRIVERS, 'all'], true) ? 'slow_query' : null,
            'request' => $event ? 'slow_request' : null,
            'method' => $method ? 'slow_request' : null,
            'http_failure', 'slow_http' => $event || $method ? $key : null,
            'failed_job', 'slow_job' => $event || $target === 'all' ? $key : null,
            default => null,
        };

        return $kind === null ? null : [$kind, $target, $hours];
    }

    public function preview(mixed $selection): ?array
    {
        $report = self::parse($selection);
        if (! $report) {
            return null;
        }

        [$kind, $target, $hours] = $report;
        $input = ['monitor' => $kind, 'threshold' => 1, 'minutes' => 10, 'hours' => $hours];
        if (EventInvestigation::validEvent($target)) {
            $conditions = $this->group($kind, $target, (int) $hours);
            if ($conditions === null) {
                return null;
            }
            $input += $conditions;
        } elseif ($target !== 'all') {
            $input[$kind === 'slow_query' ? 'driver' : 'method'] = $target;
        }

        return $this->manager->preview($input);
    }

    private function group(string $kind, string $id, int $hours): ?array
    {
        [$service, $environment] = $this->store->scope();
        $event = $this->collectors->window($this->store->events(), $service, $environment, $kind, $hours)
            ->where('event_id', $id)->first(['occurred_at', 'attributes', 'payload']);
        if (! $event || ! DashboardTime::validStoredTime($event->occurred_at)) {
            return null;
        }

        $row = $this->collectors->describe($kind, json_decode($event->attributes, true, 8), json_decode($event->payload, true, 8));

        return $row ? self::groupConditions($kind, $row) : null;
    }
}
