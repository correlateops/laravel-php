<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\DurationThreshold;
use CorrelateOps\LaravelPhp\EventRetention;
use CorrelateOps\LaravelPhp\LocalEventStore;
use CorrelateOps\LaravelPhp\LogCapture;
use CorrelateOps\LaravelPhp\MonitoringSettings;
use CorrelateOps\LaravelPhp\Notifications\NotificationOutbox;
use CorrelateOps\LaravelPhp\Notifications\WebhookDestination;
use CorrelateOps\LaravelPhp\OperatorText;
use CorrelateOps\LaravelPhp\QueueActivity;
use CorrelateOps\LaravelPhp\ScheduleActivity;
use CorrelateOps\LaravelPhp\SettingsSnapshot;
use CorrelateOps\LaravelPhp\Signals\DetectionProgress;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/** @internal */
final readonly class OverviewData
{
    private const PREVIEW = 3;

    public function __construct(
        private LocalEventStore $store,
        private Repository $config,
        private SignalData $signalData,
        private NotificationOutbox $outbox,
        private ScheduleActivity $activity,
        private MonitoringSettings $preferences,
        private QueueActivity $queue,
    ) {}

    /** @return array<string, mixed> */
    public function read(int $hours): array
    {
        $events = $this->store->events();
        $db = $events->getConnection();
        $schema = $db->getSchemaBuilder();
        $service = $this->store->service();
        $environment = $this->config->get('app.env', 'production');
        $incidents = $alerts = null;

        if ($schema->hasTable('correlateops_incidents')) {
            $active = $db->table('correlateops_incidents as incident')->useWritePdo()
                ->where('incident.service', $service)->where('incident.environment', $environment)
                ->whereNull('incident.finished_at');
            $incidents = [
                'total' => $active->count(),
                'rows' => $active->leftJoin('correlateops_dashboard_admins as owner', 'owner.id', '=', 'incident.owner_id')
                    ->orderByDesc('incident.updated_at')->orderByDesc('incident.id')->limit(self::PREVIEW)
                    ->get(['incident.public_id', 'incident.title', 'incident.severity', 'incident.status',
                        'incident.owner_id', 'owner.email as owner_email', 'incident.updated_at'])->all(),
            ];
            foreach ($incidents['rows'] as $incident) {
                OperatorText::mask($incident, 'title');
            }
        }
        if ($schema->hasTable('correlateops_alerts')) {
            $alerts = $db->table('correlateops_alerts')->useWritePdo()
                ->where('service', $service)->where('environment', $environment)->where('active', true)
                ->select('status')->selectRaw('count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        }
        $recent = $this->signalData->read($events, $service, $environment, $hours, 1, null, self::PREVIEW);
        $signals = $recent['installed'] ? $recent : null;

        return compact('incidents', 'alerts', 'signals')
            + $this->health($events, $service, $environment);
    }

    /** @return array{firstRun:bool,firstEvent:?string,firstAlertReady:bool} */
    public function setup(bool $requested = false): array
    {
        $events = $this->store->events();
        $rows = $events
            ->where('service', $this->store->service())->where('environment', $this->config->get('app.env', 'production'))
            ->where('schema_version', '1')->orderBy('occurred_at')->orderBy('id')
            ->limit(2)->get(['event_id', 'occurred_at']);
        $first = $rows->first(static fn ($row) => is_string($row->event_id)
            && preg_match('/\A[a-f0-9]{32}\z/', $row->event_id) && DashboardTime::validStoredTime($row->occurred_at));

        $firstRun = $rows->count() < 2;

        return [
            'firstRun' => $firstRun, 'firstEvent' => $first?->event_id,
            'firstAlertReady' => ($firstRun || $requested) && FirstAlert::installed($events),
        ];
    }

    /** @return array<string, mixed> */
    public function diagnostics(bool $inspectQueue = false, ?SettingsSnapshot $snapshot = null): array
    {
        $service = $this->store->service();
        $environment = $this->config->get('app.env', 'production');
        $events = $this->store->events();
        $summary = $this->health($events, $service, $environment, inspect: true);
        $scope = $events->where(compact('service', 'environment'));
        $oldest = (clone $scope)->orderBy('occurred_at')->value('occurred_at');
        $latest = (clone $scope)->orderByDesc('occurred_at')->value('occurred_at');
        $invalidDate = false;
        if ($oldest !== null && ! DashboardTime::validStoredTime($oldest)) {
            $oldest = null;
            $invalidDate = true;
        }
        if ($latest !== null && ! DashboardTime::validStoredTime($latest)) {
            $latest = null;
            $invalidDate = true;
        }
        $snapshot ??= $this->preferences->inspect();
        $capture = $snapshot->config;
        $policy = $snapshot->retention();
        $retention = $policy['days'] ?? null;
        $pastRetention = $oldest && $retention && $oldest < gmdate('Y-m-d H:i:s', now('UTC')->getTimestamp() - $retention * 86400);
        $expiry = $retention ? ['eligible' => 0, 'protected' => 0, 'limited' => false] : null;
        if ($retention && ($pastRetention || $invalidDate)) {
            $expiry = (new EventRetention($this->store->events(), $retention, compact('service', 'environment')))->summary();
        }
        $pruningStreak = ($policy['scheduled'] ?? false) ? $this->activity->pruningStreak($retention) : 0;
        try {
            $webhook = WebhookDestination::configured($this->config) === null ? 'Disabled' : 'Enabled';
        } catch (InvalidArgumentException) {
            $webhook = 'Invalid configuration';
        }
        $failedAlerts = ($summary['notifications']['failed'] ?? 0) > 0 ? $this->outbox->failedAlerts() : [];
        $eventQueue = $inspectQueue || $capture->get('correlateops.event_processing') === 'queue' ? $this->queue->read(inspect: true) : null;
        $settings = $this->settings($capture);
        $schedule = $this->activity->read($policy['scheduled'] ?? false, inspect: true);

        return $summary + compact('eventQueue', 'oldest', 'latest', 'invalidDate', 'retention', 'pastRetention',
            'expiry', 'pruningStreak', 'webhook', 'failedAlerts', 'settings', 'schedule');
    }

    private function settings(Repository $capture): array
    {
        $settings = [];
        foreach (MonitoringSettings::COLLECTORS as $key => $name) {
            if ($capture->get('correlateops.capture_'.$key) !== true) {
                $settings[$name] = 'Off';

                continue;
            }
            $threshold = match ($key) {
                'slow_requests' => DurationThreshold::request($capture),
                'slow_queries' => DurationThreshold::query($capture),
                'slow_jobs' => DurationThreshold::job($capture),
                'slow_http' => DurationThreshold::http($capture),
                default => null,
            };
            $settings[$name] = match (true) {
                $threshold !== null => number_format($threshold).' ms',
                str_starts_with($key, 'slow_') => 'Invalid threshold',
                $key === 'logs' => LogCapture::level($capture->get('correlateops.log_level'))?->toPsrLogLevel() ?? 'Invalid level',
                default => 'On',
            };
        }

        return $settings;
    }

    /** @return array<string, mixed> */
    public function health(Builder $events, string $service, string $environment, bool $inspect = false): array
    {
        $schema = $events->getConnection()->getSchemaBuilder();
        $detection = $schema->hasTable('correlateops_signal_evidence')
            ? (new DetectionProgress($events, $service, $environment))->read($inspect)
            : null;
        $legacyOutbox = $schema->hasTable('correlateops_outbox');
        $notifications = null;
        $channelTotals = [];
        if ($legacyOutbox || $schema->hasTable('correlateops_channel_outbox')) {
            if ($inspect) {
                $summary = $this->outbox->summary();
                $notifications = $summary['counts'];
                $channelTotals = $summary['channels'];
            } else {
                $notifications = $this->outbox->counts();
            }
        }

        return compact('detection', 'notifications', 'legacyOutbox', 'channelTotals');
    }
}
