<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\AlertManager;
use CorrelateOps\LaravelPhp\Alerts\MonitorEvaluator;
use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use CorrelateOps\LaravelPhp\Alerts\StoredMonitor;
use CorrelateOps\LaravelPhp\Notifications\NotificationOutbox;
use CorrelateOps\LaravelPhp\OperatorText;
use CorrelateOps\LaravelPhp\ScheduleActivity;
use CorrelateOps\LaravelPhp\Signals\RepeatedExceptions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/** @internal */
final readonly class AlertData
{
    public function __construct(
        private SignalData $signals,
        private DashboardData $data,
        private ScheduleActivity $activity,
        private NotificationOutbox $outbox,
    ) {}

    public static function statusFilter(mixed $value): ?string
    {
        return in_array($value, ['all', 'active', 'open', 'acknowledged', 'resolved'], true) ? $value : null;
    }

    public static function returnPage(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,8}\z/', $value) ? (int) $value : 1;
    }

    public function read(
        Builder $events, string $service, string $environment, string $section,
        int $page, ?string $id, string $status, mixed $rule = null,
    ): array {
        $db = $events->getConnection();
        if (! $db->getSchemaBuilder()->hasTable('correlateops_alerts')) {
            return ['installed' => false, 'rows' => []];
        }

        $scope = compact('service', 'environment');
        $rules = $section === 'alert-rules';
        $query = $db->table($rules ? 'correlateops_alert_rules' : 'correlateops_alerts')->useWritePdo()->where($scope);
        $events = (clone $events)->where($scope)->where('schema_version', '1');
        $filterRule = null;
        if ($rules) {
            $query->where('minimum', '!=', AlertManager::DELETED);
            if (is_string($rule) && Str::isUuid($rule)) {
                $page = $this->editorPage($query, $rule, $page);
            }
        } elseif ($rule !== null) {
            if (is_string($rule) && Str::isUuid($rule)) {
                $filterRule = $db->table('correlateops_alert_rules')->useWritePdo()->where($scope)
                    ->where('public_id', $rule)->first(['id', 'public_id', 'name', 'minimum']);
            }
            if (! $filterRule) {
                return ['installed' => true, 'missingRule' => true, 'rows' => []];
            }
            OperatorText::mask($filterRule, 'name');
            if ($filterRule->minimum === AlertManager::DELETED) {
                $filterRule->name = 'Deleted rule';
            }
            $query->where('rule_id', $filterRule->id);
        }
        if ($id !== null) {
            return $db->transaction(function () use ($query, $id, $events, $scope, $page, $filterRule): array {
                $alert = $query->where('public_id', $id)->first();

                return ['installed' => true, 'filterRule' => $filterRule] + ($alert ? $this->detail($events, $scope, $alert, $page) : ['rows' => []]);
            });
        }
        $monitors = $rules && $db->getSchemaBuilder()->hasTable('correlateops_rule_monitors');
        if ($monitors) {
            $query->leftJoin('correlateops_rule_monitors as m', 'm.rule_id', '=', 'correlateops_alert_rules.id')
                ->select('correlateops_alert_rules.*', 'm.checked_at', 'm.cursor', 'm.cooldown_until')->orderByDesc('created_at');
            StoredMonitor::select($query, joined: true);
        } elseif ($rules) {
            $query->orderByDesc('created_at');
        } else {
            if ($status === 'active') {
                $query->where('active', true);
            } elseif ($status !== 'all') {
                $query->where('status', $status);
            }
            $query->orderByDesc('last_seen');
        }
        $pages = max(1, (int) ceil($query->count() / 20));
        $page = min($pages, max(1, $page));
        $records = $query->orderByDesc($rules ? 'correlateops_alert_rules.id' : 'id')->forPage($page, 20)->get();
        $rows = $records->all();
        foreach ($rows as $record) {
            OperatorText::mask($record, $rules ? 'name' : 'rule_name');
        }
        $schedule = $rules ? $this->activity->read() : null;
        if ($rules && $rows) {
            $this->ruleStatus($events, $rows);
            $counts = $db->table('correlateops_alerts')->useWritePdo()->where($scope)->where('active', true)
                ->whereIn('rule_id', $records->pluck('id'))->groupBy('rule_id')
                ->select('rule_id')->selectRaw('count(*) as total')->pluck('total', 'rule_id');
            foreach ($rows as $record) {
                $record->unresolved = (int) ($counts[$record->id] ?? 0);
            }
            // The rule name is unique within this service and environment.
            if ($example = $records->firstWhere('name', FirstAlert::EXAMPLE['name'])) {
                $example->firstAlertStep = FirstAlert::step($example, $db->table('correlateops_alerts')->useWritePdo()->where($scope));
            }
        }
        if (! $rules && $rows) {
            $rows = $records->map(static fn ($alert) => [
                'sample_id' => $alert->sample_event_id, 'alert' => $alert,
            ])->all();
            $rows = $this->data->withExceptionLabels($events, $rows, false);
            $sources = $db->table('correlateops_signals')->where($scope)
                ->whereIn('id', $records->pluck('signal_id'))->get(['id', 'type', 'fingerprint'])->keyBy('id');
            foreach ($rows as $i => $row) {
                $source = $sources->get($row['alert']->signal_id);
                if ($source && str_starts_with($source->type, 'rule:')) {
                    $rows[$i]['class'] = MonitorRule::LABELS[$source->fingerprint] ?? 'Event rule';
                }
            }
        }

        return ['installed' => true] + compact('rows', 'page', 'pages', 'monitors', 'filterRule', 'schedule');
    }

    /** Newer rules may have moved the submitted editor to another page. */
    private function editorPage(Builder $rules, string $publicId, int $page): int
    {
        $current = (clone $rules)->where('public_id', $publicId)->first(['id', 'created_at']);
        if (! $current) {
            return $page;
        }

        $ahead = (clone $rules)->where(static function (Builder $query) use ($current): void {
            $query->where('created_at', '>', $current->created_at)
                ->orWhere(static fn (Builder $tie) => $tie->where('created_at', $current->created_at)->where('id', '>', $current->id));
        })->count();

        return intdiv($ahead, 20) + 1;
    }

    private function ruleStatus(Builder $events, array $rows): void
    {
        // One query per page. Limit each indexed scan before counting candidates.
        $pending = null;
        foreach ($rows as $item) {
            $saved = $item->minimum === 'event' ? StoredMonitor::fromRow($item) : null;
            unset($item->definition);
            $item->monitor = $saved?->rule;
            if (! $item->enabled || ! $item->monitor) {
                continue;
            }
            $item->evaluation = $saved->evaluation;
            $kind = $item->monitor->monitor;
            if (in_array($kind, ['capture', 'storage'], true)) {
                continue;
            }
            $candidates = (clone $events)->select('id', 'occurred_at')->where('kind', $kind === 'missing' ? 'custom' : $kind)
                ->where('id', '>', $item->cursor)->orderBy('id')->limit(MonitorEvaluator::BATCH + 1);
            $part = $events->getConnection()->query()->useWritePdo()->fromSub($candidates, 'candidates')
                ->selectRaw('? as rule_id, count(*) as total, min(occurred_at) as oldest', [$item->id]);
            $pending = $pending ? $pending->unionAll($part) : $part;
        }
        $counts = $pending?->get()->keyBy('rule_id');
        foreach ($rows as $item) {
            $item->pending = (int) ($counts[$item->id]->total ?? 0);
            $oldest = $counts[$item->id]->oldest ?? null;
            $item->oldestPending = DashboardTime::validStoredTime($oldest) ? $oldest : null;
        }
    }

    private function detail(Builder $events, array $scope, object $alert, int $page): array
    {
        $db = $events->getConnection();
        $signal = $db->table('correlateops_signals')->where($scope)->where('id', $alert->signal_id)
            ->where('policy_version', RepeatedExceptions::VERSION)->first();
        if (! $signal || ! $this->signals->belongsTo($signal, (int) $alert->rule_id)) {
            return ['rows' => []];
        }
        $matches = $db->table('correlateops_alert_occurrences')->where('alert_id', $alert->id)
            ->where('rule_id', $alert->rule_id)->where('signal_id', $signal->id)
            ->orderByDesc('signal_count')->limit(20)->get();
        OperatorText::mask($alert, 'rule_name');
        foreach ($matches as $record) {
            OperatorText::mask($record, 'rule_name');
        }

        $sourceRule = $db->table('correlateops_alert_rules')->where($scope)->where('id', $alert->rule_id)
            ->where('minimum', '!=', AlertManager::DELETED)->value('public_id');

        $incidentsInstalled = $db->getSchemaBuilder()->hasTable('correlateops_incidents');
        $linkedIncident = $incidentsInstalled
            ? $db->table('correlateops_incidents')->where($scope)->where('alert_id', $alert->id)->first(['public_id', 'status'])
            : null;

        return compact('alert', 'matches', 'sourceRule', 'incidentsInstalled', 'linkedIncident')
            + $this->outbox->forAlert($db, (int) $alert->id)
            + $this->signals->evidence($events, $signal, $page, $alert);
    }
}
