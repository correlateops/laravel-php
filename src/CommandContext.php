<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Foundation\Console\Kernel;
use Throwable;
use WeakMap;

/** @internal Keep names only. Never retain input, output or a task's command line. */
final class CommandContext
{
    private const MAX_DEPTH = 32;

    /** @var list<?string> */
    private array $active = [];

    private int $depth = 0;

    private ?string $finished = null;

    /** @var WeakMap<Throwable, array<string, string|bool>> */
    private WeakMap $scheduled;

    public function __construct(private readonly ExecutionContext $execution)
    {
        $this->reset();
    }

    public static function safe(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 100
            && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*(?::[a-zA-Z0-9_-]+)*\z/', $value) ? $value : null;
    }

    public function starting(CommandStarting $event): void
    {
        $this->finished = null;
        $this->depth++;
        if ($this->depth <= self::MAX_DEPTH) {
            $this->active[] = self::safe($event->command);
        }
    }

    public function finished(CommandFinished $event): void
    {
        if ($this->depth === 0) {
            return;
        }
        $this->depth--;
        if ($this->depth >= self::MAX_DEPTH) {
            return;
        }
        $name = array_pop($this->active);
        $this->finished = $this->depth === 0 && $event->exitCode !== 0 && $name === $event->command ? $name : null;
    }

    public function reset(): void
    {
        $this->active = [];
        $this->depth = 0;
        $this->finished = null;
        $this->scheduled = new WeakMap;
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        // Only accept Laravel's exact Artisan invocation prefix. Ignore callbacks and arbitrary shell tasks.
        $this->scheduled[$event->exception] = [];
        try {
            $command = $event->task->command;
            $prefix = Artisan::formatCommandString('');
            if (is_string($command) && str_starts_with($command, $prefix)) {
                $name = self::safe(explode(' ', substr($command, strlen($prefix), 101), 2)[0]);
                if ($name !== null) {
                    $this->scheduled[$event->exception] = ['artisan_command' => $name, 'scheduled' => true];
                }
            }
        } catch (Throwable) {
            // Diagnostics must not interrupt the scheduler's own exception handling.
        }
    }

    /** @return array<string, string|bool> */
    public function details(Throwable $error): array
    {
        $finished = $this->finished;
        $this->finished = null;
        if ($this->execution->current() !== null) {
            return [];
        }
        if (isset($this->scheduled[$error])) {
            return $this->scheduled[$error];
        }
        // A parent may catch and report an exception thrown by a child. Name the reporting context.
        $name = $this->active[$this->depth - 1] ?? null;
        if ($finished !== null && function_exists('debug_backtrace')) {
            // Symfony sends CommandFinished before rethrowing to Laravel. Only use this name
            // during that kernel report, never for a later report() after a nonzero return.
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32) as $frame) {
                if ($frame['function'] === 'reportException' && is_a($frame['class'] ?? '', Kernel::class, true)) {
                    $name = $finished;
                    break;
                }
            }
        }
        if ($name === null || in_array($name, ['queue:work', 'queue:listen', 'schedule:run', 'schedule:work'], true)) {
            return [];
        }

        return ['artisan_command' => $name];
    }
}
