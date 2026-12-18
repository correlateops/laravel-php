<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;

/** @internal Resolve the pruning policy only when the host resolves its schedule. */
final readonly class MonitoringSchedule
{
    public function __construct(private Application $app, private bool $signals) {}

    public function register(Schedule $schedule): void
    {
        if ($this->signals) {
            self::scheduleTask($schedule, 'signals');
            self::scheduleTask($schedule, 'notify');
        }
        $policy = $this->app->make(MonitoringSettings::class)->retentionPolicy();
        if ($policy['scheduled'] ?? false) {
            self::scheduleTask($schedule, 'prune');
        }
    }

    private static function scheduleTask(Schedule $schedule, string $command): void
    {
        $task = $command === 'prune'
            ? $schedule->command('correlateops:prune --scheduled')->hourly()->withoutOverlapping(60)
            : $schedule->command('correlateops:'.$command)->everyMinute()->withoutOverlapping(5);
        $task->after(static function (ScheduleActivity $activity, EventDelivery $delivery) use ($command, $task): void {
            $delivery->withoutReporting(static fn () => $activity->finished($command, $task->exitCode === 0));
        });
        // The host can register its own cadence after providers have booted.
        $task->skip(static function () use ($schedule, $task, $command): bool {
            foreach ($schedule->events() as $other) {
                if ($other === $task) {
                    continue;
                }
                $hostPrunes = $command === 'prune' && preg_match('/(?:^|\s)correlateops:prune(?:\s|$)/', $other->command ?? '')
                    && ! str_contains($other->command, '--dry-run');
                if ($hostPrunes || $other->command === $task->command) {
                    return true;
                }
            }

            return false;
        });
    }
}
