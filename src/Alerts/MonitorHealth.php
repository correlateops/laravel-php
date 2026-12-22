<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Alerts;

use CorrelateOps\LaravelPhp\Dashboard\DashboardTime;
use CorrelateOps\LaravelPhp\DeliveryMetrics;
use CorrelateOps\LaravelPhp\EventDelivery;
use CorrelateOps\LaravelPhp\EventRetention;
use CorrelateOps\LaravelPhp\MonitoringSettings;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Throwable;

/** @internal */
final readonly class MonitorHealth
{
    public const ISSUES = [
        'missing' => 'Expected custom event is overdue',
        'disabled' => 'Event capture is disabled',
        'settings' => 'Event capture paused because monitoring settings could not be loaded',
        'loss' => 'Capture failures recorded',
        'write' => 'Local event writes failed',
        'retention' => 'Events older than the retention period',
        'invalid' => 'Invalid retention setting',
    ];

    public function __construct(
        private Repository $config,
        private DeliveryMetrics $metrics,
        private MonitoringSettings $settings,
        private EventDelivery $delivery,
    ) {}

    /** Read once per pass before the evaluator opens any rule transaction. */
    public function policy(): ?array
    {
        try {
            return $this->settings->read()['values'];
        } catch (Throwable) {
            return null;
        }
    }

    /** A null observation means healthy. False means the check is inconclusive. */
    public function observe(Builder $events, MonitorRule $definition, object $state, int $now, array &$updates, Collection $batch, bool $more, ?array $policy, ?bool $hasActive = null, ?array &$retention = null): string|false|null
    {
        $position = $retention;
        $retention = null;
        $seconds = $definition->minutes * 60;
        if ($definition->monitor === 'missing') {
            // A previous detector may have accepted a future event. Rebuild from
            // retained observations as the bounded late-commit scan revisits them.
            $activity = self::storedSecond($state->last_activity, $now) ?? 0;
            foreach ($batch as $event) {
                if ($definition->matches($event)) {
                    $observed = DashboardTime::observedAt($event->occurred_at, $now);
                    if ($observed !== null) {
                        $activity = max($activity, $observed);
                    }
                }
            }
            $updates['last_activity'] = $activity;
            $started = self::storedSecond($state->started_at, $now);
            if ($more || $started === null) {
                return false;
            }

            return $now - max($activity, $started) >= $seconds ? 'missing' : null;
        }

        $storage = $definition->monitor === 'storage';
        $loss = $this->observeLoss($storage, $state, $hasActive, $now, $seconds, $updates);
        if (! $storage) {
            if ($this->config->get('correlateops.enabled') !== true) {
                return 'disabled';
            }
            if ($this->delivery->capturePaused() || $policy === null) {
                return 'settings';
            }
        } elseif (! $loss) {
            $days = $policy['retention_days'] ?? null;
            if (! $days) {
                return 'invalid';
            }
            $backlog = (new EventRetention($events, $days))->hasBacklog($position);
            if ($backlog === null) {
                // A resumed check only saw a suffix. Start at the beginning next time.
                $retention = $position ?? [];

                return false;
            }
            if ($backlog) {
                return 'retention';
            }
        }

        return $loss;
    }

    private function observeLoss(bool $storage, object $state, ?bool $hasActive, int $now, int $seconds, array &$updates): string|false|null
    {
        $activity = (int) $state->last_activity;
        $previous = $state->loss_count;
        $losses = $this->metrics->failures($storage);

        // Do not replay a closed loss when the counter is unchanged, missing or reset.
        if ($activity > 0 && $hasActive === false && $previous !== null) {
            $activity = $updates['last_activity'] = 0;
        }
        if ($losses !== null) {
            $updates['loss_count'] = $losses;
            // A smaller positive count restarts the quiet window only for an existing loss.
            $repopulated = $activity > 0 && $losses > 0 && $losses < $previous;
            if ($previous !== null && ($losses > $previous || $repopulated)) {
                $activity = $updates['last_activity'] = $now;
            }
        }
        if ($activity === 0) {
            return null;
        }
        if ($now - $activity < $seconds) {
            return $storage ? 'write' : 'loss';
        }
        if (($losses === null || $losses === 0) && $hasActive !== false) {
            return false;
        }
        $updates['last_activity'] = 0;

        return null;
    }

    private static function storedSecond(mixed $value, int $now): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }
        $second = (int) $value;

        return $second >= 0 && $second <= $now ? $second : null;
    }
}
