<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Throwable;

final readonly class ExceptionEvent
{
    public function __construct(private string $basePath, private bool $locations = false) {}

    /** @return array<string, mixed> */
    public function build(Throwable $exception, ?string $route, ?string $jobClass = null): array
    {
        $class = PhpSymbol::safe($exception::class) ?? 'AnonymousException';
        $origin = ApplicationOrigin::relative($this->basePath, $exception->getFile());
        $applicationCall = null;
        $frames = $sources = [];
        foreach (array_slice($exception->getTrace(), 0, 40) as $frame) {
            $location = null;
            if ($this->locations && isset($frame['file'], $frame['line']) && $frame['line'] > 0) {
                $file = ApplicationOrigin::relative($this->basePath, $frame['file']);
                if ($file !== null) {
                    $location = $file.':'.$frame['line'];
                    // A framework call made from app/ can explain an error thrown outside the application.
                    if ($origin === null) {
                        $applicationCall ??= $location;
                    }
                }
            }
            $owner = PhpSymbol::safe($frame['class'] ?? '');
            $method = PhpSymbol::safe($frame['function']);
            if ($owner !== null && $method !== null && ! str_starts_with($owner, 'Illuminate\\')) {
                if ($location !== null) {
                    $sources[count($frames)] = $location;
                }
                $frames[] = $owner.'::'.$method;
            }
            if (count($frames) === 10) {
                break;
            }
        }
        $template = RouteTemplate::safe($route);
        $job = $jobClass === null ? null : (PhpSymbol::safe($jobClass) ?? 'unknown');
        $version = $job === null ? 'v1' : 'job-v1';
        $group = [$version, $class, $origin, $frames[0] ?? null, $job ?? $template];

        return [
            'event_type' => 'application.error',
            'payload' => array_filter([
                'exception_class' => $class, 'origin' => $origin, 'frames' => $frames,
                'line' => $this->locations && $origin !== null ? $exception->getLine() : null,
                'application_call' => $applicationCall, 'frame_sources' => $sources,
            ]),
            'attributes' => array_filter([
                'error_fingerprint' => $version.':'.hash('sha256', json_encode($group, JSON_THROW_ON_ERROR)),
                'route' => $job === null ? $template : null,
                'job_class' => $job,
            ]),
        ];
    }
}
