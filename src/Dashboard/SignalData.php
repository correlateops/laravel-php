<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use CorrelateOps\LaravelPhp\Signals\RepeatedExceptions;
use Illuminate\Database\Query\Builder;

/** @internal */
final readonly class SignalData
{
    public function __construct(private DashboardData $data) {}

    /** @return array<string, mixed> */
    public function read(
        Builder $events, string $service, string $environment, int $hours, int $page, ?string $id, int $perPage = 20,
    ): array {
        $db = $events->getConnection();
        if (! $db->getSchemaBuilder()->hasTable('correlateops_signals')) {
            return ['installed' => false, 'rows' => []];
        }

        $scope = (clone $events)->where('service', $service)->where('environment', $environment)
            ->where('kind', 'exception')->where('event_type', 'application.error')->where('schema_version', '1');
        $signals = $db->table('correlateops_signals')->useWritePdo()
            ->where('service', $service)->where('environment', $environment)
            ->where('type', RepeatedExceptions::TYPE)->where('policy_version', RepeatedExceptions::VERSION);

        if ($id !== null) {
            // Read one snapshot even if a detector or prune command is running.
            return $db->transaction(function () use ($signals, $scope, $id, $page): array {
                $signal = $signals->where('group_key', $id)->first();

                return ['installed' => true] + ($signal ? $this->evidence($scope, $signal, $page) : ['rows' => []]);
            });
        }

        $now = time();
        $end = $now + 1;
        $signals->where('last_seen', '>=', gmdate('Y-m-d H:i:s', $end - $hours * 3600))
            ->where('last_seen', '<', gmdate('Y-m-d H:i:s', $end));
        $total = $signals->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, $page));
        $rows = [];
        foreach ($signals->orderByDesc('last_seen')->orderBy('id')->forPage($page, $perPage)->get() as $signal) {
            $rows[] = [
                'sample_id' => $signal->sample_event_id, 'signal' => $signal->group_key, 'severity' => $signal->severity,
                'occurrences' => $signal->occurrences, 'start' => DashboardTime::observedAt($signal->window_start, $now),
                'last' => DashboardTime::observedAt($signal->last_seen, $now),
            ];
        }
        $rows = $this->data->withExceptionLabels($scope, $rows, false);

        return ['installed' => true] + compact('rows', 'pages', 'page', 'total');
    }

    public function belongsTo(object $signal, int $ruleId): bool
    {
        return $signal->type === RepeatedExceptions::TYPE
            || (str_starts_with($signal->type, 'rule:'.$ruleId.':') && isset(MonitorRule::LABELS[$signal->fingerprint]));
    }

    public function evidence(Builder $scope, object $signal, int $page, ?object $alert = null): array
    {
        $now = time();
        $start = DashboardTime::observedAt($signal->window_start, $now);
        // The recorded group identifies the original window even if an event's
        // timestamp or the window start is no longer readable.
        $links = $scope->getConnection()->table('correlateops_signal_evidence')->select('event_id')
            ->where('type', $signal->type)->where('policy_version', $signal->policy_version)
            ->where('signal_id', $signal->id)->where('group_key', $signal->group_key);
        if ($alert !== null) {
            $links->where('signal_count', '<=', $alert->signal_count);
        }
        $monitor = str_starts_with($signal->type, 'rule:') ? $signal->fingerprint : null;
        $scope->whereIn('id', $links);
        if ($monitor) {
            $scope->where('kind', in_array($monitor, MonitorRule::HEALTH, true) ? 'monitor_health' : $monitor);
        } else {
            $scope->where('kind', 'exception')->where('event_type', 'application.error')
                ->where('fingerprint', $signal->fingerprint);
        }
        $total = (int) ($alert->signal_count ?? $signal->occurrences);
        // Historical counts survive partial pruning. Small snapshots fit on one page
        // and can report the retained count without another database round trip.
        $retained = $total > 20 ? (clone $scope)->count() : null;
        $pages = max(1, (int) ceil(($retained ?? $total) / 20));
        $page = min($pages, max(1, $page));
        $rows = [];
        $events = (clone $scope)->orderByDesc('occurred_at')->orderByDesc('id')->forPage($page, 20)
            ->get(['id', 'event_id', 'occurred_at', 'release']);
        $retained ??= $events->count();
        foreach ($events as $event) {
            $rows[] = [
                'sample_id' => $event->id, 'id' => $event->event_id,
                'when' => DashboardTime::observedAt($event->occurred_at, $now), 'release' => $event->release,
            ];
        }
        $rows = $this->data->withExceptionLabels($scope, $rows, true);
        $firstSeen = DashboardTime::observedAt(($alert ?? $signal)->first_seen, $now);
        $lastSeen = DashboardTime::observedAt(($alert ?? $signal)->last_seen, $now);

        if ($monitor) {
            foreach ($rows as $i => $row) {
                $rows[$i]['class'] ??= MonitorRule::LABELS[$monitor];
                $rows[$i]['route'] ??= MonitorRule::LABELS[$monitor];
            }
        }

        return compact('monitor', 'signal', 'start', 'total', 'retained', 'firstSeen', 'lastSeen', 'rows', 'pages', 'page');
    }
}
