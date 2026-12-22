<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use CorrelateOps\LaravelPhp\Dashboard\DashboardTime;
use CorrelateOps\LaravelPhp\Signals\EvidenceGroups;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/** @internal */
final readonly class MonitorEvaluator
{
    public const BATCH = 250;

    public function __construct(private AlertEvaluator $alerts, private MonitorHealth $health) {}

    /** @return array<string,int|bool> Committed monitor checks only. The same event can match multiple rules. */
    public function run(ConnectionInterface $db, string $service, string $environment): array
    {
        $report = [
            'checked' => 0, 'unavailable' => 0, 'deferred' => false, 'backlogged' => 0,
            'fresh' => 0, 'matched' => 0, 'opened' => 0, 'updated' => 0, 'suppressed' => 0,
        ];
        $scope = compact('service', 'environment');
        $enabled = $db->table('correlateops_alert_rules as r')->useWritePdo()
            ->where($scope)->where('r.enabled', true)->where('r.minimum', 'event');
        if (! $db->getSchemaBuilder()->hasTable('correlateops_rule_monitors')) {
            if ($db->getSchemaBuilder()->hasTable('correlateops_alert_rules')) {
                $report['unavailable'] = $enabled->count();
            }

            return $report;
        }

        // A missing state has no clock. Report it separately so it cannot consume a batch slot.
        $report['unavailable'] = (clone $enabled)->whereNotExists(static fn (Builder $q) => $q
            ->from('correlateops_rule_monitors as missing')->whereColumn('missing.rule_id', 'r.id'))
            ->count();
        $rules = $enabled->join('correlateops_rule_monitors as m', 'm.rule_id', '=', 'r.id');
        // Least recently checked first, even when some rules have no matching traffic.
        $ids = $rules->orderBy('m.checked_at')->orderBy('r.id')->limit(21)->pluck('r.id');
        $report['deferred'] = $ids->count() > 20;
        if ($ids->isEmpty()) {
            return $report;
        }
        $highWater = (int) $db->table('correlateops_events')->useWritePdo()->max('id');
        $windows = $db->getSchemaBuilder()->hasTable('correlateops_evidence_windows');
        $policy = $this->health->policy();
        foreach ($ids->take(20) as $id) {
            $counts = $db->transaction(function () use ($db, $scope, $id, $highWater, $windows, $policy): array {
                $rule = $db->table('correlateops_alert_rules')->where($scope)->where('enabled', true)
                    ->where('minimum', 'event')->where('id', $id)->lockForUpdate()->first();
                if (! $rule) {
                    return [];
                }
                $settings = $db->table('correlateops_rule_monitors')->where('rule_id', $id);
                $state = StoredMonitor::select((clone $settings)->select('cursor', 'started_at', 'last_activity', 'cooldown_until', 'loss_count'))
                    ->lockForUpdate()->first();
                $stored = StoredMonitor::fromRow($state);
                if (! $stored) {
                    $settings->update(['checked_at' => (int) (microtime(true) * 1000000)]);

                    return ['unavailable' => 1];
                }
                $definition = $stored->rule;
                $events = $db->table('correlateops_events')->where($scope);
                if ($definition->monitor !== 'storage') {
                    $events->where('schema_version', '1');
                }
                $rule->channels = $definition->channels;
                $now = now('UTC')->getTimestamp();
                [$updates, $counts] = $this->check($events, $rule, $stored, $state, $now, $highWater, $windows, $policy);
                $settings->update($updates + ['checked_at' => (int) (microtime(true) * 1000000)]);

                return ['checked' => 1] + $counts;
            }, 3);
            foreach ($counts as $key => $count) {
                $report[$key] += $count;
            }
        }

        return $report;
    }

    private function check(Builder $events, object $rule, StoredMonitor $stored, object $state, int $now, int $highWater, bool $windows, ?array $policy): array
    {
        $db = $events->getConnection();
        $definition = $stored->rule;
        $kind = $definition->monitor;
        $cursor = (int) $state->cursor;
        if ($stored->startId === null) {
            $stored = new StoredMonitor($definition, $cursor, $stored->evaluation);
        }
        $type = "rule:{$rule->id}:{$rule->version}";
        $active = $db->table('correlateops_alerts')->where('rule_id', $rule->id)
            ->where('service', $rule->service)->where('environment', $rule->environment)->where('active', true)
            ->whereIn('signal_id', $db->table('correlateops_signals')->select('id')->where('type', $type));
        $health = in_array($kind, MonitorRule::HEALTH, true);
        $updates = [];
        $batch = collect();
        $page = null;
        if (! $health || $kind === 'missing') {
            $page = MonitorBatch::read($events, $stored, $cursor, $type, $highWater);
            $batch = $page->events;
            $updates['cursor'] = $page->cursor;
            if ($page->recheck !== $stored->recheck) {
                $updates['definition'] = $stored->encode($stored->evaluation, $page->recheck);
            }
        }
        $counts = ['fresh' => $page?->fresh ?? 0, 'backlogged' => (int) ($page?->more ?? false)];
        if ($health) {
            // Only a prior loss needs the alert state before observing the counter.
            $hasActive = $kind !== 'missing' && $state->last_activity > 0 ? $active->exists() : null;
            $retention = $stored->evaluation['retention'] ?? null;
            $issue = $this->health->observe($events, $definition, $state, $now, $updates, $batch, $page?->more ?? false, $policy, $hasActive, $retention);
            // A clock rollback can put an open alert back inside the initial grace
            // period. Only a recent heartbeat can establish recovery.
            if ($kind === 'missing' && $issue === null
                && $now - $updates['last_activity'] >= $definition->minutes * 60 && $active->exists()) {
                $issue = false;
            }
            $evaluation = ['issue' => $issue];
            if ($retention !== null) {
                $counts['backlogged'] = 1;
                $evaluation['retention'] = $retention;
            }
            if ($stored->evaluation !== $evaluation) {
                $updates['definition'] = $stored->encode($evaluation, $page?->recheck);
            }
            if ($issue === null && $definition->recovery) {
                $this->resolve($active, $now);
            }
            if (! $issue || $state->cooldown_until > $now || ($hasActive ?? $active->exists())) {
                return [$updates, $counts];
            }
            $date = gmdate('Y-m-d H:i:s', $now);
            $id = $db->table('correlateops_events')->insertGetId([
                'event_id' => bin2hex(random_bytes(16)), 'kind' => 'monitor_health', 'schema_version' => '1',
                'service' => $rule->service, 'environment' => $rule->environment, 'severity' => $rule->severity,
                'event_type' => 'custom.operational_event', 'occurred_at' => $date, 'attributes' => '{}',
                'payload' => json_encode(['issue' => $issue], JSON_THROW_ON_ERROR),
            ]);
            $batch = collect([(object) ['id' => $id, 'occurred_at' => $date]]);
        }
        $links = $groups = [];
        foreach ($batch as $event) {
            if (! DashboardTime::validStoredTime($event->occurred_at) || (! $health && ! $definition->matches($event))) {
                continue;
            }
            $window = $definition->window($event->occurred_at);
            $key = hash('sha256', $rule->public_id.'|'.$type.'|'.$window);
            $groups[$key] = ['fingerprint' => $kind, 'window_start' => $window];
            $links[] = ['event_id' => $event->id, 'type' => $type, 'policy_version' => 1, 'group_key' => $key];
        }

        $until = (int) $state->cooldown_until;
        $peak = $opened = $updated = $suppressed = 0;
        $peakStart = null;
        if ($links) {
            if ($windows) {
                // This key includes the original rule version and window. Never consult a later edit during pruning.
                $ends = [];
                foreach ($groups as $key => $group) {
                    $ends[] = ['group_key' => $key, 'ends_at' => max(0, strtotime($group['window_start'].' UTC') + 60 * $definition->minutes)];
                }
                $db->table('correlateops_evidence_windows')->upsert($ends, ['group_key'], ['ends_at']);
            }
            $signals = EvidenceGroups::record($events, $rule->service, $rule->environment, $groups, $links,
                static function (int $count, string $key) use (&$peak, &$peakStart, $groups, $definition, $rule): ?string {
                    $start = (int) strtotime($groups[$key]['window_start'].' UTC');
                    if ($count > $peak || ($count === $peak && $start < $peakStart)) {
                        $peak = $count;
                        $peakStart = $start;
                    }

                    return $count >= $definition->threshold ? $rule->severity : null;
                });
            usort($signals, static fn ($a, $b) => $a['window_start'] <=> $b['window_start']);
            $open = (clone $active)->whereIn('signal_id', array_column($signals, 'id'))->lockForUpdate()->get()->keyBy('signal_id');
            foreach ($signals as $signal) {
                $current = $open->get($signal['id']);
                if (! $current && $until > $now) {
                    $suppressed++;

                    continue;
                }
                $this->alerts->match($db, $signal, $rule, $current);
                if ($current) {
                    $updated++;
                } else {
                    $opened++;
                    $until = $now + 60 * $definition->cooldown;
                }
            }
        }

        $counts += ['matched' => count($links)] + compact('opened', 'updated', 'suppressed');
        // Idle checks and replayed non-matches must not erase the last decision.
        if (! $health && ($links || $page->fresh)) {
            $updates['definition'] = $stored->encode([
                'time' => $now, 'matched' => count($links), 'fresh' => $page->fresh,
                'rechecked' => $batch->count() - $page->fresh, 'windows' => count($groups),
            ] + compact('peak', 'peakStart', 'opened', 'updated', 'suppressed'), $page->recheck);
        }

        if (! $health && $definition->recovery && ! $page->more) {
            // A late detector must give a new alert its full response interval.
            $cutoff = gmdate('Y-m-d H:i:s', $now - 60 * $definition->recovery);
            $this->resolve($active->where('opened_at', '<=', $cutoff)->where('last_seen', '<=', $cutoff), $now);
        }

        return [$updates + ['cooldown_until' => $until], $counts];
    }

    private function resolve(Builder $active, int $now): void
    {
        $active->increment('version', 1, [
            'status' => 'resolved', 'active' => null, 'resolution' => 'recovered',
            'resolved_at' => gmdate('Y-m-d H:i:s', $now),
        ]);
    }
}
