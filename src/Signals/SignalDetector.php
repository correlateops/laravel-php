<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Signals;

use CorrelateOps\LaravelPhp\Alerts\AlertEvaluator;
use CorrelateOps\LaravelPhp\Alerts\MonitorEvaluator;
use CorrelateOps\LaravelPhp\Dashboard\DashboardTime;
use CorrelateOps\LaravelPhp\LocalEventStore;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/** @internal */
final readonly class SignalDetector
{
    public const BATCH = 100;

    public function __construct(
        private LocalEventStore $store,
        private Repository $config,
        private AlertEvaluator $alerts,
        private MonitorEvaluator $monitors,
    ) {}

    public function run(): int
    {
        return $this->report()['processed'];
    }

    /** @return array<string,int|bool> */
    public function report(bool $retry = false): array
    {
        if ($this->store->configurationError() !== null) {
            throw new RuntimeException('Invalid local configuration.');
        }

        $service = $this->store->service();
        $environment = $this->config->get('app.env', 'production');
        $events = $this->store->events();
        $db = $events->getConnection();
        $progress = new DetectionProgress($events, $service, $environment);
        $tracked = $progress->tracksFailures;
        if ($retry && ! $tracked) {
            throw new RuntimeException('Detection failure tracking is unavailable.');
        }

        [$processed, $invalid, $webhookFailures] = $db->transaction(function () use ($db, $progress, $service, $environment, $retry): array {
            $progress->lockScope();
            $pending = $progress->pending($retry)->orderBy('occurred_at')->orderBy('correlateops_events.id')->limit(self::BATCH)
                ->lockForUpdate()->get(['correlateops_events.id', 'fingerprint', 'occurred_at']);
            if ($pending->isEmpty()) {
                return [0, 0, 0];
            }

            $groups = $links = $failures = [];
            // A previous release can already have contributed a repaired event during a rollout.
            $completed = $retry ? $progress->evidence()->whereIn('event_id', $pending->pluck('id'))->pluck('event_id')->all() : [];
            $checked = (int) (microtime(true) * 1000000);
            foreach ($pending as $event) {
                if (in_array($event->id, $completed, true)) {
                    continue;
                }
                $reason = match (true) {
                    ! preg_match('/\Av1:[a-f0-9]{64}\z/', $event->fingerprint) => 'fingerprint',
                    ! DashboardTime::validStoredTime($event->occurred_at) => 'timestamp',
                    default => null,
                };
                if ($reason !== null) {
                    $failures[] = ['event_id' => $event->id, 'reason' => $reason, 'checked_at' => $checked];

                    continue;
                }
                $window = RepeatedExceptions::window(strtotime($event->occurred_at.' UTC'));
                $key = RepeatedExceptions::key($service, $environment, $event->fingerprint, $window);
                $groups[$key] = ['fingerprint' => $event->fingerprint, 'window_start' => $window];
                $links[] = [
                    'event_id' => $event->id, 'group_key' => $key,
                    'type' => RepeatedExceptions::TYPE, 'policy_version' => RepeatedExceptions::VERSION,
                ];
            }
            $progress->record($failures, $retry ? [...$completed, ...array_column($links, 'event_id')] : []);
            $webhookFailures = 0;
            if ($links) {
                $signals = EvidenceGroups::record($progress->candidates(), $service, $environment, $groups, $links, RepeatedExceptions::severity(...));
                $webhookFailures = $this->alerts->evaluate($db, $signals);
            }

            return [count($links), count($failures), $webhookFailures];
        });
        $monitors = $retry ? ['checked' => 0, 'unavailable' => 0] : $this->monitors->run($db, $service, $environment);
        $report = compact('processed', 'invalid', 'tracked') + ['webhook_failures' => $webhookFailures] + $monitors;
        if (! $retry) {
            $progress->finished($report);
        }

        return $report;
    }
}
