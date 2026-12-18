<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Console\Command;
use Throwable;

/** @internal */
final class PruneEvents extends Command
{
    protected $signature = 'correlateops:prune
        {--scheduled : Only prune if automatic removal is still enabled for this scope}
        {--dry-run : Count events eligible for the next run without deleting them}
        {--all-scopes : Apply Laravel retention to every service and environment, ignoring dashboard settings}';

    protected $description = 'Delete up to 5,000 expired local CorrelateOps events';

    public static function retention(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }
        $days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);

        return $days === false ? null : $days;
    }

    public function handle(LocalEventStore $store, EventDelivery $delivery): int
    {
        $config = $this->laravel['config'];
        $all = $this->option('all-scopes');
        $scheduled = $this->option('scheduled');
        if ($all && $scheduled) {
            $this->error('Automatic pruning cannot run across all scopes.');

            return self::FAILURE;
        }
        $policy = $this->laravel->make(MonitoringSettings::class)->retentionPolicy();
        $days = $all ? self::retention($config->get('correlateops.retention_days')) : ($policy['days'] ?? null);
        if ($store->configurationError() !== null || $policy === null || $days === null) {
            $this->error('Pruning requires local storage and readable settings with retention between 1 and 3650 days.');

            return self::FAILURE;
        }

        if ($scheduled && ! $policy['scheduled']) {
            $this->info('Automatic pruning is off. No events removed.');

            return self::SUCCESS;
        }

        try {
            $scope = $all ? null : ['service' => $store->service(), 'environment' => $config->get('app.env', 'production')];
            $dryRun = $this->option('dry-run');
            $result = $delivery->withoutReporting(static fn () => (new EventRetention($store->events(), $days, $scope))->run($dryRun));
            $count = $result['eligible'];
            if ($scheduled && ! $dryRun) {
                $delivery->withoutReporting(fn () => $this->laravel->make(ScheduleActivity::class)->pruned($days, $count));
            }
        } catch (Throwable) {
            $this->error('Pruning failed. Check local storage and migration status.');

            return self::FAILURE;
        }
        if ($dryRun) {
            $events = $count === 1 ? 'event' : 'events';
            if ($result['limited']) {
                $this->info($count ? "Found at least {$count} eligible {$events}. No events removed." : 'No eligible events found in this part of the scan. No events removed.');
            } else {
                $this->info("Next prune has {$count} {$events} eligible (limit 5,000). No events removed.");
            }
        } else {
            $this->info("Removed {$count} expired CorrelateOps events.");
            if ($count === EventRetention::LIMIT) {
                $this->line('Run limit reached. Preview the next batch with php artisan correlateops:prune --dry-run'.($all ? ' --all-scopes' : '').'.');
            }
        }

        if ($result['limited']) {
            $this->line(match (true) {
                $result['changed'] ?? false => 'Scan incomplete. Evidence changed during pruning. Check again before the next run.',
                $result['needs_upgrade'] ?? false => 'Scan incomplete. Upgrade local storage to save progress between runs.',
                default => 'Scan incomplete. Run pruning again to check the remaining history. Previews do not advance the scan.',
            });
        }

        return self::SUCCESS;
    }
}
