<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Console\Command;

final class DeliveryStatistics extends Command
{
    protected $signature = 'correlateops:stats';

    protected $description = 'Show aggregate CorrelateOps delivery and drop counters';

    public function handle(DeliveryMetrics $metrics): int
    {
        $totals = $metrics->totals();
        if ($totals === null) {
            $this->error('Set CORRELATEOPS_METRICS_STORE to a dedicated Redis or file cache store and check its availability.');

            return self::FAILURE;
        }
        foreach ($totals as $name => $count) {
            $this->line($name.' '.$count);
        }

        return self::SUCCESS;
    }
}
