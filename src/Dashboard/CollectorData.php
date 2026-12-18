<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\EventPayload;
use CorrelateOps\LaravelPhp\HttpMethod;
use CorrelateOps\LaravelPhp\PhpSymbol;
use CorrelateOps\LaravelPhp\RouteTemplate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;

/** @internal */
final class CollectorData
{
    private const LIMIT = 1000;

    private const PAGE_SIZE = 20;

    /** @return array{view?: string, method?: string, sort?: string, group?: string} */
    public static function filters(array $input, string $section = 'slow-requests'): array
    {
        $collector = Collector::forSection($section, $input['view'] ?? null);
        $filters = $section !== 'slow-requests' && $collector->timed() ? ['view' => 'slow'] : [];
        $method = $input['method'] ?? null;
        if ($section !== 'jobs' && is_string($method) && $method === HttpMethod::safe($method)) {
            $filters['method'] = $method;
        }
        if ($collector->timed() && ($input['sort'] ?? null) === 'slowest') {
            $filters['sort'] = 'slowest';
        }
        $group = $input['group'] ?? null;
        if (is_string($group) && preg_match('/\A[a-f0-9]{64}\z/', $group)) {
            $filters['group'] = $group;
        }

        return $filters;
    }

    public static function groupKey(string $kind, string $label): string
    {
        return hash('sha256', $kind."\0".$label);
    }

    /**
     * Prepare a report from the validated screen filters, including the group return page.
     *
     * @return array<string, mixed>
     */
    public function report(
        Builder $events, string $service, string $environment, string $section,
        int $hours, int $page, array $filters, Repository $capture,
    ): array {
        $collector = Collector::forSection($section, $filters['view'] ?? null);

        return $this->read($events, $service, $environment, $collector->value, $hours, $page, $filters) + [
            'queryFilters' => $filters,
            'collector' => $collector,
            'threshold' => $collector->threshold($capture),
        ];
    }

    /** A group reference must resolve within the same scope as its report. */
    public function window(Builder $events, string $service, string $environment, string $kind, int $hours): Builder
    {
        $end = time() + 1;

        return (clone $events)->where('service', $service)->where('environment', $environment)
            ->where('kind', $kind)->where('schema_version', '1')
            ->where('event_type', $kind === 'failed_job' ? 'application.error' : 'custom.operational_event')
            ->where('occurred_at', '>=', gmdate('Y-m-d H:i:s', $end - $hours * 3600))
            ->where('occurred_at', '<', gmdate('Y-m-d H:i:s', $end));
    }

    /** @return array<string, mixed> */
    public function read(Builder $events, string $service, string $environment, string $kind, int $hours, int $page, array $filters): array
    {
        $sample = $this->window($events, $service, $environment, $kind, $hours)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::LIMIT + 1)
            ->get(['event_id', 'occurred_at', 'release', 'attributes', 'payload']);
        $limited = $sample->count() > self::LIMIT;
        if ($limited) {
            $sample->pop();
        }

        $methods = $groups = $rows = $durations = [];
        $skipped = 0;
        $detail = isset($filters['group']);
        $groupLabel = null;
        foreach ($sample as $event) {
            $row = $this->describe($kind, json_decode($event->attributes, true, 8), json_decode($event->payload, true, 8));
            if ($row === null || ! DashboardTime::validStoredTime($event->occurred_at)
                || ! preg_match('/\A[a-f0-9]{32}\z/', $event->event_id)) {
                $skipped++;

                continue;
            }

            if (isset($row['method'])) {
                $method = $row['method'];
                $methods[$method] = ($methods[$method] ?? 0) + 1;
                if (isset($filters['method']) && $filters['method'] !== $method) {
                    continue;
                }
            }
            $key = self::groupKey($kind, $row['label']);
            if ($detail && $filters['group'] !== $key) {
                continue;
            }

            $durations[] = $row['duration'];
            if ($detail) {
                $groupLabel = $row['label'];
                $rows[] = $row + [
                    'id' => $event->event_id, 'when' => $event->occurred_at,
                    'release' => EventPayload::validIdentifier($event->release) ? $event->release : null,
                ];
            } else {
                $groups[$key] ??= ['label' => $row['label'], 'when' => $event->occurred_at, 'key' => $key];
                $groups[$key]['durations'][] = $row['duration'];
            }
        }
        ksort($methods);
        foreach ($groups as $group) {
            $stats = $this->statistics($group['durations']);
            unset($group['durations']);
            $rows[] = $group + $stats;
        }

