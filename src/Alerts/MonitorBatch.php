<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/** @internal Walk new events forward and revisit older IDs in bounded descending pages. */
final readonly class MonitorBatch
{
    private const RECHECK = 100;

    private function __construct(
        public Collection $events,
        public int $cursor,
        public ?int $recheck,
        public int $fresh,
        public bool $more,
    ) {}

    public static function read(Builder $scope, StoredMonitor $stored, int $cursor, string $type, int $highWater): self
    {
        $kind = $stored->rule->monitor;
        $query = (clone $scope)->where('kind', $kind === 'missing' ? 'custom' : $kind);
        $start = $stored->startId ?? $cursor;
        $before = $stored->recheck ?? $cursor;
        $older = collect();
        $recheck = null;
        if ($before > $start) {
            // Bound the index scan before removing previously linked events. New traffic cannot
            // move an in-progress backward pass away from a late commit near the activation ID.
            $ids = (clone $query)->where('id', '>', $start)->where('id', '<=', $before)
                ->orderByDesc('id')->limit(self::RECHECK + 1)->pluck('id');
            if ($ids->count() > self::RECHECK) {
                $recheck = (int) $ids->pop();
            }
        }
        $query->whereNotExists(static function (Builder $q) use ($type): void {
            $q->from('correlateops_signal_evidence')->where('type', $type)
                ->whereColumn('event_id', 'correlateops_events.id')->where('policy_version', 1);
        });
        if (isset($ids) && $ids->isNotEmpty()) {
            $older = (clone $query)->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->get();
        }

        $room = MonitorEvaluator::BATCH - $older->count();
        $fresh = $query->where('id', '>', $cursor)->where('id', '<=', $highWater)
            ->orderBy('id')->limit($room + 1)->lockForUpdate()->get();
        $more = $fresh->count() > $room;
        if ($more) {
            $fresh->pop();
        }

        return new self($older->concat($fresh), (int) ($fresh->last()->id ?? $cursor), $recheck, $fresh->count(), $more);
    }
}
