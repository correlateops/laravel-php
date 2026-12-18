<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Signals;

use CorrelateOps\LaravelPhp\EventDelivery;
use Illuminate\Console\Command;
use Throwable;

/** @internal */
final class DetectSignals extends Command
{
    protected $signature = 'correlateops:signals {--retry-invalid : Recheck up to 100 previously rejected exceptions after repair}';

    protected $description = 'Detect repeated local exceptions and evaluate enabled monitor rules';

    public function handle(SignalDetector $detector, EventDelivery $delivery): int
    {
        try {
            $report = $delivery->withoutReporting(fn () => $detector->report($this->option('retry-invalid')));
        } catch (Throwable) {
            $this->error('Detection failed. Check local storage, migrations including the notification outbox, and event integrity, then retry.');

            return self::FAILURE;
        }
        $count = $report['processed'];
        $this->info($count === 1 ? 'Processed 1 exception event.' : "Processed {$count} exception events.");
        if (! $this->option('retry-invalid')) {
            $this->line("Monitors checked {$report['checked']}, {$report['unavailable']} unavailable.");
            $this->line("Monitor activity · {$report['fresh']} new event checks · {$report['matched']} matched");
            $this->line("Monitor alerts · {$report['opened']} opened · {$report['updated']} updated · {$report['suppressed']} suppressed");
            if ($report['backlogged']) {
                $this->warn("Monitors needing another check · {$report['backlogged']}. Run again to continue.");
            }
            if ($report['deferred']) {
                $this->line('Additional rules were outside this 20-rule batch. Least recently checked rules go first.');
            }
        }
        if ($count + $report['invalid'] === SignalDetector::BATCH) {
            $this->line('Batch limit reached. Run again to check for remaining events.');
        }
        if ($report['invalid']) {
            $this->warn($report['invalid'] === 1 ? 'Partial detection. 1 invalid exception event was skipped.'
                : "Partial detection. {$report['invalid']} invalid exception events were skipped.");
            $this->line($report['tracked']
                ? 'Review Capture health. After repair run php artisan correlateops:signals --retry-invalid.'
                : 'Install the detection failures migration. Without it these records will be selected again.');
        }
        if ($report['unavailable']) {
            $this->warn('Partial detection. Open Alert rules to review unavailable monitors. Their cursors did not advance.');
        }

        if ($failed = $report['webhook_failures']) {
            $this->warn('Partial detection. Local alerts saved. '.($failed === 1 ? '1 opening webhook failed' : "{$failed} opening webhooks failed").' for repeated exceptions.');
            $this->line('Invalid webhook settings. These deliveries are final. Check php artisan correlateops:notify --status before new openings.');
        }

        return $report['invalid'] || $report['unavailable'] || $report['webhook_failures'] ? self::FAILURE : self::SUCCESS;
    }
}
