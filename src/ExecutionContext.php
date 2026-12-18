<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Throwable;
use WeakMap;
use WeakReference;

/** @internal Private to the local producer. Never modify the request, logging context or host job payload. */
final class ExecutionContext
{
    /** @var WeakMap<object, string> */
    private WeakMap $requests;

    /** @var WeakMap<Job, array{parent: ?WeakReference, id: ?string, threw?: bool}> */
    private WeakMap $jobs;

    /** @var WeakMap<Throwable, string> */
    private WeakMap $exceptions;

    private ?WeakReference $active = null;

    private ?string $reporting = null;

    private readonly array $scope;

    public function __construct(private readonly Application $app, private readonly LocalEventStore $store)
    {
        $this->scope = $store->scope();
        $this->requests = new WeakMap;
        $this->reset();
    }

    public static function valid(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[rj]_[a-f0-9]{32}\z/', $id) === 1;
    }

    public function current(): ?string
    {
        try {
            if ($this->scope !== $this->store->scope()) {
                return null;
            }
            if ($this->reporting !== null) {
                return $this->reporting;
            }
            $job = $this->active?->get();
            if ($job !== null) {
                return $this->jobs[$job]['id'] ??= 'j_'.bin2hex(random_bytes(16));
            }
            // Console boots can bind a synthetic request. The kernel creates a new start
            // object per handle() and clears it on terminate(), even if a Request is reused.
            if (! $this->app->resolved(HttpKernel::class)) {
                return null;
            }
            $kernel = $this->app->make(HttpKernel::class);
            $start = $kernel instanceof Kernel ? $kernel->requestStartedAt() : null;

            return $start === null ? null : ($this->requests[$start] ??= 'r_'.bin2hex(random_bytes(16)));
        } catch (Throwable) {
            // A missing execution must never cost the host its event.
            return null;
        }
    }

    public function start(JobProcessing $event): void
    {
        $job = $event->job;
        $this->jobs[$job] = ['parent' => $this->active, 'id' => null];
        $this->active = WeakReference::create($job);
    }

    public function finish(JobProcessed|JobFailed|JobAttempted|JobExceptionOccurred $event): void
    {
        $job = $event->job;
        if ($this->active?->get() !== $job) {
            return;
        }
        // Early Laravel 12 SyncQueue omits JobAttempted. A manual fail() still
        // reaches JobProcessed. A thrown error causes JobFailed unless already deleted.
        if (! $event instanceof JobAttempted) {
            if (! $job instanceof SyncJob || ($event instanceof JobFailed && ! isset($this->jobs[$job]['threw']))) {
                return;
            }
            if ($event instanceof JobExceptionOccurred && ! $job->isDeleted()) {
                $this->jobs[$job]['threw'] = true;

                return;
            }
        }
        $this->active = $this->jobs[$job]['parent'];
        unset($this->jobs[$job]);
    }

    public function remember(JobExceptionOccurred $event): void
    {
        // The worker can fail the job before JobExceptionOccurred, then report after JobAttempted.
        if ($event->exception instanceof Throwable && $this->active?->get() === $event->job && ($id = $this->current()) !== null) {
            $this->exceptions[$event->exception] = $id;
        }
    }

    public function duringReport(Throwable $error, Closure $capture): void
    {
        $previous = $this->reporting;
        $this->reporting = $this->exceptions[$error] ?? null;
        unset($this->exceptions[$error]);
        try {
            $capture();
        } finally {
            $this->reporting = $previous;
        }
    }

    public function reset(): void
    {
        $this->active = $this->reporting = null;
        $this->jobs = new WeakMap;
        $this->exceptions = new WeakMap;
    }
}
