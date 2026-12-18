<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use CorrelateOps\LaravelPhp\Dashboard\DashboardTime;
use CorrelateOps\LaravelPhp\LocalEventQueue;

/** @internal Interpret one queue snapshot. Never peek at job payloads or run a worker. */
final class QueueChecks
{
    public const MODES = ['sync' => 'Synchronous', 'queue' => 'Queued', 'paused' => 'Paused'];

    public static function describe(DiagnosticReport $report, array $queue, bool $queued): void
    {
        $clock = new DashboardTime(config('app.timezone', 'UTC'));
        $pending = $queue['pending'];
        $full = $pending >= LocalEventQueue::MAX_JOBS;
        $mode = self::MODES[$queue['producer']];
        $report->add('producer', 'This process', 'configured', $mode.' event capture.', required: false);
        if ($queue['queueId'] && $queue['destination']) {
            $report->add('queue_scope', 'Queue settings', 'configured', "Queue {$queue['queueId']} · Storage {$queue['destination']}.",
                'Compare both references on producers and workers before changes.', false);
        }
        $error = $queue['error'] ?? ($full ? 'Drain the backlog. New jobs can be rejected at 10,000.' : '');
        $report->add('queue', 'Event queue', $error ? 'unavailable' : 'ready',
            $pending === null ? 'Queue depth unavailable.' : $pending.($pending === 1 ? ' job' : ' jobs').' pending, including delayed and reserved.', $error);
        if (! $queued) {
            $empty = $pending === 0;
            $report->add('drain', 'Queue drain', $empty ? 'ready' : 'unavailable',
                $empty ? 'Empty at this check.' : 'Drain not confirmed.',
                $empty ? 'Confirm all producers have switched and check again before stopping workers.'
                    : 'Keep the original queue, keys and storage. Check worker activity and failed jobs.');
        }
        $recent = $queue['worker'] === 'recent';
        $worker = match ($queue['worker']) {
            'recent' => 'Recent heartbeat.',
            'stale' => 'Stale heartbeat.',
            'unavailable' => 'Activity cache unavailable.',
            default => 'No heartbeat recorded.',
        };
        $report->add('worker', 'Queue worker', $recent ? 'ready' : 'unavailable',
            $worker.($queue['last'] ? ' '.$clock->exact($queue['last']) : ''),
            $recent || ! $queued ? '' : "Check the shared cache and run\nphp artisan queue:work --queue=".LocalEventQueue::NAME, $queued);
        $report->add('last_store', 'Worker storage', $queue['stored'] ? 'ready' : 'unknown',
            $queue['stored'] ? 'Last recorded success '.$clock->exact($queue['stored']) : 'No confirmed storage time available.', required: false);
        $loss = $queue['failed'] || $queue['rejected'];
        $report->add('queue_counts', 'Queue today', $loss ? 'unavailable' : ($queue['failed'] === null ? 'unknown' : 'ready'),
            $queue['failed'] === null ? 'Daily counts unavailable.' : "{$queue['failed']} failed · {$queue['retries']} retries · {$queue['rejected']} rejected.",
            $loss ? 'Review Laravel failed jobs and worker capacity. Rejected events have no job to retry.' : '', false);
    }
}
