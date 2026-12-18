<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Contracts\Queue\Job;
use Throwable;

/** @internal */
final class PhpSymbol
{
    public static function jobClass(Job $job): string
    {
        try {
            $class = $job->resolveQueuedJobClass();
            if (self::safe($class) !== null && class_exists($class, false)) {
                return $class;
            }
        } catch (Throwable) {
            // Some queue drivers cannot resolve a class for a job.
        }

        return 'unknown';
    }

    public static function safe(string $value): ?string
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_\\\\]{0,199}\z/', $value) ? $value : null;
    }
}
