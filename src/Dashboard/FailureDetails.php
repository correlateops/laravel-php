<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\ApplicationOrigin;
use CorrelateOps\LaravelPhp\CommandContext;
use CorrelateOps\LaravelPhp\PhpSymbol;
use CorrelateOps\LaravelPhp\RouteTemplate;

/** @internal Use the same allowlist for event details, exception history and evidence. */
final class FailureDetails
{
    public const KINDS = ['exception', 'failed_job'];

    /** @return array{class:?string,job:?string,route:?string,command:?string,scheduled:bool,origin:?string,applicationCall:?string} */
    public static function read(string $kind, mixed $attributes, mixed $payload): array
    {
        $class = $payload['exception_class'] ?? null;
        $job = $kind === 'failed_job' ? ($attributes['job_class'] ?? null) : null;
        $route = $kind === 'exception' ? ($attributes['route'] ?? null) : null;
        $command = $kind === 'exception' && $route === null ? CommandContext::safe($payload['artisan_command'] ?? null) : null;
        $origin = $payload['origin'] ?? null;
        $source = is_string($origin) ? ApplicationOrigin::safe($origin) : null;
        $line = $payload['line'] ?? null;
        if ($source && is_int($line) && $line > 0 && $line <= 2147483647) {
            $source .= ':'.$line;
        }

        return [
            'class' => is_string($class) ? PhpSymbol::safe($class) : null,
            'job' => is_string($job) ? PhpSymbol::safe($job) : null,
            'route' => is_string($route) ? RouteTemplate::safe($route) : null,
            'command' => $command,
            'scheduled' => $command !== null && ($payload['scheduled'] ?? null) === true,
            'origin' => $source,
            'applicationCall' => $source === null ? self::location($payload['application_call'] ?? null) : null,
        ];
    }

    /** @return list<string> */
    public static function frames(mixed $payload): array
    {
        $frames = $payload['frames'] ?? null;
        $sources = $payload['frame_sources'] ?? null;
        $safe = [];
        foreach (is_array($frames) ? array_slice($frames, 0, 10, true) : [] as $index => $frame) {
            if (! is_int($index) || ! is_string($frame)) {
                continue;
            }
            $parts = explode('::', $frame, 2);
            if (isset($parts[1]) && PhpSymbol::safe($parts[0]) && PhpSymbol::safe($parts[1])) {
                $source = is_array($sources) ? self::location($sources[$index] ?? null) : null;
                $safe[] = $source === null ? $frame : $frame.' · called at '.$source;
            }
        }

        return $safe;
    }

    private static function location(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A(.{1,208}):([1-9][0-9]{0,9})\z/', $value, $match)
            && ApplicationOrigin::safe($match[1]) && (int) $match[2] <= 2147483647 ? $value : null;
    }
}
