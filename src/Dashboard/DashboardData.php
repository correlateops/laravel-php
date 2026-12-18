<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\EventCatalog;
use Illuminate\Database\Query\Builder;

/** @internal */
final class DashboardData
{
    private const LIMIT = 1000;

    public const KINDS = EventCatalog::LABELS;

    /** @return array<string, mixed> */
    public function read(
        Builder $table, string $service, string $environment, int $hours, string $section, int $page,
        ?string $fingerprint = null, ?string $kind = null,
    ): array {
        $end = time() + 1;
        $start = $end - $hours * 3600;
        $scope = (clone $table)->where('service', $service)->where('environment', $environment);
        if ($section === 'events' && isset(self::KINDS[$kind])) {
            $scope->where('kind', $kind);
        }
        if ($section === 'exceptions' || $fingerprint !== null) {
            $scope->where('kind', 'exception');
        }
        if ($fingerprint !== null) {
            $scope->where('fingerprint', $fingerprint);
        }
        $events = (clone $scope)->where('occurred_at', '>=', gmdate('Y-m-d H:i:s', $start))
            ->where('occurred_at', '<', gmdate('Y-m-d H:i:s', $end))
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::LIMIT + 1)
            ->get(['id', 'event_id', 'kind', 'occurred_at', 'release', 'fingerprint']);
        $limited = $events->count() > self::LIMIT;
        if ($limited) {
            $events->pop();
        }
        $events = $events->filter(static fn (object $event): bool => DashboardTime::validStoredTime($event->occurred_at));
        if ($limited && $events->isNotEmpty()) {
            $start = strtotime($events->last()->occurred_at.' UTC');
        }

        $buckets = array_fill(0, 48, 0);
        $counts = $rows = $releases = [];
        $firstSeen = $lastSeen = null;
        foreach ($events as $event) {
            $when = strtotime($event->occurred_at.' UTC');
            $bucket = intdiv(($when - $start) * count($buckets), $end - $start);
            $buckets[max(0, min(count($buckets) - 1, $bucket))]++;
            $kind = self::KINDS[$event->kind] ?? 'Other';
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            if ($section !== 'events' && $event->kind !== 'exception') {
                continue;
            }

            if ($fingerprint !== null) {
                $lastSeen ??= $when;
                $firstSeen = $when;
                if ($event->release !== null) {
                    $releases[$event->release] = true;
                }
            }
            $key = $section === 'events' || $fingerprint !== null
                ? $event->id : ($event->fingerprint ?? $event->id);
            $rows[$key] ??= [
                'sample_id' => in_array($event->kind, FailureDetails::KINDS, true) ? $event->id : null,
                'id' => $event->event_id, 'kind' => $kind, 'release' => $event->release,
                'group' => $event->kind === 'exception' && preg_match('/\Av1:[a-f0-9]{64}\z/', $event->fingerprint ?? '')
                    ? $event->fingerprint : null,
                'when' => $when, 'count' => 0,
            ];
            $rows[$key]['count']++;
        }
        arsort($counts);
        $total = $events->count();
        $size = $section === 'overview' ? 5 : 20;
        $pages = max(1, (int) ceil(count($rows) / $size));
        $page = min($pages, max(1, $page));
        $rows = array_values(array_slice($rows, ($page - 1) * $size, $size));
        if (array_filter(array_column($rows, 'sample_id'))) {
            $rows = $this->withExceptionLabels($scope, $rows, $fingerprint !== null);
        }

        $releaseCount = count($releases);

        return compact('start', 'end', 'buckets', 'counts', 'total', 'limited', 'rows', 'pages', 'page',
            'firstSeen', 'lastSeen', 'releaseCount');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function withExceptionLabels(Builder $scope, array $rows, bool $history): array
    {
        // Only hydrate payloads for the visible page.
        $samples = (clone $scope)->whereIn('kind', FailureDetails::KINDS)->whereIn('id', array_filter(array_column($rows, 'sample_id')))
            ->get(['id', 'kind', 'payload', 'attributes'])->keyBy('id');
        foreach ($rows as $i => $row) {
            $sample = $samples->get($row['sample_id']);
            $payload = json_decode($sample->payload ?? '{}', true, 8);
            $details = FailureDetails::read($sample->kind ?? '', json_decode($sample->attributes ?? '{}', true, 8), $payload);
            if ($history) {
                $details['frames'] = FailureDetails::frames($payload);
            } else {
                unset($details['origin'], $details['applicationCall']);
            }
            $rows[$i] += $details;
        }

        return $rows;
    }
}