        $sort = ($filters['sort'] ?? null) === 'slowest' ? ($detail ? 'duration' : 'longest') : ($detail ? null : 'count');
        if ($sort !== null) {
            usort($rows, static fn (array $a, array $b): int => $b[$sort] <=> $a[$sort]);
        }
        $pages = max(1, (int) ceil(count($rows) / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $rows = array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $total = count($durations);

        return compact('total', 'limited', 'skipped', 'detail', 'groupLabel', 'methods', 'rows', 'pages', 'page')
            + $this->statistics($durations);
    }

    public function describe(string $kind, mixed $attributes, mixed $payload): ?array
    {
        return match ($kind) {
            'slow_job', 'failed_job' => $this->job($kind, $attributes, $payload),
            'slow_request', 'slow_http', 'http_failure' => $this->request($kind, $attributes, $payload),
            default => null,
        };
    }

    private function job(string $kind, mixed $attributes, mixed $payload): ?array
    {
        $class = $attributes['job_class'] ?? null;
        if (! is_string($class) || PhpSymbol::safe($class) === null) {
            return null;
        }
        $job = ['label' => $class, 'job_class' => $class === 'unknown' ? null : $class];
        if ($kind === 'failed_job') {
            $exception = $payload['exception_class'] ?? null;
            if (! is_string($exception) || PhpSymbol::safe($exception) === null) {
                return null;
            }

            return $job + ['duration' => null, 'result' => $exception];
        }

        $duration = $payload['duration_ms'] ?? null;
        $outcome = $payload['outcome'] ?? null;
        if (! is_int($duration) || $duration <= 0 || ! in_array($outcome, ['failed', 'released', 'succeeded'], true)) {
            return null;
        }

        return $job + ['duration' => $duration, 'result' => $outcome];
    }

    private function request(string $kind, mixed $attributes, mixed $payload): ?array
    {
        $duration = $payload['duration_ms'] ?? null;
        $status = $payload['status_code'] ?? null;
        $method = $payload['method'] ?? null;
        if (! is_string($method)) {
            return null;
        }
        $method = HttpMethod::safe($method);
        if ($kind === 'http_failure') {
            if ($status === null && ($payload['failure'] ?? null) === 'connection') {
                $status = 'connection';
            } elseif (! is_int($status) || $status < 400 || $status > 599) {
                return null;
            }
            $duration = null;
        } elseif (! is_int($duration) || $duration <= 0 || ! is_int($status) || $status < 100 || $status > 599) {
            return null;
        }
        if ($kind !== 'slow_request') {
            $result = $status === 'connection' ? 'Connection failure' : (string) $status;
            $exact = is_array($attributes) && $method === $payload['method']
                && ($status === 'connection' || ! isset($payload['failure']));

            return [
                'label' => $method.' '.$result, 'method' => $method, 'duration' => $duration, 'result' => $result,
                'status' => $exact ? (string) $status : null,
            ];
        }
        $route = $attributes['route'] ?? null;
        $template = is_string($route) ? RouteTemplate::safe($route) : null;

        return [
            'label' => $method.' '.($template ?? 'Unknown route'), 'method' => $method,
            // A monitor compares stored values exactly and strips leading slashes except at the root.
            'route' => $method === $payload['method'] && ($template === '/' || ! str_starts_with($template ?? '', '/')) ? $template : null,
            'duration' => $duration, 'result' => (string) $status,
        ];
    }

    private function statistics(array $durations): array
    {
        $records = count($durations);
        $durations = array_filter($durations, 'is_int');
        sort($durations, SORT_NUMERIC);
        $count = count($durations);

        return [
            'count' => $records,
            'average' => $count ? array_sum($durations) / $count : null,
            'p95' => $count ? $durations[(int) ceil($count * 0.95) - 1] : null,
            'longest' => $count ? $durations[$count - 1] : null,
        ];
    }
}
