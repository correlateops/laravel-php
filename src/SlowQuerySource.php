<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Closure;
use Throwable;

/** @internal Source metadata for local slow queries only. */
final class SlowQuerySource
{
    /** Enrich just the fixed-size slow query payload once its local destination accepts work. */
    public static function attach(array &$event, Closure $lookup): void
    {
        if (($event['attributes']['sdk_kind'] ?? null) !== 'slow_query') {
            return;
        }
        try {
            $source = self::read($lookup());
            if ($source) {
                $event['payload'] += ['source' => $source['label'], 'source_id' => $source['id']];
            }
        } catch (Throwable) {
            // Stack inspection may be unavailable. Always preserve the timing.
        }
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[a-f0-9]{64}\z/', $id) === 1;
    }

    /** @return array{id: string, label: string}|null */
    public static function read(array $payload): ?array
    {
        $id = $payload['source_id'] ?? null;
        $label = $payload['source'] ?? null;
        if (! self::validId($id) || ! is_string($label)
            || ! preg_match('/\A[A-Za-z0-9_]{1,200}\.php:([1-9][0-9]{0,9})\z/', $label, $match)
            || (int) $match[1] > 2147483647) {
            return null;
        }

        return compact('id', 'label');
    }

    /** @return array{source: string, source_id: string}|array{} */
    public static function capture(string $basePath): array
    {
        return self::fromFrames($basePath, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32));
    }

    /** @return array{source: string, source_id: string}|array{} */
    public static function fromFrames(string $basePath, array $frames): array
    {
        foreach ($frames as $frame) {
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? null;
            if (! is_string($file) || ! is_int($line) || $line < 1 || $line > 2147483647) {
                continue;
            }
            $origin = ApplicationOrigin::relative($basePath, $file);
            if ($origin === null || str_contains($origin, '//') || str_ends_with($origin, '/.php')) {
                continue;
            }

            return [
                'source' => basename($origin).':'.$line,
                'source_id' => hash('sha256', $origin.':'.$line),
            ];
        }

        return [];
    }
}
