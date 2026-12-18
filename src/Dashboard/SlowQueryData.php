<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\EventPayload;
use CorrelateOps\LaravelPhp\SlowQueryCapture;
use CorrelateOps\LaravelPhp\SlowQuerySource;
use Illuminate\Database\Query\Builder;

/** @internal */
final class SlowQueryData
{
    private const LIMIT = 1000;

    private const PAGE_SIZE = 20;

    /** @return array{driver?: string, sort?: string, source?: string} */
    public static function filters(mixed $driver, mixed $sort, mixed $source = null): array
    {
        $filters = [];
        if (in_array($driver, SlowQueryCapture::DRIVERS, true)) {
            $filters['driver'] = $driver;
        }
        if ($sort === 'slowest') {
            $filters['sort'] = $sort;
        }
        if (SlowQuerySource::validId($source)) {
            $filters['source'] = $source;
        }

        return $filters;
    }

    /** @return array{driver:string, duration:float, source:?array}|null */
    public static function describe(object $event): ?array
    {
        $payload = json_decode($event->payload, true, 8);
        $duration = $payload['duration_ms'] ?? null;
        $driver = $payload['driver'] ?? null;
        if ((! is_int($duration) && ! is_float($duration)) || ! is_finite($duration)
            || $duration <= 0 || $duration > PHP_INT_MAX || ! is_string($driver)
            || ! EventInvestigation::validEvent($event->event_id)) {
            return null;
        }

        return [
            'driver' => in_array($driver, SlowQueryCapture::DRIVERS, true) ? $driver : 'other',
            'duration' => (float) $duration,
            'source' => SlowQuerySource::read($payload),
        ];
    }

    /** @return array<string, mixed> */
    public function read(Builder $events, string $service, string $environment, int $hours, int $page, array $filters): array
    {
        $end = time() + 1;
        $start = $end - $hours * 3600;
        $sample = (clone $events)->where('service', $service)->where('environment', $environment)
            ->where('kind', 'slow_query')->where('event_type', 'custom.operational_event')->where('schema_version', '1')
            ->where('occurred_at', '>=', gmdate('Y-m-d H:i:s', $start))
            ->where('occurred_at', '<', gmdate('Y-m-d H:i:s', $end))
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::LIMIT + 1)
            ->get(['event_id', 'occurred_at', 'release', 'payload']);
        $limited = $sample->count() > self::LIMIT;
        if ($limited) {
            $sample->pop();
        }
        $sampleSize = $sample->count();
        $sample = $sample->filter(static fn (object $event): bool => DashboardTime::validStoredTime($event->occurred_at));
        if ($limited && $sample->isNotEmpty()) {
            $start = strtotime($sample->last()->occurred_at.' UTC');
        }

        $buckets = array_fill(0, 24, 0);
        $drivers = $rows = $sources = [];
        $firstId = $ambiguous = [];
        $activeSource = null;
        $skipped = $sampleSize - $sample->count();
        foreach ($sample as $event) {
            $row = self::describe($event);
            if (! $row) {
                $skipped++;

                continue;
            }

            $source = $row['source'];
            if ($source) {
                // Keep duplicate basenames distinguishable even after filtering to one location.
                $firstId[$source['label']] ??= $source['id'];
                if ($firstId[$source['label']] !== $source['id']) {
                    $ambiguous[$source['label']] = true;
                }
            }
            if (isset($filters['source'])) {
                if (($source['id'] ?? null) !== $filters['source']) {
                    continue;
                }
                $activeSource ??= $source['label'];
            }
            $driver = $row['driver'];
            $drivers[$driver] = ($drivers[$driver] ?? 0) + 1;
            if (isset($filters['driver']) && $driver !== $filters['driver']) {
                continue;
            }
            if ($source && ! isset($filters['source'])) {
                $key = $source['id'];
                $sources[$key] ??= ['label' => $source['label'], 'count' => 0, 'duration' => 0.0];
                $sources[$key]['count']++;
                $sources[$key]['duration'] += $row['duration'];
            }
            $when = strtotime($event->occurred_at.' UTC');
            $bucket = intdiv(($when - $start) * count($buckets), $end - $start);
            $buckets[$bucket]++;
            $rows[] = $row + [
                'id' => $event->event_id, 'when' => $event->occurred_at,
                'release' => EventPayload::validIdentifier($event->release) ? $event->release : null,
            ];
        }
        arsort($drivers);
        $frequent = array_filter($sources, static fn (array $source): bool => $source['count'] > 1);
        uasort($frequent, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: $b['duration'] <=> $a['duration']);
        $frequent = array_slice($frequent, 0, 5, true);
        $total = count($rows);
        $durations = array_column($rows, 'duration');
        sort($durations, SORT_NUMERIC);
        $average = $total ? array_sum($durations) / $total : null;
        $p95 = $total ? $durations[(int) ceil($total * 0.95) - 1] : null;
        $longest = $total ? $durations[$total - 1] : null;
        if (($filters['sort'] ?? null) === 'slowest') {
            usort($rows, static fn (array $a, array $b): int => $b['duration'] <=> $a['duration']);
        }
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($pages, max(1, $page));
        $rows = array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

        return compact('start', 'end', 'limited', 'skipped', 'buckets', 'drivers', 'total', 'average', 'p95', 'longest',
            'rows', 'pages', 'page', 'frequent', 'activeSource', 'ambiguous');
    }
}
