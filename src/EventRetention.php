<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use CorrelateOps\LaravelPhp\Alerts\AlertManager;
use CorrelateOps\LaravelPhp\Signals\RepeatedExceptions;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/** @internal One UTC cutoff and one set of holds for inspection and deletion. */
final readonly class EventRetention
{
    private const BATCH = 500;

    public const LIMIT = 5000;

    private const SCAN_LIMIT = 6000;

    private ConnectionInterface $db;

    private int $timestamp;

    private string $cutoff;

    private bool $signals;

    private bool $windows;

    private bool $alerts;

    private bool $outbox;

    private bool $incidents;

    private bool $reviews;

    public function __construct(private Builder $events, private int $days, private ?array $scope = null)
    {
        $this->db = $events->getConnection();
        $this->timestamp = now('UTC')->getTimestamp() - $days * 86400;
        $this->cutoff = gmdate('Y-m-d H:i:s', $this->timestamp);
        $schema = $this->db->getSchemaBuilder();
        $this->signals = $schema->hasTable('correlateops_signal_evidence');
        $this->windows = $this->signals && $schema->hasTable('correlateops_evidence_windows');
        $this->alerts = $this->signals && $schema->hasTable('correlateops_alerts');
        $this->outbox = $this->alerts && $schema->hasTable('correlateops_outbox');
        $this->incidents = $this->alerts && $schema->hasTable('correlateops_incidents');
        $this->reviews = $this->incidents && $schema->hasTable('correlateops_incident_reviews');
    }

    private function expired(): Builder
    {
        return (clone $this->events)->useWritePdo()->where($this->scope ?? [])
            ->where('occurred_at', '<', $this->cutoff);
    }

    /** Ignore health events. A partial search can prove a backlog, but cannot prove recovery. */
    public function hasBacklog(?array &$position = null): ?bool
    {
        $scan = $this->batches($position, monitor: true);
        if ($scan->valid()) {
            $position = null;

            return true;
        }
        $result = $scan->getReturn();
        $position = $result['next'];

        return $result['limited'] ? null : false;
    }

    public function preview(): int
    {
        return $this->summary()['eligible'];
    }

    public function prune(): int
    {
        return $this->run(false)['eligible'];
    }

    /** @return array{eligible: int, protected: int, limited: bool, needs_upgrade?: true} */
    public function summary(): array
    {
        $result = $this->run(true);
        $summary = array_intersect_key($result, array_flip(['eligible', 'protected', 'limited']));

        return $result['needs_upgrade'] ? $summary + ['needs_upgrade' => true] : $summary;
    }

    /** Preview and deletion start at the same position. Only a successful write run can advance it. */
    public function run(bool $dryRun): array
    {
        $cursor = $this->signals && RetentionCursor::installed($this->db) ? new RetentionCursor($this->db, $this->scope) : null;
        $before = $cursor?->read();
        $scan = $this->batches($before);
        $eligible = 0;
        foreach ($scan as $ids) {
            $count = $dryRun ? count($ids) : $this->db->transaction(fn () => $this->batch($ids), 3);
            $eligible += $count;
            if ($count !== count($ids)) {
                // A concurrent hold invalidated this page. Reconsider it on the next run.
                return compact('eligible') + ['limited' => true, 'changed' => true];
            }
        }
        $result = $scan->getReturn();
        if (! $dryRun) {
            if ($this->alerts) {
                $this->removeUnusedRules();
            }
            $cursor?->advance($before, $result['next']);
        }

        return compact('eligible') + $result + ['needs_upgrade' => $result['next'] && ! $cursor];
    }

    /**
     * Bound the candidates BEFORE testing holds. Two fully held pages can end a run
     * early. Keep a fixed upper ID across runs so late arrivals cannot starve the prefix.
     * Defer samples until ordinary rows have been planned, including for dry runs.
     */
    private function batches(?array $position, bool $monitor = false): \Generator
    {
        if (($position['days'] ?? null) !== $this->days || ($position['after_id'] ?? -1) < 0
            || ($position['through_id'] ?? 0) <= ($position['after_id'] ?? 0)) {
            $position = null;
        }
        $after = $position['after_id'] ?? 0;
        $through = $position['through_id'] ?? (int) $this->db->table('correlateops_events')->useWritePdo()->max('id');
        $query = $this->expired()->where('id', '<=', $through)->orderBy('id');
        if ($monitor) {
            $query->where('kind', '!=', 'monitor_health');
        }
        $planned = $samples = [];
        $scanned = $protected = $blockedPages = 0;
        do {
            $page = (clone $query)->where('id', '>', $after)->limit(self::BATCH + 1)->pluck('id');
            $more = $page->count() > self::BATCH;
            $ids = $page->take(self::BATCH)->all();
            if (! $ids) {
                break;
            }
            $after = (int) end($ids);
            $scanned += count($ids);
            $free = $this->available($ids, false);
            $protected += count($ids) - count($free);
            $blockedPages = $free ? 0 : $blockedPages + 1;
            if ($free && $this->signals) {
                $defer = $this->db->table('correlateops_events')->useWritePdo()->where(self::eventIds('id', $free))
                    ->where($this->samples(...))->orderBy('id')->pluck('id')->all();
                array_push($samples, ...$defer);
                $free = array_values(array_diff($free, $defer));
            }
            $room = self::LIMIT - count($planned);
            if (count($free) > $room) {
                $free = array_slice($free, 0, $room);
                $after = (int) end($free);
                $more = true;
            }
            if ($free) {
                yield $free;
                array_push($planned, ...$free);
            }
        } while ($more && ! $monitor && $blockedPages < 2 && $scanned < self::SCAN_LIMIT && count($planned) < self::LIMIT);

        $truncated = false;
        foreach (array_chunk(array_reverse($samples), self::BATCH) as $page) {
            $room = self::LIMIT - count($planned);
            if (! $room) {
                $truncated = true;
                break;
            }
            $free = $this->readySamples($page, $planned);
            $protected += count($page) - count($free);
            if (count($free) > $room) {
                // A boundary can separate dependent samples. Recheck the smaller set.
                $truncated = true;
                $free = $this->readySamples(array_slice($free, 0, $room), $planned);
            }
            if ($free) {
                yield $free;
                array_push($planned, ...$free);
            }
        }
        if (! $truncated && $this->alerts && $samples && ($more || $position || count($samples) > self::BATCH)) {
            $blocked = array_values(array_diff($samples, $planned));
            $companions = $this->companions($blocked, $planned, $query);
            if ($companions) {
                if (count($planned) + count($companions) > self::LIMIT) {
                    $truncated = true;
                } else {
                    yield $companions;
                    $protected -= count(array_intersect($blocked, $companions));
                }
            }
        }
        $limited = $more || $position !== null || $truncated;
        $next = $more && ($position || $protected || $samples || $monitor)
            ? ['after_id' => $after, 'through_id' => $through, 'days' => $this->days] : null;
        if ($truncated) {
            // Ordinary events filled the deletion budget. Finish this part of the
            // original sweep before newer arrivals can crowd out deferred samples.
            $next = ['after_id' => $position['after_id'] ?? 0, 'through_id' => $through, 'days' => $this->days];
        }

        return compact('protected', 'limited', 'scanned', 'next');
    }

    private function samples(Builder $query): void
    {
        $query->whereExists(static fn (Builder $q) => $q->from('correlateops_signals')
            ->whereColumn('sample_event_id', 'correlateops_events.id'));
        if ($this->alerts) {
            $query->orWhereExists(static fn (Builder $q) => $q->from('correlateops_alerts')
                ->whereColumn('sample_event_id', 'correlateops_events.id'));
        }
    }

    /**
     * A late commit can change the signal sample while a resolved alert keeps the old
     * one. Neither can be deleted alone. Reunite at most one batch, checking the same
     * scope, expiry, upper bound and holds even when a partner lies outside this page.
     */
    private function companions(array $blocked, array $planned, Builder $expired): array
    {
        $ids = [];
        foreach (array_chunk($blocked, self::BATCH) as $page) {
            $pairs = $this->db->table('correlateops_signals as s')->useWritePdo()
                ->join('correlateops_alerts as a', 'a.signal_id', '=', 's.id')
                ->whereColumn('a.sample_event_id', '!=', 's.sample_event_id')
                ->where(static fn (Builder $q) => $q->where(self::eventIds('s.sample_event_id', $page))
                    ->orWhere(self::eventIds('a.sample_event_id', $page)))
                ->select('s.sample_event_id as current_id', 'a.sample_event_id as original_id')
                ->distinct()->orderBy('current_id')->orderBy('original_id')
                ->limit(intdiv(self::BATCH - count($ids), 2))->get();
            foreach ($pairs as $pair) {
                $ids[$pair->current_id] = $ids[$pair->original_id] = true;
            }
            if (count($ids) >= self::BATCH - 1) {
                break;
            }
        }
        if (! $ids) {
            return [];
        }
        $candidates = (clone $expired)->whereIntegerInRaw('id', array_keys($ids))->pluck('id')->all();

        return $this->available(array_values(array_diff($candidates, $planned)), true, $planned);
    }

    /** Restrict the group lookup to the current page. Never join every pair of members of a large group. */
    private function available(array $ids, bool $samples, array $planned = []): array
    {
        if (! $this->signals) {
            return $ids;
        }
        $blocked = $this->db->table('correlateops_events')->useWritePdo()->where(self::eventIds('id', $ids))
            ->where($this->held(...))->pluck('id')->all();
        $free = array_values(array_diff($ids, $blocked));
        if (! $free) {
            return [];
        }

        $links = $this->db->table('correlateops_signal_evidence')->useWritePdo()->where(self::eventIds('event_id', $free));
        $free = array_values(array_diff($free, $this->sharedHolds($links)));

        return $samples ? $this->readySamples($free, $planned) : $free;
    }

    private function sharedHolds(Builder $links): array
    {
        $keys = (clone $links)->distinct()->select('group_key');
        $groups = (clone $keys)->limit(self::BATCH + 1)->pluck('group_key');
        if ($groups->isEmpty()) {
            return [];
        }

        $members = $this->db->table('correlateops_signal_evidence as member')->useWritePdo();
        if ($groups->count() <= self::BATCH) {
            // Materializing small sets avoids a correlated rescan for each candidate on SQL Server.
            $held = $members->join('correlateops_events', 'correlateops_events.id', '=', 'member.event_id')
                ->whereIn('member.group_key', $groups)->where($this->held(...))->distinct()->pluck('member.group_key');
            if ($held->isEmpty()) {
                return [];
            }
        } else {
            // For high fan-out deduplicate members before testing holds. Keep the entire
            // set in SQL so neither the number of binds nor the round trips grows per rule.
            $ids = (clone $members)->whereIn('member.group_key', $keys)->distinct()->select('member.event_id');
            $events = $this->db->table('correlateops_events')->whereIn('id', $ids)->where($this->held(...));
            $held = $members->whereIn('member.event_id', $events->select('id'))->distinct()->select('member.group_key');
        }

        return $links->whereIn('group_key', $held)->distinct()->pluck('event_id')->all();
    }

    private function held(Builder $held): void
    {
        $held->where('occurred_at', '>=', $this->cutoff)
            ->orWhere(fn (Builder $q) => $q->where('kind', 'exception')
                ->where('occurred_at', '>=', RepeatedExceptions::window($this->timestamp)));
        if ($this->incidents) {
            $held->orWhereExists(fn (Builder $q) => $q->from('correlateops_incidents as recovery')
                ->whereColumn('recovery.recovery_event_id', 'correlateops_events.id')
                ->where(fn (Builder $q) => $q->whereNull('recovery.finished_at')->orWhere('recovery.finished_at', '>=', $this->cutoff)));
        }
        if ($this->windows || $this->alerts) {
            $held->orWhereExists(fn (Builder $q) => $q->from('correlateops_signal_evidence as proof')
                ->whereColumn('proof.event_id', 'correlateops_events.id')->where($this->protectedGroup(...)));
        }
    }

    private function protectedGroup(Builder $group): void
    {
        if ($this->windows) {
            $group->whereExists(fn (Builder $q) => $q->from('correlateops_evidence_windows as recorded')
                ->whereColumn('recorded.group_key', 'proof.group_key')->where('recorded.ends_at', '>', $this->timestamp));
        }
        if ($this->alerts) {
            $group->orWhereExists(function (Builder $alerts): void {
                $alerts->from('correlateops_alerts as alert')->whereColumn('alert.signal_id', 'proof.signal_id')
                    ->where(function (Builder $hold): void {
                        $hold->where('alert.active', true);
                        if ($this->incidents) {
                            $hold->orWhereExists(fn (Builder $q) => $q->from('correlateops_incidents as source')
                                ->whereColumn('source.alert_id', 'alert.id')
                                ->where(fn (Builder $q) => $q->whereNull('source.finished_at')->orWhere('source.finished_at', '>=', $this->cutoff)));
                        }
                    });
            });
        }
    }

    /** Restrictive foreign keys keep unmatched samples and those with surviving dependents. */
    private function readySamples(array $ids, array $planned): array
    {
        if (! $ids) {
            return [];
        }
        $tables = ['correlateops_signals' => 'id'];
        if ($this->alerts) {
            $tables['correlateops_alerts'] = 'signal_id';
        }
        $blocked = [];
        foreach ($tables as $table => $signal) {
            $proof = $this->db->table('correlateops_signal_evidence as evidence')
                ->whereColumn('evidence.signal_id', 'sample.'.$signal);
            $unlinked = (clone $proof)->whereColumn('evidence.event_id', 'sample.sample_event_id');
            $remaining = $proof->where(self::eventIds('evidence.event_id', [...$planned, ...$ids], exclude: true));
            $references = $this->db->table($table.' as sample')->useWritePdo()->where(self::eventIds('sample.sample_event_id', $ids))
                ->where(fn (Builder $q) => $q->whereNotExists($unlinked)->orWhereExists($remaining));
            foreach ($references->distinct()->pluck('sample_event_id') as $id) {
                $blocked[$id] = true;
            }
        }
        if (! $blocked || count($blocked) === count($ids)) {
            return $blocked ? [] : $ids;
        }

        // Propagate blocked members in memory. Both ends are restricted to this page.
        // A cycle without an external hold can still be removed in one transaction.
        $dependents = [];
        foreach ($tables as $table => $signal) {
            $pairs = $this->db->table($table.' as sample')->useWritePdo()
                ->join('correlateops_signal_evidence as proof', 'proof.signal_id', '=', 'sample.'.$signal)
                ->where(self::eventIds('sample.sample_event_id', $ids))->where(self::eventIds('proof.event_id', $ids))
                ->whereColumn('proof.event_id', '!=', 'sample.sample_event_id')
                ->select('proof.event_id', 'sample.sample_event_id')->distinct();
            foreach ($pairs->cursor() as $pair) {
                $dependents[$pair->event_id][] = $pair->sample_event_id;
            }
        }
        $queue = array_keys($blocked);
        while ($queue) {
            $id = array_pop($queue);
            foreach ($dependents[$id] ?? [] as $dependent) {
                if (! isset($blocked[$dependent])) {
                    $blocked[$dependent] = true;
                    $queue[] = $dependent;
                }
            }
        }

        return array_values(array_diff($ids, array_keys($blocked)));
    }

    /** Use a range only if it represents exactly the selected IDs, including every interior ID. */
    private static function eventIds(string $column, array $ids, bool $exclude = false): \Closure
    {
        return static function (Builder $query) use ($column, $ids, $exclude): void {
            $first = (int) reset($ids);
            $last = (int) end($ids);
            // Check the span before building the comparison range. Sparse IDs can be far apart.
            if ($last > $first && $last - $first === count($ids) - 1 && array_map('intval', $ids) === range($first, $last)) {
                $query->whereBetween($column, [$first, $last], not: $exclude);
            } else {
                $query->whereIntegerInRaw($column, $ids, not: $exclude);
            }
        };
    }

    private function batch(array $ids): int
    {
        $db = $this->db;
        $events = $this->expired()->where(self::eventIds('id', $ids));
        if ((clone $events)->orderBy('id')->lockForUpdate()->pluck('id')->count() !== count($ids)) {
            return 0;
        }
        if ($this->signals) {
            $links = $db->table('correlateops_signal_evidence')->where(self::eventIds('event_id', $ids));
            $signals = $db->table('correlateops_signals')->whereIn('id', (clone $links)->select('signal_id'));
            // Serialize with detector updates, incident declaration and renewed recovery holds.
            $hasSignals = (clone $signals)->orderBy('id')->lockForUpdate()->pluck('id')->isNotEmpty();
            $alerts = null;
            if ($this->alerts && $hasSignals) {
                $alerts = $db->table('correlateops_alerts')->whereIn('signal_id', (clone $links)->select('signal_id'));
                (clone $alerts)->orderBy('id')->lockForUpdate()->pluck('id');
            }
            if ($this->incidents) {
                $this->lockIncidents($ids, $links);
            }
            if ($this->available($ids, true) !== $ids) {
                return 0;
            }
            $others = $db->table('correlateops_signal_evidence as other')->where(self::eventIds('other.event_id', $ids, exclude: true));
            if ($alerts) {
                $this->removeHistory($alerts->where('status', 'resolved')->where(self::eventIds('sample_event_id', $ids))->whereNotExists(
                    (clone $others)->whereColumn('other.signal_id', 'correlateops_alerts.signal_id')
                ));
            }
            if ($this->windows) {
                $this->removeWindows($links, clone $others);
            }
            if ($hasSignals) {
                $signals->where(self::eventIds('sample_event_id', $ids))
                    ->whereNotExists($others->whereColumn('other.signal_id', 'correlateops_signals.id'))->delete();
            }
            $links->delete();
        }

        return $events->delete();
    }

    private function lockIncidents(array $ids, Builder $links): void
    {
        // Closing an incident can renew a hold through another member of the
        // same group, including a sample deferred to a different transaction.
        $members = $this->db->table('correlateops_signal_evidence')
            ->whereIn('group_key', (clone $links)->select('group_key'))->select('event_id');
        $signals = $this->db->table('correlateops_signal_evidence')
            ->whereIn('event_id', $members)->whereNotNull('signal_id')->select('signal_id');
        $sources = $this->db->table('correlateops_alerts')->whereIn('signal_id', $signals)->select('id');
        $this->db->table('correlateops_incidents')->where(self::eventIds('recovery_event_id', $ids))
            ->orWhereIn('recovery_event_id', $members)->orWhereIn('alert_id', $sources)
            ->orderBy('id')->lockForUpdate()->pluck('id');
    }

    private function removeWindows(Builder $links, Builder $others): void
    {
        // Keep the two event ID lists out of the same correlated DELETE. On SQL Server
        // planning that statement can hold the transaction open even with no matches.
        $expired = $this->db->table('correlateops_evidence_windows')->where('ends_at', '<=', $this->timestamp);
        $windows = (clone $expired)->useWritePdo()->whereIn('group_key', (clone $links)->select('group_key'));
        $ids = (clone $windows)->limit(self::BATCH + 1)->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        $target = $ids->count() <= self::BATCH ? $expired->whereIntegerInRaw('id', $ids) : $windows;
        $target->whereNotExists($others->whereColumn('other.group_key', 'correlateops_evidence_windows.group_key'))->delete();
    }

    private function removeHistory(Builder $resolved): void
    {
        $db = $this->db;
        if ($this->incidents) {
            $finished = $db->table('correlateops_incidents')->where('finished_at', '<', $this->cutoff)
                ->whereIn('alert_id', (clone $resolved)->select('id'));
            if ($this->reviews) {
                $db->table('correlateops_incident_reviews')->whereIn('incident_id', (clone $finished)->select('id'))->delete();
            }
            $db->table('correlateops_incident_timeline')->whereIn('incident_id', (clone $finished)->select('id'))->delete();
            $finished->delete();
        }
        if ($this->outbox) {
            $db->table('correlateops_outbox')->whereIn('alert_id', (clone $resolved)->select('id'))->delete();
        }
        $db->table('correlateops_alert_occurrences')->whereIn('alert_id', (clone $resolved)->select('id'))->delete();
        $resolved->delete();
    }

    private function removeUnusedRules(): void
    {
        $unused = $this->db->table('correlateops_alert_rules')->useWritePdo()
            ->where($this->scope ?? [])->where('minimum', AlertManager::DELETED)
            ->whereNotExists(static fn (Builder $query) => $query->from('correlateops_alerts')
                ->whereColumn('rule_id', 'correlateops_alert_rules.id'))
            ->orderBy('id')->limit(self::BATCH)->pluck('id');
        if ($unused->isNotEmpty()) {
            $this->db->table('correlateops_alert_rules')->where('minimum', AlertManager::DELETED)->whereIn('id', $unused)->delete();
        }
    }
}
