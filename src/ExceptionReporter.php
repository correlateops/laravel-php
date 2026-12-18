<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;
use WeakMap;

final class ExceptionReporter
{
    /** @var WeakMap<Throwable, bool> */
    private WeakMap $reported;

    /** @var WeakMap<Request, bool> Whether middleware termination repeated a missing key failure. */
    private WeakMap $missingKeys;

    /** @param list<string> $excludedExceptions */
    public function __construct(
        private readonly Application $app,
        private readonly EventDelivery $delivery,
        private readonly DeliveryMetrics $metrics,
        private readonly array $excludedExceptions = [],
        private readonly ?bool $captureFailedJobs = null,
        private readonly ?CommandContext $commands = null,
    ) {
        $this->reported = new WeakMap;
        $this->missingKeys = new WeakMap;
    }

    public function suppress(?string $connection, Job $job, Throwable $error): bool
    {
        if ($this->delivery->isDeliveryJob($connection, $job)) {
            $this->reported[$error] = true;

            return true;
        }

        return false;
    }

    public function failed(JobFailed $failure): void
    {
        if ($this->suppress($failure->connectionName, $failure->job, $failure->exception)) {
            $this->metrics->record(DeliveryMetric::WorkerFailure, monitorLoss: ! $failure->exception instanceof LocalWriteFailure);
            if ($this->delivery->localQueue($failure->connectionName, $failure->job->getQueue())) {
                $this->delivery->withoutReporting(fn () => $this->app->make(QueueActivity::class)->count(DeliveryMetric::WorkerFailure));
            }
        } elseif (($this->captureFailedJobs ?? $this->app['config']->get('correlateops.capture_failed_jobs', true)) === true
           && ! $failure->exception instanceof ShouldntReport) {
            $this->report($failure->exception, $failure->job);
        }
    }

    public function report(Throwable $exception, ?Job $job = null): void
    {
        if (isset($this->reported[$exception])) {
            return;
        }
        $this->reported[$exception] = true;
        $this->delivery->capture(function () use ($exception, $job): ?array {
            foreach ($this->excludedExceptions as $type) {
                if ($exception instanceof $type) {
                    return null;
                }
            }

            $request = $job === null && $this->app->bound('request') ? $this->app->make('request') : null;
            if ($request instanceof Request && $this->isMissingKeyCascade($request, $exception)) {
                return null;
            }
            $route = $request?->route()?->uri();
            $builder = new ExceptionEvent($this->app->basePath(), $this->commands !== null);
            $event = $builder->build($exception, $route, $job === null ? null : PhpSymbol::jobClass($job));
            if ($job === null && $route === null && $this->commands !== null) {
                $event['payload'] += $this->commands->details($exception);
            }

            return $event;
        });
    }

    private function isMissingKeyCascade(Request $request, Throwable $exception): bool
    {
        if ($exception instanceof MissingAppKeyException) {
            if (! isset($this->missingKeys[$request])) {
                $this->missingKeys[$request] = false;

                return false;
            }
            // Laravel resolves middleware again after sending the original error response.
            foreach ($exception->getTrace() as $frame) {
                if (($frame['class'] ?? null) === Kernel::class && $frame['function'] === 'terminateMiddleware') {
                    $this->missingKeys[$request] = true;

                    return true;
                }
            }
        }

        return $exception instanceof FatalError && ($this->missingKeys[$request] ?? false)
            && str_starts_with($exception->getMessage(), 'Uncaught ErrorException: Cannot modify header information - headers already sent')
            && str_contains($exception->getMessage(), HandleExceptions::class.'->renderHttpResponse(');
    }
}
