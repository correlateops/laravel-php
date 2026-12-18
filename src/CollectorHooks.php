<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\SyncQueue;
use Throwable;

/** @internal Register collectors against one settings snapshot, with Laravel's existing resolution hooks. */
final readonly class CollectorHooks
{
    public function __construct(private Application $app) {}

    public function register(Closure $afterResolving): void
    {
        $excluded = $this->app['config']->get('correlateops.excluded_exceptions', []);
        $delivery = $this->app->make(EventDelivery::class);
        [$config, $revision] = $this->app->make(MonitoringSettings::class)->forCapture();
        if ($config->get('correlateops.driver') === 'local') {
            if ($revision === null) {
                $delivery->pauseLocalCapture();

                return;
            }
            $delivery->bindLocalCollectors($config->get('correlateops.event_processing') === 'queue', $revision);
            $this->app->singleton(ExecutionContext::class);
        }
        $commands = null;
        if ($config->get('correlateops.driver') === 'local' && $config->get('correlateops.capture_failure_details') === true) {
            $commands = new CommandContext($this->app->make(ExecutionContext::class));
            if (self::enabled($config, 'exception', true)) {
                $events = $this->app['events'];
                $events->listen(CommandStarting::class, $commands->starting(...));
                $events->listen(CommandFinished::class, $commands->finished(...));
                $events->listen(ScheduledTaskFailed::class, $commands->failed(...));
                $events->listen(Terminating::class, $commands->reset(...));
            }
        }
        $reporter = new ExceptionReporter(
            $this->app,
            $delivery,
            $this->app->make(DeliveryMetrics::class),
            is_array($excluded) ? array_values(array_filter($excluded, 'is_string')) : [],
            self::enabled($config, 'failed_job', true),
            $commands,
        );
        $this->jobs($config, $delivery, $reporter);
        $this->outgoing($config, $delivery);
        $this->performance($config, $delivery, $afterResolving);
        $this->errors($config, $delivery, $reporter, $afterResolving);
    }

    private function jobs(Repository $config, EventDelivery $delivery, ExceptionReporter $reporter): void
    {
        $events = $this->app['events'];
        if ($config->get('correlateops.driver') === 'local') {
            $events->listen(JobPopping::class, static fn (JobPopping $event) => $delivery->polling($event->connectionName, $event->queue ?? null));
            $events->listen(WorkerStopping::class, $delivery->finishDelivery(...));
            $events->listen(CommandFinished::class, static function (CommandFinished $event) use ($delivery): void {
                if ($event->command === 'queue:work') {
                    $delivery->finishDelivery();
                }
            });
        }
        if ($config->get('correlateops.driver') === 'local' || $config->get('correlateops.queue_connection') !== null) {
            $events->listen(JobProcessing::class, static fn (JobProcessing $event) => $delivery->processing($event->connectionName, $event->job));
            $events->listen(JobProcessed::class, $delivery->processed(...));
            // Laravel may decrypt again during failure handling and report a second exception after JobAttempted.
            $events->listen(Looping::class, $delivery->finishDelivery(...));
            $events->listen(JobExceptionOccurred::class, static function (JobExceptionOccurred $event) use ($reporter): void {
                $reporter->suppress($event->connectionName, $event->job, $event->exception);
            });
        }
        if (self::enabled($config, 'slow_job')) {
            $threshold = DurationThreshold::job($config);
            if ($threshold !== null) {
                $jobs = new SlowJobCapture($delivery, $threshold, static fn () => hrtime(true));
                $events->listen(JobProcessing::class, $jobs->started(...));
                // Stop timing before the terminal exception report can add network latency.
                $events->listen([JobProcessed::class, JobFailed::class, JobAttempted::class], $jobs->finished(...));
            }
        }
        $events->listen(JobFailed::class, $reporter->failed(...));
        if ($config->get('correlateops.driver') === 'local') {
            $context = $this->app->make(ExecutionContext::class);
            $events->listen(JobProcessing::class, $context->start(...));
            $events->listen(JobExceptionOccurred::class, $context->remember(...));
            // Manual fail() and processed listeners can still produce events in the same attempt.
            $events->listen(JobAttempted::class, $context->finish(...));
            if (! method_exists(SyncQueue::class, 'raiseJobAttemptedEvent')) {
                $events->listen([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class], $context->finish(...));
            }
            $events->listen([Looping::class, WorkerStopping::class], $context->reset(...));
        }
    }

    private function outgoing(Repository $config, EventDelivery $delivery): void
    {
        $events = $this->app['events'];
        $endpoint = $config->get('correlateops.endpoint');
        if ($config->get('correlateops.driver') === 'local') {
            $endpoint = '';
        }
        $failures = self::enabled($config, 'http_failure');
        $threshold = self::enabled($config, 'slow_http') ? DurationThreshold::http($config) : null;
        if (($failures || $threshold !== null) && is_string($endpoint)) {
            $http = new HttpFailureCapture($delivery, $endpoint, $failures, $threshold);
            $events->listen(ResponseReceived::class, $http->received(...));
            if ($failures) {
                $events->listen(ConnectionFailed::class, $http->failed(...));
            }
        }
    }

    private function performance(Repository $config, EventDelivery $delivery, Closure $afterResolving): void
    {
        $events = $this->app['events'];
        if (self::enabled($config, 'slow_query')) {
            $threshold = DurationThreshold::query($config);
            if ($threshold !== null) {
                $database = $this->app->make(DeliveryQueue::class)->databaseConnection();
                $source = null;
                if ($config->get('correlateops.driver') === 'local' && $config->get('correlateops.capture_query_sources') === true) {
                    $basePath = $this->app->basePath();
                    $source = static fn (): array => SlowQuerySource::capture($basePath);
                }
                $queries = new SlowQueryCapture($delivery, $threshold, $database, $source);
                $events->listen(QueryExecuted::class, $queries->executed(...));
            }
        }
        if (self::enabled($config, 'slow_request')) {
            $threshold = DurationThreshold::request($config);
            if ($threshold !== null) {
                $afterResolving(HttpKernel::class, static function (HttpKernel $kernel) use ($events, $delivery, $threshold): void {
                    if ($kernel instanceof Kernel) {
                        $requests = new SlowRequestCapture($delivery, $kernel, $threshold);
                        $events->listen(RequestHandled::class, $requests->handled(...));
                    }
                });
            }
        }
    }

    private function errors(Repository $config, EventDelivery $delivery, ExceptionReporter $reporter, Closure $afterResolving): void
    {
        $events = $this->app['events'];
        if (self::enabled($config, 'log')) {
            $minimum = LogCapture::level($config->get('correlateops.log_level', 'warning'));
            if ($minimum !== null) {
                $logs = new LogCapture($delivery, $minimum, $this->app->basePath());
                $events->listen(MessageLogged::class, $logs->logged(...));
            }
        }
        if (! self::enabled($config, 'exception', true)) {
            return;
        }
        $context = $this->app->bound(ExecutionContext::class) ? $this->app->make(ExecutionContext::class) : null;
        $afterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler) use ($reporter, $context): void {
            // Console decorators such as Collision forward Laravel's reportable hook.
            if (! method_exists($handler, 'reportable') || ! is_callable([$handler, 'reportable'])) {
                return;
            }
            try {
                $handler->reportable(static function (Throwable $exception) use ($reporter, $context): void {
                    if ($context === null) {
                        $reporter->report($exception);
                    } else {
                        $context->duringReport($exception, static fn () => $reporter->report($exception));
                    }
                });
            } catch (Throwable) {
                // A custom handler can reject registration. Never prevent it from resolving.
            }
        });
    }

    private static function enabled(Repository $config, string $kind, bool $default = false): bool
    {
        return $config->get('correlateops.capture_'.EventCatalog::TYPES[$kind]['capture'], $default) === true;
    }
}
