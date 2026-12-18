<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\ExecutionContext;
use CorrelateOps\LaravelPhp\Signals\RepeatedExceptions;
use Illuminate\Database\Query\Builder;
use Throwable;

/** @internal Resolve the originating event even when viewing a sibling in its execution. */
final readonly class EventOrigin
{
    public function __construct(private CollectorData $collectors) {}

    public function resolve(mixed $value, Builder $retained, object $event, array $scope, int $now): ?array
    {
        $origin = DashboardLocation::origin($value);
        if (! $origin) {
            return null;
        }
        try {
            if ($origin['anchor'] !== $event->event_id) {
                if (! ExecutionContext::valid($event->execution_id ?? null)) {
                    return null;
                }
                $event = (clone $retained)->where('execution_id', $event->execution_id)
                    ->where('event_id', $origin['anchor'])->first();
                if (! $event) {
                    return null;
                }
            }

            $matches = match ($origin['screen']) {
                'alerts', 'signals', 'incidents' => $this->evidence($origin, $retained, $event, $scope),
                default => $this->report($origin, $event, $now + 1),
            };

            return $matches ? $origin : null;
        } catch (Throwable) {
            // A missing optional table must not prevent opening a retained event.
            return null;
        }
    }

    private function report(array $origin, object $event, int $end): bool
    {
        if (! DashboardTime::validStoredTime($event->occurred_at)
            || $event->occurred_at < gmdate('Y-m-d H:i:s', $end - (int) ($origin['hours'] ?? 24) * 3600)
            || $event->occurred_at >= gmdate('Y-m-d H:i:s', $end)) {
            return false;
        }
        if ($origin['screen'] === 'exceptions') {
            return $event->kind === 'exception' && $event->fingerprint === $origin['fingerprint'];
        }
        if ($origin['screen'] === 'slow-queries') {
            $row = $event->kind === 'slow_query' && $event->event_type === 'custom.operational_event'
                ? SlowQueryData::describe($event) : null;

            return $row && (! isset($origin['driver']) || $origin['driver'] === $row['driver'])
                && (! isset($origin['source']) || $origin['source'] === ($row['source']['id'] ?? null));
        }
        $kind = Collector::forSection($origin['screen'], $origin['view'] ?? null)->value;
        if ($kind !== $event->kind || $event->event_type !== ($kind === 'failed_job' ? 'application.error' : 'custom.operational_event')) {
            return false;
        }
        $payload = json_decode($event->payload, true, 8);
        $row = $this->collectors->describe($kind, json_decode($event->attributes, true, 8), $payload);

        return $row && CollectorData::groupKey($kind, $row['label']) === $origin['group']
            && (! isset($origin['method']) || $origin['method'] === ($row['method'] ?? null));
    }

    private function evidence(array $origin, Builder $retained, object $event, array $scope): bool
    {
        $db = $retained->getConnection();
        $proof = $db->table('correlateops_signal_evidence as proof')
            ->join('correlateops_signals as signal', 'signal.id', '=', 'proof.signal_id')
            ->where('proof.event_id', $event->id)->where('signal.policy_version', RepeatedExceptions::VERSION)
            ->whereColumn('signal.group_key', 'proof.group_key')->whereColumn('signal.type', 'proof.type')
            ->whereColumn('signal.policy_version', 'proof.policy_version')
            ->where('signal.service', $scope['service'])->where('signal.environment', $scope['environment']);
        if ($origin['screen'] === 'signals') {
            return $event->kind === 'exception' && $proof->where('signal.type', RepeatedExceptions::TYPE)
                ->where('signal.fingerprint', $event->fingerprint)->where('signal.group_key', $origin['signalId'])->exists();
        }

        $alerts = $db->table('correlateops_alerts as alert')
            ->where('alert.service', $scope['service'])->where('alert.environment', $scope['environment']);
        if ($origin['screen'] === 'incidents') {
            $alerts->join('correlateops_incidents as incident', 'incident.alert_id', '=', 'alert.id')
                ->where('incident.service', $scope['service'])->where('incident.environment', $scope['environment'])
                ->where('incident.public_id', $origin['incidentId']);
            if (($origin['view'] ?? null) !== 'evidence') {
                return $alerts->where('incident.recovery_event_id', $event->id)->exists();
            }
            $alerts->whereColumn('proof.signal_count', '<=', 'incident.signal_count');
        } else {
            $alerts->where('alert.public_id', $origin['alertId']);
            if (isset($origin['rule'])) {
                $alerts->join('correlateops_alert_rules as r', 'r.id', '=', 'alert.rule_id')
                    ->where('r.service', $scope['service'])->where('r.environment', $scope['environment'])
                    ->where('r.public_id', $origin['rule']);
            }
        }

        return $alerts->joinSub($proof->select('proof.signal_id', 'proof.signal_count'), 'proof', 'proof.signal_id', '=', 'alert.signal_id')
            ->whereColumn('proof.signal_count', '<=', 'alert.signal_count')->exists();
    }
}
