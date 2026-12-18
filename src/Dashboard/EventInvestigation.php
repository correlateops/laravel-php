<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\MonitorHealth;
use CorrelateOps\LaravelPhp\ApplicationOrigin;
use CorrelateOps\LaravelPhp\CustomEventClient;
use CorrelateOps\LaravelPhp\EventPayload;
use CorrelateOps\LaravelPhp\EventSeverity;
use CorrelateOps\LaravelPhp\ExecutionContext;
use CorrelateOps\LaravelPhp\LogCapture;
use CorrelateOps\LaravelPhp\Signals\RepeatedExceptions;
use CorrelateOps\LaravelPhp\SlowQueryCapture;
use CorrelateOps\LaravelPhp\SlowQuerySource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** @internal */
final readonly class EventInvestigation
{
    private const PAGE = 10;

    public function __construct(private CollectorData $collectors) {}

    public static function filters(array $input): array
    {
        $kind = $input['kind'] ?? null;
        $event = $input['event'] ?? null;
        $filters = is_string($kind) && isset(DashboardData::KINDS[$kind]) ? ['kind' => $kind] : [];
        if (self::validEvent($event)) {
            $filters['event'] = $event;
            if (self::validEvent($input['after_event'] ?? null)) {
                $filters['after_event'] = $input['after_event'];
            }
            foreach (['before_alert', 'before_recovery'] as $key) {
                if (Str::isUuid($input[$key] ?? null)) {
                    $filters[$key] = $input[$key];
                }
            }
        }

        return $filters;
    }

    public static function validEvent(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[a-f0-9]{32}\z/', $id) === 1;
    }

    public function read(Builder $events, string $service, string $environment, string $id, array $filters = []): ?array
    {
        $scope = compact('service', 'environment');
        $retained = (clone $events)->where($scope)->where('schema_version', '1');
        $event = (clone $retained)->where('event_id', $id)->first();
        if (! $event) {
            return null;
        }
        $kind = DashboardData::KINDS[$event->kind] ?? 'Other';
        $now = time();
        $when = DashboardTime::observedAt($event->occurred_at, $now) !== null ? $event->occurred_at : null;
        $payload = json_decode($event->payload, true, 8);
        $querySource = $event->kind === 'slow_query' && is_array($payload) ? SlowQuerySource::read($payload) : null;
        $frames = in_array($event->kind, FailureDetails::KINDS, true) ? FailureDetails::frames($payload) : null;
        $specific = $this->facts($event->kind, json_decode($event->attributes, true, 8), $payload);
        $facts = array_filter([
            'Severity' => EventSeverity::tryFrom($event->severity ?? '')?->value,
            'Release' => EventPayload::validIdentifier($event->release) ? $event->release : null,
        ] + $specific, static fn (mixed $value): bool => $value !== null);
        $fingerprint = $event->kind === 'exception' && preg_match('/\Av1:[a-f0-9]{64}\z/', $event->fingerprint ?? '')
            ? $event->fingerprint : null;

        $signalKey = null;
        $alerts = $incidents = $recoveries = $next = [];
        $db = $events->getConnection();
        $schema = $db->getSchemaBuilder();
        $hasIncidents = $schema->hasTable('correlateops_incidents');
        if ($hasIncidents) {
            $query = $db->table('correlateops_incidents as recovery')->where($scope)->where('recovery_event_id', $event->id);
            $rows = $this->related($query, 'recovery', $filters, $next);
            $recoveries = $rows->pluck('public_id')->all();
        }
        if ($fingerprint && $schema->hasTable('correlateops_signal_evidence')) {
            $proof = $db->table('correlateops_signal_evidence as proof')
                ->join('correlateops_signals as signal', 'signal.id', '=', 'proof.signal_id')
                ->where('proof.event_id', $event->id)->where('proof.type', RepeatedExceptions::TYPE)
                ->where('proof.policy_version', RepeatedExceptions::VERSION)->where($scope)
                ->where('signal.fingerprint', $fingerprint)->whereColumn('signal.group_key', 'proof.group_key')
                ->first(['signal.group_key', 'proof.signal_id', 'proof.signal_count']);
            $signalKey = $proof?->group_key;
        }
        if ($schema->hasTable('correlateops_alerts')) {
            $query = $db->table('correlateops_signal_evidence as proof')
                ->join('correlateops_alerts as alert', 'proof.signal_id', '=', 'alert.signal_id')
                ->where('proof.event_id', $event->id)->where('alert.service', $service)->where('alert.environment', $environment)
                ->whereColumn('alert.signal_count', '>=', 'proof.signal_count');
            $sources = $this->related($query, 'alert', $filters, $next);
            $alerts = $sources->pluck('public_id')->all();
            if ($hasIncidents && $alerts) {
                $counts = $sources->pluck('signal_count', 'id');
                $incidents = $db->table('correlateops_incidents')->where($scope)->whereIn('alert_id', $counts->keys())
                    ->orderByDesc('id')->get(['public_id', 'alert_id', 'signal_count'])
                    ->filter(static fn ($row) => $row->signal_count >= $counts[$row->alert_id])->pluck('public_id')->all();
            }
        }

        $origin = (new EventOrigin($this->collectors))->resolve($filters['origin'] ?? null, $retained, $event, $scope, $now);
        $timeline = ExecutionContext::valid($event->execution_id ?? null)
            ? $this->timeline($retained, $event->execution_id, $filters['after_event'] ?? null, $now) : null;

        return compact('id', 'kind', 'when', 'facts', 'frames', 'querySource', 'fingerprint', 'signalKey', 'alerts', 'incidents', 'recoveries', 'next', 'timeline', 'origin');
    }

    /** Order by producer time even when delivery workers completed out of order. */
    private function timeline(Builder $events, string $execution, ?string $after, int $now): array
    {
        $title = str_starts_with($execution, 'r_') ? 'Request timeline' : 'Job attempt timeline';
        $rows = [];
        $next = null;
        $events->where('execution_id', $execution);
        if ($after !== null) {
            // The scoped storage value is a sort key even when it is not a
            // displayable date. The browser only ever receives the public ID.
            $cursor = (clone $events)->where('event_id', $after)->first(['id', 'occurred_at']);
            if (! $cursor || $cursor->occurred_at === null) {
                return compact('title', 'rows', 'next');
            }
            $events->where(static fn (Builder $query) => $query->where('occurred_at', '>', $cursor->occurred_at)
                ->orWhere(static fn (Builder $tie) => $tie->where('occurred_at', $cursor->occurred_at)->where('id', '>', $cursor->id)));
        }

        $page = $events->orderBy('occurred_at')->orderBy('id')->limit(self::PAGE + 1)
            ->get(['event_id', 'kind', 'occurred_at', 'attributes', 'payload']);
        foreach ($page->take(self::PAGE) as $event) {
            if (! self::validEvent($event->event_id)) {
                continue;
            }
            $facts = $this->facts($event->kind, json_decode($event->attributes, true, 8), json_decode($event->payload, true, 8));
            $rows[] = [
                'id' => $event->event_id,
                'when' => DashboardTime::observedAt($event->occurred_at, $now) !== null ? $event->occurred_at : null,
                'kind' => DashboardData::KINDS[$event->kind] ?? 'Other',
                'summary' => implode(' · ', array_filter($facts)),
            ];
        }
        if ($rows && $page->count() > self::PAGE) {
            $next = $rows[array_key_last($rows)]['id'];
        }

        return compact('title', 'rows', 'next');
    }

    /** Look up the public cursor within this event's evidence. No global offsets or internal IDs in links. */
    private function related(Builder $query, string $table, array $filters, array &$next): Collection
    {
        $key = 'before_'.$table;
        if (isset($filters[$key])) {
            $cursor = (clone $query)->where($table.'.public_id', $filters[$key])->select($table.'.id');
            $query->where($table.'.id', '<', $cursor);
        }
        $columns = $table === 'alert' ? ['alert.id', 'alert.public_id', 'proof.signal_count'] : ['recovery.public_id'];
        $rows = $query->orderByDesc($table.'.id')->limit(self::PAGE + 1)->get($columns);
        if ($rows->count() > self::PAGE) {
            $rows->pop();
            $next[$key] = $rows->last()->public_id;
        }

        return $rows;
    }

    private function facts(string $kind, mixed $attributes, mixed $payload): array
    {
        if (in_array($kind, FailureDetails::KINDS, true)) {
            $details = FailureDetails::read($kind, $attributes, $payload);

            return [
                'Job' => $details['job'], 'Exception' => $details['class'],
                ($details['scheduled'] ? 'Scheduled command' : 'Reporting command') => $details['command'],
                'Route' => $details['route'], 'Source' => $details['origin'],
                'Application call' => $details['applicationCall'],
            ];
        }
        if (! is_array($payload)) {
            return [];
        }
        $origin = $payload['origin'] ?? null;
        $origin = is_string($origin) ? ApplicationOrigin::safe($origin) : null;
        if ($kind === 'monitor_health') {
            $issue = $payload['issue'] ?? null;

            return ['Observation' => is_string($issue) ? MonitorHealth::ISSUES[$issue] ?? null : null];
        }
        if ($kind === 'log') {
            $line = $payload['line'] ?? null;
            $source = $origin && is_int($line) && $line > 0 ? $origin.':'.$line : $origin;

            return ['Level' => LogCapture::level($payload['level'] ?? null)?->toPsrLogLevel(), 'Source' => $source];
        }
        if ($kind === 'custom') {
            $name = $payload['name'] ?? null;

            return ['Name' => CustomEventClient::validName($name) ? $name : null];
        }
        if ($kind === 'slow_query') {
            $driver = $payload['driver'] ?? null;
            $duration = $payload['duration_ms'] ?? null;

            return [
                'Driver' => in_array($driver, SlowQueryCapture::DRIVERS, true) ? $driver : 'other',
                'Duration' => (is_int($duration) || is_float($duration)) && $duration > 0 && $duration <= PHP_INT_MAX
                    ? $duration.' ms' : null,
                'Source' => SlowQuerySource::read($payload)['label'] ?? null,
            ];
        }
        $row = $this->collectors->describe($kind, $attributes, $payload);
        if (! $row) {
            return [];
        }

        return [
            'Group' => $row['label'],
            'Result' => in_array($kind, ['http_failure', 'slow_http'], true) ? null : $row['result'],
            'Duration' => $row['duration'] === null ? null : $row['duration'].' ms',
        ];
    }
}
