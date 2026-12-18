<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Config\Repository;

/** @internal */
final class DurationThreshold
{
    public static function forKind(Repository $config, string $kind): ?int
    {
        $type = EventCatalog::TYPES[$kind] ?? null;

        return isset($type['duration'])
            ? self::milliseconds($config->get('correlateops.'.$type['duration'], $type['default']))
            : null;
    }

    public static function request(Repository $config): ?int
    {
        return self::forKind($config, 'slow_request');
    }

    public static function query(Repository $config): ?int
    {
        return self::forKind($config, 'slow_query');
    }

    public static function http(Repository $config): ?int
    {
        return self::forKind($config, 'slow_http');
    }

    public static function job(Repository $config): ?int
    {
        return self::forKind($config, 'slow_job');
    }

    public static function milliseconds(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $milliseconds = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $milliseconds === false ? null : $milliseconds;
    }
}
